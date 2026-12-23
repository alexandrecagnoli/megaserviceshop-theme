<?php
/**
 * Megaservice — Montabilité produit ↔ moto.
 *
 * Suite à l'abandon d'EveryParts, la montabilité (compatibilité d'un accessoire
 * avec un modèle de moto) est internalisée : ce module en est la source de
 * vérité. L'outil d'export génère un fichier par marque depuis le XML
 * constructeur ; ce module l'importe par lots (Ajouter, Remplacer par
 * référence, Remplacer une marque), avec simulation, transaction, sauvegarde
 * et historique (v1.1.0), et l'expose.
 *
 * L'OEM ne passe PAS par ici : il est géré par les microfiches
 * (megaservice_microfiches, table ms_moto — même référentiel moto).
 *
 * Spec : conversation COPROJ, périmètre v1.
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

require_once __DIR__ . '/classes/MsMountability.php';
require_once __DIR__ . '/classes/MountabilityImporter.php';
require_once __DIR__ . '/classes/MsMountabilityCsv.php';
require_once __DIR__ . '/classes/MsMountabilitySchema.php';
require_once __DIR__ . '/classes/MsMountabilityLots.php';
require_once __DIR__ . '/classes/MsMountabilityProductAdmin.php';

class Megaservice_mountability extends Module
{
    public function __construct()
    {
        $this->name          = 'megaservice_mountability';
        $this->tab           = 'administration';
        $this->version       = '1.2.0';
        $this->author        = 'Megaservice';
        $this->need_instance = 0;
        $this->ps_versions_compliancy = ['min' => '8.0.0', 'max' => _PS_VERSION_];
        $this->bootstrap     = true;

        parent::__construct();

        $this->displayName = 'Megaservice — Montabilité produit / moto';
        $this->description = 'Import des compatibilités produit ↔ moto et affichage des motos compatibles sur la fiche produit.';
    }

    public function install()
    {
        return parent::install()
            && $this->createTable()
            && $this->ensureCatalogIndexes()
            && $this->registerHook('displayFooterProduct')
            && $this->registerHook('actionFrontControllerSetMedia')
            && $this->registerHook('actionFacetedSearchFilters')
            && $this->registerHook(self::PRODUCT_ADMIN_HOOKS);
    }

    /** Onglet « Montabilité » de la fiche produit (nouvelle fiche PrestaShop 8). */
    const PRODUCT_ADMIN_HOOKS = ['actionProductFormBuilderModifier', 'actionAfterUpdateProductFormHandler'];

    /**
     * On NE supprime PAS la table à la désinstallation : un import complet peut
     * représenter des centaines de milliers de lignes. Le DROP reste manuel.
     */
    public function uninstall()
    {
        return parent::uninstall();
    }

    private function createTable()
    {
        try {
            MsMountabilitySchema::ensure(Db::getInstance(), MsMountabilitySchema::tables());
        } catch (Exception $e) {
            $this->_errors[] = $e->getMessage();

            return false;
        }

        return true;
    }

    /**
     * La résolution réf → produit se fait sur `ps_product.reference` et
     * `ps_product_attribute.reference`, non indexées par défaut. À l'échelle de
     * 500 k lignes, sans index, le comptage des non-résolus rampe. On les pose
     * si absentes (idempotent).
     */
    private function ensureCatalogIndexes()
    {
        $this->ensureIndex('product', 'reference', 'idx_ms_reference');
        $this->ensureIndex('product_attribute', 'reference', 'idx_ms_pa_reference');

        return true;
    }

    private function ensureIndex($table, $column, $indexName)
    {
        // Index de PERF uniquement (accélère le comptage des non-résolus). Il ne
        // doit JAMAIS faire échouer l'install : `ps_product.reference` est un
        // VARCHAR(64), un préfixe (191) y était illégal (erreur 1089) et
        // interrompait l'install avant l'enregistrement du hook. On indexe la
        // colonne entière (courte) et on avale toute erreur.
        try {
            $db  = Db::getInstance();
            $tbl = _DB_PREFIX_ . $table;
            $exists = $db->executeS('SHOW INDEX FROM `' . $tbl . '` WHERE `Key_name` = "' . pSQL($indexName) . '"');
            if (empty($exists)) {
                $db->execute('ALTER TABLE `' . $tbl . '` ADD INDEX `' . bqSQL($indexName) . '` (`' . bqSQL($column) . '`)');
            }
        } catch (Exception $e) {
            // Non bloquant : l'absence d'index ne dégrade que la vitesse du rapport.
        }
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Front : bloc « Compatible avec » en bas de fiche produit
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Les assets DOIVENT être enregistrés avant le rendu du <head>.
     * registerStylesheet appelé depuis displayFooterProduct (en plein <body>)
     * arrive trop tard → le <link> n'est jamais injecté. On les pose donc ici,
     * sur les fiches produit uniquement.
     */
    public function hookActionFrontControllerSetMedia($params)
    {
        // Sur TOUTES les pages : expose la moto du garage au thème.
        //
        // Le sélecteur du header affichait son état depuis localStorage, écrit
        // par le seul model-selector.js. Toute autre voie d'entrée — la section
        // « Recherche de pièces », un lien ?moto=, un cookie encore valide à la
        // visite suivante — armait le garage côté serveur sans que le header le
        // sache : il continuait d'afficher « Sélectionnez votre modèle ».
        //
        // Deux sources de vérité qui divergent, c'est le même défaut que le reset
        // de la modale et que le lien « Retirer le filtre ». On le tarit ici : le
        // SERVEUR fait foi, localStorage n'est plus qu'un cache d'affichage.
        $this->context->smarty->assign('ms_garage', $this->garageForTemplate());

        if ($this->context->controller->php_self !== 'product') {
            return;
        }
        $this->context->controller->registerStylesheet(
            'ms-mountability-front',
            'modules/' . $this->name . '/views/css/front-mountability.css',
            ['media' => 'all', 'priority' => 150]
        );
        $this->context->controller->registerJavascript(
            'ms-mountability-front',
            'modules/' . $this->name . '/views/js/front-mountability.js',
            ['position' => 'bottom', 'priority' => 150]
        );
    }

    public function hookDisplayFooterProduct($params)
    {
        $reference = '';
        if (isset($params['product']['reference'])) {
            $reference = (string) $params['product']['reference'];
        } elseif (isset($params['product']) && is_object($params['product'])) {
            $reference = (string) $params['product']->reference;
        }
        if ($reference === '') {
            return '';
        }

        $idProduct = 0;
        if (isset($params['product']['id_product'])) {
            $idProduct = (int) $params['product']['id_product'];
        } elseif (isset($params['product']) && is_object($params['product'])) {
            $idProduct = (int) $params['product']->id;
        }
        if ($idProduct && MsMountability::isUniversalProduct($idProduct)) {
            $this->smarty->assign(['ms_mount_universal' => true, 'ms_mount_groups' => [], 'ms_mount_count' => 0]);

            return $this->display(__FILE__, 'views/templates/hook/product-motos.tpl');
        }

        $groups = MsMountability::getCompatibleMotosGrouped($reference);
        if (empty($groups)) {
            return ''; // masqué si aucune moto résolue
        }

        $this->smarty->assign([
            'ms_mount_universal' => false,
            'ms_mount_groups'    => $groups,
            'ms_mount_count'     => count($groups),
        ]);

        return $this->display(__FILE__, 'views/templates/hook/product-motos.tpl');
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Filtre catégorie : injection dans ps_facetedsearch (option B)
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Racines dont le sous-arbre est filtrable par montabilité.
     *
     *   560 Kits pièces de rechange d'origine — les kits ne figurent sur aucune
     *       vue éclatée, la compatibilité moto est leur seul filtre d'accès.
     *       Remplace l'ancien placeholder vide 488 (désactivé).
     *   533 Accessoires moto (= PowerParts refondu, branche import COMPLET) :
     *       reprend la compatibilité moto que portait l'ancienne 41 (supprimée le
     *       30/11/2026), désormais la vraie branche accessoires.
     *
     * À tenir synchronisé avec `$MOTO_CONTEXT_ROOT_IDS` de l'override
     * CategoryController, qui pilote le bandeau et le fil d'Ariane : une racine
     * déclarée ici mais pas là-bas filtrerait les produits sans que le client
     * voie sur quelle moto — et l'inverse afficherait un bandeau mensonger.
     */
    const MOUNTABILITY_ROOT_CATEGORIES = [533, 560];

    /**
     * ps_facetedsearch tire ce hook en fin de construction de sa requête
     * (Search::initSearch). Quand une moto est en garage et qu'on est dans le
     * sous-arbre Powerparts, on injecte `id_product IN (compatibles)` dans SA
     * requête → facettes, produits ET compteurs tous croisés avec la
     * compatibilité, nativement (même mécanisme que le pool de recherche natif).
     */
    public function hookActionFacetedSearchFilters($params)
    {
        if (empty($params['search']) || empty($params['query'])) {
            return;
        }
        $idMoto = (int) MsMountability::resolveActiveMoto(); // URL prioritaire, cookie secours
        if (!$idMoto) {
            return;
        }
        $idCategory = (int) $params['query']->getIdCategory();
        if (!$idCategory || !$this->isMountabilitySubtree($idCategory)) {
            return;
        }

        $ids = MsMountability::getCompatibleProducts($idMoto);

        // Vide → aucun produit compatible : on force un résultat vide (comme le
        // fait le provider natif de facetedsearch pour un pool de recherche vide).
        $values  = empty($ids) ? ['NULL'] : array_map('intval', $ids);
        $adapter = $params['search']->getSearchAdapter();

        // Suffit : initSearch() appelle useFiltersAsInitialPopulation() APRÈS ce
        // hook, donc ce filtre entre bien dans la population initiale que clonent
        // les adaptateurs dérivés. (Au moment du hook, getInitialPopulation() est
        // encore nulle — inutile d'y toucher.)
        $adapter->addFilter('id_product', $values);
    }

    /**
     * Moto du garage, telle que le thème doit l'afficher.
     *
     * @return array{id:int,label:string}|null  null = garage vide
     */
    protected function garageForTemplate()
    {
        $idMoto = (int) MsMountability::resolveActiveMoto();
        if (!$idMoto) {
            return null;
        }

        $row = Db::getInstance()->getRow(
            'SELECT `marque`, `annee`, `type`, `core_name`, `nom_fr`
             FROM `' . _DB_PREFIX_ . 'ms_moto`
             WHERE `id_moto` = ' . $idMoto . ' AND `active` = 1'
        );
        if (!$row) {
            return null; // moto supprimée ou désactivée : garage réputé vide
        }

        $name = $row['core_name'] !== '' ? $row['core_name'] : $row['nom_fr'];

        // Même libellé que le bandeau de contexte (ANNÉE + MODÈLE), pour que le
        // header et la page racontent la même chose.
        // Détail de la sélection, pour que la modale du header rejoue sa cascade
        // Marque → Année → Pratique → Modèle depuis le SERVEUR. Sans lui, seule une
        // sélection faite dans la modale (mémorisée en localStorage) pouvait être
        // restaurée : moto armée par ?moto=, par le hub ou par un cookie encore
        // valide → modale vierge malgré la moto affichée en haut de page.
        // Codes de marque = ceux du formulaire (cf. microfiches/selectordata).
        $marqueCodes = ['KTM' => 'ktm', 'HQV' => 'husqvarna', 'GASGAS' => 'gasgas'];
        $sel = [
            'marque'      => isset($marqueCodes[$row['marque']]) ? $marqueCodes[$row['marque']] : '',
            'annee'       => (int) $row['annee'],
            'type'        => (string) $row['type'],
            'modeleLabel' => (string) $row['core_name'],
        ];

        return [
            'id'       => $idMoto,
            'label'    => trim($row['annee'] . ' ' . $name),
            'sel_json' => json_encode($sel),
        ];
    }

    /** La catégorie appartient-elle à l'un des sous-arbres filtrables (nested set) ? */
    private function isMountabilitySubtree($idCategory)
    {
        $cat = new Category((int) $idCategory);
        if (!$cat->id) {
            return false;
        }

        foreach (self::MOUNTABILITY_ROOT_CATEGORIES as $idRoot) {
            $root = new Category((int) $idRoot);
            if (!$root->id) {
                continue; // racine supprimée ou pas encore créée : on ignore
            }
            if ($cat->nleft >= $root->nleft && $cat->nright <= $root->nright) {
                return true;
            }
        }

        return false;
    }


    // ─────────────────────────────────────────────────────────────────────────
    // Back-office : onglet « Montabilité » de la fiche produit (v1.2.0)
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Ajoute l'onglet au formulaire produit. Tout enfant de la racine du
     * formulaire devient un onglet (NavigationTabType). Lecture seule, sauf la
     * case « toutes les motos » (liste universelle, jamais touchée par un import).
     */
    public function hookActionProductFormBuilderModifier(array $params)
    {
        $idProduct = isset($params['id']) ? (int) $params['id'] : 0;
        if (!$idProduct || empty($params['form_builder'])) {
            return;
        }
        try {
            $summary = MsMountabilityProductAdmin::summary(
                $idProduct,
                self::MOUNTABILITY_ROOT_CATEGORIES,
                (int) $this->context->language->id
            );
        } catch (\Throwable $e) {
            return; // jamais bloquer la fiche produit pour un onglet d'information
        }

        /** @var \Symfony\Component\Form\FormBuilderInterface $builder */
        $builder = $params['form_builder'];
        $builder->add('ms_mountability', \Symfony\Component\Form\Extension\Core\Type\FormType::class, [
            'label'    => 'Montabilité',
            'required' => false,
        ]);
        $tab = $builder->get('ms_mountability');
        $tab->add('ms_overview', \PrestaShopBundle\Form\Admin\Type\CustomContentType::class, [
            'mapped'   => false,
            'label'    => false,
            'template' => '@Modules/megaservice_mountability/views/templates/admin/product_overview.html.twig',
            'data'     => ['ms' => $summary],
        ]);
        if ($summary['in_scope'] || $summary['is_universal']) {
            $tab->add('ms_universal', \PrestaShopBundle\Form\Admin\Type\SwitchType::class, [
                'label'    => 'Compatible avec toutes les motos',
                'required' => false,
                'data'     => $summary['is_universal'],
                'disabled' => !$summary['has_reference'],
                'help'     => 'Pour les accessoires qui montent sur toutes les motos (coques smartphone…). Enregistré dans la liste « Produits compatibles avec toutes les motos » du module, jamais modifiée par un import. Décocher retire de la liste le produit et ses déclinaisons.',
            ]);
        }
        $tab->add('ms_list', \PrestaShopBundle\Form\Admin\Type\CustomContentType::class, [
            'mapped'   => false,
            'label'    => false,
            'template' => '@Modules/megaservice_mountability/views/templates/admin/product_motos.html.twig',
            'data'     => [
                'ms'      => $summary,
                'ms_url'  => $this->baseUrl(),
                'ms_csrf' => $this->csrf(),
            ],
        ]);
    }

    /** Enregistre la case « toutes les motos » (seulement si elle a changé). */
    public function hookActionAfterUpdateProductFormHandler(array $params)
    {
        $idProduct = isset($params['id']) ? (int) $params['id'] : 0;
        $data      = isset($params['form_data']['ms_mountability']) ? $params['form_data']['ms_mountability'] : null;
        if (!$idProduct || !is_array($data) || !array_key_exists('ms_universal', $data) || $data['ms_universal'] === null) {
            return;
        }
        try {
            $change = MsMountabilityProductAdmin::setUniversal($idProduct, (bool) $data['ms_universal']);
        } catch (\Throwable $e) {
            // ne jamais bloquer l'enregistrement du produit ; l'erreur est tracée
            PrestaShopLogger::addLog('Montabilité : case « toutes les motos » non enregistrée pour #' . $idProduct . ' : ' . $e->getMessage(), 3, null, 'Product', $idProduct, true);
            return;
        }
        if ($change !== '') {
            PrestaShopLogger::addLog(
                'Montabilité : produit #' . $idProduct . ' — liste « toutes les motos » : ' . $change,
                1, null, 'Product', $idProduct, true, (int) $this->context->employee->id
            );
        }
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Back-office : import par lots (v1.1.0)
    // ─────────────────────────────────────────────────────────────────────────

    const MODE_LABELS = [
        MsMountabilityLots::MODE_ADD           => 'Ajouter',
        MsMountabilityLots::MODE_REPLACE_REF   => 'Remplacer par référence',
        MsMountabilityLots::MODE_REPLACE_BRAND => 'Remplacer tout (une marque)',
        MsMountabilityLots::MODE_RESTORE       => 'Restauration',
        MsMountabilityLots::MODE_LEGACY        => 'Reprise de l\'existant',
    ];

    const STATUS_LABELS = [
        MsMountabilityLots::ST_LOADING   => ['Chargement', 'info'],
        MsMountabilityLots::ST_SIMULATED => ['Simulé, à confirmer', 'warning'],
        MsMountabilityLots::ST_APPLYING  => ['Application en cours', 'info'],
        MsMountabilityLots::ST_APPLIED   => ['Appliqué', 'success'],
        MsMountabilityLots::ST_FAILED    => ['Échec, rien modifié', 'danger'],
        MsMountabilityLots::ST_CANCELLED => ['Annulé', 'default'],
        MsMountabilityLots::ST_RESTORED  => ['Restauré', 'default'],
    ];

    public function getContent()
    {
        $out = '';

        // Self-heal : un install() historique a pu échouer avant registerHook
        // (cf. bug d'index 1089), ou tourner avant l'ajout d'un hook. Un simple
        // passage sur cet écran raccroche les hooks manquants, sans réinstaller.
        $healed = [];
        foreach (array_merge(['displayFooterProduct', 'actionFrontControllerSetMedia', 'actionFacetedSearchFilters'], self::PRODUCT_ADMIN_HOOKS) as $h) {
            if (!$this->isRegisteredInHook($h)) {
                $this->registerHook($h);
                $healed[] = $h;
            }
        }
        if ($healed) {
            $out .= $this->displayConfirmation($this->l('Hooks ré-enregistrés : ') . implode(', ', $healed));
        }

        if (!$this->getPermission('configure')) {
            return $this->displayError($this->l('Accès refusé : droit de configuration du module requis.'));
        }

        $svc   = new MsMountabilityLots();
        $ready = MsMountabilitySchema::isReady(Db::getInstance(), $svc->tables());

        if ($ready && Tools::getValue('msm_ajax')) {
            $this->ajaxResponse($svc);
        }
        if ($ready && Tools::getValue('msm_download')) {
            $this->download($svc);
        }

        if (Tools::isSubmit('submitMsMountabilityUniversal')) {
            if (!$this->checkCsrf()) {
                $out .= $this->displayError($this->l('Jeton de sécurité invalide : rechargez la page.'));
            } else {
                $refs = MsMountability::parseReferenceList((string) Tools::getValue('universal_refs'));
                Configuration::updateValue(MsMountability::CONFIG_UNIVERSAL_REFS, implode("\n", $refs));
                $out .= $this->displayConfirmation(sprintf($this->l('%d référence(s) universelle(s) enregistrée(s).'), count($refs)));
            }
        }

        if (!$ready) {
            return $out . $this->displayError(
                $this->l('Le schéma de la version 1.1.0 n\'est pas en place (colonnes source / id_lot, tables des lots). Lancer la migration : php modules/megaservice_mountability/scripts/migrate_1_1_0.php --apply')
            ) . $this->renderUniversalForm();
        }

        $svc->purgeStale();

        if (Tools::isSubmit('submitMsmUpload')) {
            $res = $this->handleUpload($svc);
            if ($res['id_lot']) {
                Tools::redirectAdmin($this->baseUrl() . '&msm_lot=' . (int) $res['id_lot']);
            }
            $out .= $this->displayError($res['error']);
        }
        if (Tools::isSubmit('submitMsmCancel') && $this->checkCsrf()) {
            $svc->cancel((int) Tools::getValue('id_lot'));
            $out .= $this->displayConfirmation($this->l('Lot annulé : la table n\'a pas été modifiée.'));
        }
        if (Tools::isSubmit('submitMsmResimulate') && $this->checkCsrf()) {
            $sim = $svc->simulate((int) Tools::getValue('id_lot'));
            if (!empty($sim['error'])) {
                $out .= $this->displayError($sim['error']);
            }
        }
        if (Tools::isSubmit('submitMsmRestore')) {
            if (!$this->checkCsrf() || Tools::getValue('confirm_restore') !== 'RESTAURER') {
                $out .= $this->displayError($this->l('Restauration non confirmée : saisissez RESTAURER.'));
            } else {
                $r = $svc->restore((int) Tools::getValue('id_lot'), $this->employeeInfo());
                $out .= $r['ok']
                    ? $this->displayConfirmation(sprintf($this->l('Restauration faite (lot #%d).'), $r['id_lot']))
                    : $this->displayError($this->l('Restauration impossible, rien n\'a été modifié : ') . $r['error']);
            }
        }

        $this->context->controller->addJS($this->_path . 'views/js/admin-import.js');

        $idLot     = (int) Tools::getValue('msm_lot');
        $idRestore = (int) Tools::getValue('msm_restore');
        $out .= '<div id="msm-import" data-url="' . $this->h($this->baseUrl()) . '" data-csrf="' . $this->h($this->csrf()) . '">';
        if ($idLot && ($lot = $svc->getLot($idLot))) {
            $out .= $this->renderLot($svc, $lot);
        } elseif ($idRestore) {
            $out .= $this->renderRestoreConfirm($svc, $idRestore);
        } else {
            $out .= $this->renderUploadForm($svc);
        }
        $out .= $this->renderHistory($svc) . '</div>';

        return $out . $this->renderUniversalForm();
    }

    // ── Sécurité ────────────────────────────────────────────────────────────

    private function csrf()
    {
        return hash_hmac('sha256', 'msm|' . (int) $this->context->employee->id, _COOKIE_KEY_);
    }

    private function checkCsrf()
    {
        return hash_equals($this->csrf(), (string) Tools::getValue('msm_csrf'));
    }

    private function csrfField()
    {
        return '<input type="hidden" name="msm_csrf" value="' . $this->h($this->csrf()) . '">';
    }

    private function baseUrl()
    {
        return $this->context->link->getAdminLink('AdminModules', true, [], ['configure' => $this->name]);
    }

    private function employeeInfo()
    {
        $e = $this->context->employee;

        return ['id' => (int) $e->id, 'name' => trim($e->firstname . ' ' . $e->lastname)];
    }

    // ── Actions ─────────────────────────────────────────────────────────────

    /** @return array{id_lot:int,error:string} */
    private function handleUpload(MsMountabilityLots $svc)
    {
        if (!$this->checkCsrf()) {
            return ['id_lot' => 0, 'error' => $this->l('Jeton de sécurité invalide : rechargez la page.')];
        }
        $f = isset($_FILES['csv']) ? $_FILES['csv'] : null;
        if (!$f || $f['error'] === UPLOAD_ERR_NO_FILE) {
            return ['id_lot' => 0, 'error' => $this->l('Aucun fichier choisi.')];
        }
        if (in_array($f['error'], [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) {
            return ['id_lot' => 0, 'error' => sprintf(
                $this->l('Fichier trop volumineux pour le serveur (limite PHP : %s par fichier, %s par envoi).'),
                ini_get('upload_max_filesize'), ini_get('post_max_size')
            )];
        }
        if ($f['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($f['tmp_name'])) {
            return ['id_lot' => 0, 'error' => sprintf($this->l('Réception du fichier en échec (code %d).'), (int) $f['error'])];
        }

        return $svc->create(
            $f['tmp_name'],
            (string) $f['name'],
            (string) Tools::getValue('mode'),
            (string) Tools::getValue('marque'),
            (bool) Tools::getValue('include_manual'),
            $this->employeeInfo()
        );
    }

    /** Réponses JSON du chargement par tranches et de l'application. */
    private function ajaxResponse(MsMountabilityLots $svc)
    {
        $idLot = (int) Tools::getValue('id_lot');
        $resp  = ['ok' => false, 'error' => $this->l('Jeton de sécurité invalide : rechargez la page.')];

        if ($this->checkCsrf()) {
            switch (Tools::getValue('msm_ajax')) {
                case 'load':
                    @set_time_limit(300);
                    $r = $svc->loadChunk($idLot);
                    $resp = ['ok' => $r['error'] === '', 'error' => $r['error'], 'done' => $r['done'],
                             'progress' => $r['progress'], 'lines' => $r['lines']];
                    break;

                case 'simulate':
                    // ~30 s pour un fichier KTM complet : on termine même si la
                    // connexion est coupée, la page suit ensuite le statut.
                    ignore_user_abort(true);
                    @set_time_limit(0);
                    $sim  = $svc->simulate($idLot);
                    $resp = ['ok' => empty($sim['error']), 'error' => isset($sim['error']) ? $sim['error'] : ''];
                    break;

                case 'apply':
                    $lot   = $svc->getLot($idLot);
                    $error = '';
                    if (!$lot) {
                        $error = $this->l('Lot introuvable.');
                    } elseif (Tools::getValue('confirm_ok') !== '1') {
                        $error = $this->l('Cochez la case de confirmation.');
                    } elseif ($lot['mode'] === MsMountabilityLots::MODE_REPLACE_BRAND
                        && Tools::strtoupper(trim((string) Tools::getValue('confirm_brand'))) !== $lot['marque']) {
                        $error = sprintf($this->l('Saisissez la marque %s pour confirmer.'), $lot['marque']);
                    } elseif ($lot['include_manual'] && trim((string) Tools::getValue('confirm_manual')) !== 'SUPPRIMER') {
                        $error = $this->l('Saisissez SUPPRIMER pour confirmer la suppression des lignes manuel_script.');
                    }
                    if ($error !== '') {
                        $resp = ['ok' => false, 'error' => $error];
                        break;
                    }
                    // L'application continue même si le navigateur ou un proxy
                    // coupe la connexion : la page interroge ensuite le statut.
                    ignore_user_abort(true);
                    @set_time_limit(0);
                    $r = $svc->apply($idLot);
                    $resp = ['ok' => $r['ok'], 'error' => $r['error'], 'seconds' => $r['seconds']];
                    break;

                case 'product_motos':
                    $motos = MsMountabilityProductAdmin::motos((int) Tools::getValue('id_product'));
                    $resp  = ['ok' => true, 'error' => '', 'motos' => $motos];
                    break;

                case 'status':
                    $lot  = $svc->getLot($idLot);
                    $resp = ['ok' => (bool) $lot, 'error' => $lot ? '' : $this->l('Lot introuvable.'),
                             'status' => $lot ? $lot['status'] : '', 'message' => $lot ? (string) $lot['message'] : ''];
                    break;

                default:
                    $resp = ['ok' => false, 'error' => 'Action inconnue.'];
            }
        }

        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($resp, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        exit;
    }

    /** Téléchargements : modèle, export de l'existant, sauvegarde d'un lot. */
    private function download(MsMountabilityLots $svc)
    {
        if (!$this->checkCsrf()) {
            die('Jeton de sécurité invalide.');
        }
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        $what = (string) Tools::getValue('msm_download');

        if ($what === 'template') {
            header('Content-Type: text/csv; charset=utf-8');
            header('Content-Disposition: attachment; filename="montabilite_modele.csv"');
            echo "reference;id_moto;marque\n";
            echo "00000000000;F0000A0;KTM\n00000000000;F0000A1;KTM\n00000000001;F0000A0;KTM\n";
            exit;
        }

        if ($what === 'export') {
            $marque = MsMountabilityImporter::normalizeMarque((string) Tools::getValue('marque'));
            @set_time_limit(0);
            header('Content-Type: text/csv; charset=utf-8');
            header('Content-Disposition: attachment; filename="montabilite_' . ($marque !== '' ? Tools::strtolower($marque) : 'toutes') . '_' . date('Ymd_His') . '.csv"');
            echo "reference;id_moto;marque;source;id_lot\n";
            $svc->streamRows($marque !== '' ? 'm.`marque` = "' . pSQL($marque) . '"' : '', static function (array $r) {
                echo MsMountabilityLots::csvLine([$r['reference'], $r['id_moto_constructeur'], $r['marque'], $r['source'], $r['id_lot']]);
            });
            exit;
        }

        if ($what === 'backup') {
            $lot  = $svc->getLot((int) Tools::getValue('id_lot'));
            $path = $lot ? $svc->backupPath($lot['backup_file']) : '';
            if ($path === '') {
                die('Sauvegarde introuvable.');
            }
            header('Content-Type: application/gzip');
            header('Content-Length: ' . filesize($path));
            header('Content-Disposition: attachment; filename="' . basename($path) . '"');
            readfile($path);
            exit;
        }

        die('Téléchargement inconnu.');
    }

    // ── Rendu ───────────────────────────────────────────────────────────────

    private function h($s)
    {
        return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
    }

    private function n($v)
    {
        return number_format((int) $v, 0, ',', "\u{202F}");
    }

    private function dlUrl(array $params)
    {
        return $this->baseUrl() . '&' . http_build_query($params + ['msm_csrf' => $this->csrf()]);
    }

    private function statusBadge($status)
    {
        $s = isset(self::STATUS_LABELS[$status]) ? self::STATUS_LABELS[$status] : [$status, 'default'];

        return '<span class="label label-' . $s[1] . '">' . $this->h($s[0]) . '</span>';
    }

    /** Tableau marque × source. $after optionnel : colonne « après ». */
    private function countsTable(array $before, array $after = null, $afterLabel = 'Après')
    {
        $brands = array_unique(array_merge(array_keys($before['by']), $after ? array_keys($after['by']) : []));
        sort($brands);
        $rows = '';
        foreach ($brands as $b) {
            foreach ([MsMountabilitySchema::SOURCE_TOOL, MsMountabilitySchema::SOURCE_MANUAL] as $src) {
                $bv = isset($before['by'][$b][$src]) ? $before['by'][$b][$src] : 0;
                $av = ($after && isset($after['by'][$b][$src])) ? $after['by'][$b][$src] : 0;
                if (!$bv && !$av) {
                    continue;
                }
                $rows .= '<tr><td>' . $this->h($b) . '</td><td>' . $this->h($src) . '</td><td class="text-right">' . $this->n($bv) . '</td>'
                    . ($after ? '<td class="text-right">' . $this->n($av) . '</td><td class="text-right">' . $this->delta($av - $bv) . '</td>' : '') . '</tr>';
            }
        }
        $rows .= '<tr><th colspan="2">Total</th><th class="text-right">' . $this->n($before['total']) . '</th>'
            . ($after ? '<th class="text-right">' . $this->n($after['total']) . '</th><th class="text-right">' . $this->delta($after['total'] - $before['total']) . '</th>' : '') . '</tr>';

        return '<table class="table table-condensed"><thead><tr><th>Marque</th><th>Source</th><th class="text-right">Avant</th>'
            . ($after ? '<th class="text-right">' . $this->h($afterLabel) . '</th><th class="text-right">Écart</th>' : '')
            . '</tr></thead><tbody>' . $rows . '</tbody></table>';
    }

    private function delta($d)
    {
        return $d === 0 ? '0' : ($d > 0 ? '+' : '−') . $this->n(abs($d));
    }

    private function renderUploadForm(MsMountabilityLots $svc)
    {
        $modes = '';
        $help  = [
            MsMountabilityLots::MODE_ADD           => 'ajoute les paires (référence, moto) absentes ; celles déjà en base sont ignorées et comptées en doublons.',
            MsMountabilityLots::MODE_REPLACE_REF   => 'remplace toutes les lignes des références présentes dans le fichier ; les autres références ne bougent pas.',
            MsMountabilityLots::MODE_REPLACE_BRAND => 'remplace les lignes de la marque choisie posées par l\'outil d\'export ; les autres marques ne bougent pas.',
        ];
        foreach (MsMountabilityLots::MODES as $m) {
            $modes .= '<div class="radio"><label><input type="radio" name="mode" value="' . $m . '" required> <strong>'
                . $this->h(self::MODE_LABELS[$m]) . '</strong> : ' . $this->h($help[$m]) . '</label></div>';
        }
        $brands = '<option value="">— aucune —</option>';
        foreach (MsMountabilityLots::BRANDS as $b) {
            $brands .= '<option value="' . $b . '">' . $b . '</option>';
        }
        $exports = '';
        foreach (array_merge([''], MsMountabilityLots::BRANDS) as $b) {
            $exports .= ' <a class="btn btn-default btn-sm" href="' . $this->h($this->dlUrl(['msm_download' => 'export', 'marque' => $b])) . '"><i class="icon-download"></i> '
                . ($b === '' ? 'Tout' : $b) . '</a>';
        }

        return '<div class="panel">
            <h3><i class="icon-upload"></i> Import de la montabilité</h3>
            <p>En base aujourd\'hui :</p>' . $this->countsTable($svc->countsByBrand()) . '
            <p>
              <a class="btn btn-default btn-sm" href="' . $this->h($this->dlUrl(['msm_download' => 'template'])) . '"><i class="icon-file-text"></i> Modèle de fichier</a>
              &nbsp; Exporter l\'existant :' . $exports . '
            </p>
            <form method="post" enctype="multipart/form-data" class="form-horizontal" id="msm-upload-form">' . $this->csrfField() . '
              <div class="form-group">
                <label class="control-label col-lg-3 required">Mode</label>
                <div class="col-lg-9">' . $modes . '
                  <p class="help-block">Aucun mode par défaut. Rien n\'est écrit avant la simulation et votre confirmation.</p>
                </div>
              </div>
              <div class="form-group">
                <label class="control-label col-lg-3">Marque</label>
                <div class="col-lg-3"><select name="marque" class="form-control">' . $brands . '</select></div>
                <div class="col-lg-6"><p class="help-block">Obligatoire pour « Remplacer tout » (une marque au minimum, jamais toute la table).
                  Si une marque est choisie, toute ligne du fichier d\'une autre marque bloque l\'import.</p></div>
              </div>
              <div class="form-group">
                <label class="control-label col-lg-3">Lignes manuel_script</label>
                <div class="col-lg-9"><div class="checkbox"><label><input type="checkbox" name="include_manual" value="1">
                  Les supprimer aussi lors d\'un remplacement (confirmation renforcée). Par défaut, elles sont conservées.</label></div></div>
              </div>
              <div class="form-group">
                <label class="control-label col-lg-3 required">Fichier CSV</label>
                <div class="col-lg-9">
                  <input type="file" name="csv" accept=".csv,.txt" required>
                  <p class="help-block">Fichier de l\'outil d\'export : en-tête <code>reference;id_moto;marque</code>, UTF-8 (Windows-1252 accepté et converti),
                    séparateur « ; », « , » ou tabulation. Pas de limite propre au module ; limite du serveur : '
                    . $this->h(ini_get('upload_max_filesize')) . ' par fichier, ' . $this->h(ini_get('post_max_size')) . ' par envoi.</p>
                </div>
              </div>
              <div class="panel-footer">
                <button type="submit" name="submitMsmUpload" class="btn btn-default pull-right"><i class="process-icon-upload"></i> Charger et simuler</button>
              </div>
            </form>
        </div>';
    }

    private function renderLot(MsMountabilityLots $svc, array $lot)
    {
        $id    = (int) $lot['id_lot'];
        $load  = isset($lot['stats']['load']) ? $lot['stats']['load'] : [];
        $sim   = isset($lot['stats']['sim']) ? $lot['stats']['sim'] : [];
        $title = 'Lot #' . $id . ' : ' . (isset(self::MODE_LABELS[$lot['mode']]) ? self::MODE_LABELS[$lot['mode']] : $lot['mode'])
            . ($lot['marque'] !== '' ? ' ' . $lot['marque'] : '');

        $meta = '<table class="table table-condensed"><tbody>'
            . '<tr><td>Statut</td><td>' . $this->statusBadge($lot['status']) . ($lot['message'] !== '' && $lot['message'] !== null ? ' ' . $this->h($lot['message']) : '') . '</td></tr>'
            . '<tr><td>Fichier</td><td>' . $this->h($lot['filename']) . ' (' . $this->n(ceil($lot['file_size'] / 1024)) . ' Ko, ' . $this->h($lot['encoding'])
            . ', séparateur « ' . $this->h(MsMountabilityCsv::delimiterLabel($lot['delimiter'])) . ' »)'
            . ($lot['tool_version'] !== '' ? ' · outil ' . $this->h($lot['tool_version']) : '') . '</td></tr>'
            . '<tr><td>Créé</td><td>' . $this->h($lot['date_add']) . ' par ' . $this->h($lot['employee_name']) . '</td></tr>'
            . ($lot['include_manual'] ? '<tr><td>Option</td><td><strong>Lignes manuel_script incluses dans le remplacement</strong></td></tr>' : '')
            . '</tbody></table>';

        $html = '<div class="panel"><h3><i class="icon-tasks"></i> ' . $this->h($title) . '</h3>' . $meta;

        if ($lot['status'] === MsMountabilityLots::ST_LOADING) {
            return $html . '<div data-msm-loading="' . $id . '">
                <p>Chargement du fichier dans la table de préparation. La montabilité du site n\'est pas modifiée.</p>
                <div class="progress"><div class="progress-bar" role="progressbar" style="width:0%" data-msm-bar>0 %</div></div>
                <p data-msm-msg></p></div></div>';
        }

        // Chargement.
        if ($load) {
            $rej = '';
            foreach ($load['rejected'] as $reason => $count) {
                $label = isset(MsMountabilityCsv::REASONS[$reason]) ? MsMountabilityCsv::REASONS[$reason] : $reason;
                $rej  .= '<li>' . $this->h($label) . ' : <strong>' . $this->n($count) . '</strong>'
                    . (in_array($reason, MsMountabilityCsv::BLOCKING_REASONS, true) ? ' <span class="label label-danger">bloquant</span>' : '') . '</li>';
            }
            $html .= '<h4>Fichier</h4><ul>'
                . '<li>Lignes lues : <strong>' . $this->n($load['lines']) . '</strong>, valides : <strong>' . $this->n($load['valid']) . '</strong></li>'
                . '<li>Doublons dans le fichier (même paire répétée) : <strong>' . $this->n($load['file_dups']) . '</strong></li>'
                . ($rej !== '' ? '<li>Lignes rejetées :<ul>' . $rej . '</ul></li>' : '<li>Lignes rejetées : <strong>0</strong></li>')
                . '</ul>';
            if (!empty($load['samples'])) {
                $tr = '';
                foreach ($load['samples'] as $s) {
                    $tr .= '<tr><td>' . (int) $s['line'] . '</td><td>' . $this->h(isset(MsMountabilityCsv::REASONS[$s['reason']]) ? MsMountabilityCsv::REASONS[$s['reason']] : $s['reason'])
                        . '</td><td><code>' . $this->h($s['raw']) . '</code></td></tr>';
                }
                $html .= '<details><summary>Exemples de lignes rejetées (' . count($load['samples']) . ' premières)</summary>'
                    . '<table class="table table-condensed"><thead><tr><th>Ligne</th><th>Motif</th><th>Contenu</th></tr></thead><tbody>' . $tr . '</tbody></table></details>';
            }
        }

        // Simulation.
        if ($sim) {
            foreach ($sim['blocking'] as $b) {
                $html .= '<div class="alert alert-danger">' . $this->h($b) . '</div>';
            }
            foreach ($sim['warnings'] as $w) {
                $html .= '<div class="alert alert-warning">' . $this->h($w) . '</div>';
            }
            $html .= '<h4>Simulation</h4><ul>'
                . '<li>Lignes à ajouter : <strong>' . $this->n($sim['added_net']) . '</strong></li>'
                . '<li>Lignes supprimées : <strong>' . $this->n($sim['deleted_net']) . '</strong>'
                . ($sim['scope_rows'] ? ' (périmètre remplacé : ' . $this->n($sim['scope_rows']) . ' lignes, dont ' . $this->n($sim['unchanged']) . ' identiques remises en place)' : '') . '</li>'
                . '<li>Doublons ignorés : <strong>' . $this->n($sim['dups_in_base']) . '</strong> déjà en base (conservés tels quels), <strong>'
                . $this->n($sim['dups_in_file']) . '</strong> répétés dans le fichier</li>'
                . ($lot['mode'] === MsMountabilityLots::MODE_REPLACE_BRAND && !$lot['include_manual']
                    ? '<li>Lignes manuel_script ' . $this->h($lot['marque']) . ' conservées : <strong>' . $this->n($sim['manual_kept']) . '</strong></li>' : '')
                . '<li>Motos inconnues (serials absents du référentiel) : <strong>' . $this->n($sim['serials_unknown']) . '</strong> sur ' . $this->n($sim['serials_total']) . ' serials</li>'
                . '<li>Références absentes du catalogue (avertissement, importées quand même) : <strong>' . $this->n($sim['refs_absent']) . '</strong> sur ' . $this->n($sim['refs_total']) . '</li>'
                . (!empty($sim['universal_in_file']) ? '<li>Produits universels présents dans le fichier (sans effet, ils restent « toutes les motos ») : '
                    . $this->h(implode(', ', $sim['universal_in_file'])) . '</li>' : '')
                . '</ul>';
            $html .= $this->countsTable($sim['before'], $sim['after_expected'], 'Après (prévu)');

            if (!empty($sim['serials_unknown_top'])) {
                $li = '';
                foreach ($sim['serials_unknown_top'] as $u) {
                    $li .= '<li><code>' . $this->h($u['serial']) . '</code> : ' . $this->n($u['n']) . ' lignes</li>';
                }
                $html .= '<details><summary>Serials inconnus les plus fréquents (200 max.)</summary><ul>' . $li . '</ul></details>';
            }
            if (!empty($sim['refs_absent_sample'])) {
                $html .= '<details><summary>Références absentes du catalogue (200 premières)</summary><p><code>'
                    . $this->h(implode(' ', $sim['refs_absent_sample'])) . '</code></p></details>';
            }
        }

        // Résultat.
        if (in_array($lot['status'], [MsMountabilityLots::ST_APPLIED, MsMountabilityLots::ST_RESTORED], true) && !empty($lot['stats']['after'])) {
            $html .= '<h4>Résultat</h4>';
            if (!empty($lot['stats']['apply'])) {
                $html .= '<p>Appliqué le ' . $this->h($lot['date_applied']) . ' en ' . $this->h($lot['stats']['apply']['seconds']) . ' s.</p>';
            }
            $html .= $this->countsTable($sim ? $sim['before'] : $lot['stats']['before'], $lot['stats']['after'], 'Après (réel)');
            if ($lot['backup_file'] !== '') {
                $html .= '<p><a class="btn btn-default btn-sm" href="' . $this->h($this->dlUrl(['msm_download' => 'backup', 'id_lot' => $id])) . '"><i class="icon-download"></i> Sauvegarde d\'avant import ('
                    . $this->n($lot['backup_rows']) . ' lignes)</a></p>';
            }
        }

        // Confirmation.
        $form = '';
        if ($lot['status'] === MsMountabilityLots::ST_SIMULATED && empty($sim['blocking'])) {
            $form .= '<form data-msm-apply="' . $id . '" class="well">'
                . '<div class="checkbox"><label><input type="checkbox" name="confirm_ok" value="1"> J\'ai vérifié la simulation'
                . ($lot['mode'] !== MsMountabilityLots::MODE_ADD ? ' ; une sauvegarde du périmètre est faite automatiquement avant l\'écriture' : '') . '.</label></div>';
            if ($lot['mode'] === MsMountabilityLots::MODE_REPLACE_BRAND) {
                $form .= '<p>Saisissez la marque <strong>' . $this->h($lot['marque']) . '</strong> pour confirmer : <input type="text" name="confirm_brand" autocomplete="off" style="width:120px"></p>';
            }
            if ($lot['include_manual']) {
                $form .= '<p>Les lignes manuel_script du périmètre seront supprimées. Saisissez <strong>SUPPRIMER</strong> : <input type="text" name="confirm_manual" autocomplete="off" style="width:120px"></p>';
            }
            $form .= '<button type="submit" class="btn btn-primary"><i class="icon-check"></i> Appliquer</button> <span data-msm-msg></span></form>';
        }
        $actions = '';
        if (in_array($lot['status'], [MsMountabilityLots::ST_SIMULATED, MsMountabilityLots::ST_FAILED], true) && $lot['file_path'] !== '') {
            $actions .= '<button type="submit" name="submitMsmResimulate" class="btn btn-default"><i class="icon-refresh"></i> Relancer la simulation</button> ';
        }
        if (in_array($lot['status'], [MsMountabilityLots::ST_LOADING, MsMountabilityLots::ST_SIMULATED, MsMountabilityLots::ST_FAILED], true)) {
            $actions .= '<button type="submit" name="submitMsmCancel" class="btn btn-default"><i class="icon-remove"></i> Annuler le lot</button> ';
        }
        if ($actions !== '') {
            $form .= '<form method="post" action="' . $this->h($this->baseUrl() . '&msm_lot=' . $id) . '">' . $this->csrfField()
                . '<input type="hidden" name="id_lot" value="' . $id . '">' . $actions . '</form>';
        }

        return $html . $form . '<p><a href="' . $this->h($this->baseUrl()) . '">← Nouvel import</a></p></div>';
    }

    private function renderRestoreConfirm(MsMountabilityLots $svc, $idLot)
    {
        $c = $svc->canRestore($idLot);
        if (!$c['ok']) {
            return $this->displayError($c['reason']) . $this->renderUploadForm($svc);
        }

        return '<div class="panel"><h3><i class="icon-undo"></i> Restaurer l\'état d\'avant le lot #' . (int) $idLot . '</h3>
            <ul><li>Lignes posées par ce lot, supprimées : <strong>' . $this->n($c['delete']) . '</strong> (elles sont sauvegardées avant)</li>
                <li>Lignes de la sauvegarde, réinsérées : <strong>' . $this->n($c['reinsert']) . '</strong></li></ul>
            <form method="post" action="' . $this->h($this->baseUrl()) . '" class="well">' . $this->csrfField() . '
              <input type="hidden" name="id_lot" value="' . (int) $idLot . '">
              <p>Une seule transaction : en cas d\'erreur, rien n\'est modifié. Saisissez <strong>RESTAURER</strong> :
                <input type="text" name="confirm_restore" autocomplete="off" style="width:120px"></p>
              <button type="submit" name="submitMsmRestore" class="btn btn-warning"><i class="icon-undo"></i> Restaurer</button>
              <a class="btn btn-default" href="' . $this->h($this->baseUrl()) . '">Annuler</a>
            </form></div>';
    }

    private function renderHistory(MsMountabilityLots $svc)
    {
        $rows = '';
        foreach ($svc->history(30) as $l) {
            $sim   = isset($l['stats']['sim']) ? $l['stats']['sim'] : [];
            $tot   = '';
            if (!empty($l['stats']['after'])) {
                $before = $sim ? $sim['before']['total'] : (isset($l['stats']['before']['total']) ? $l['stats']['before']['total'] : null);
                $tot = ($before !== null ? $this->n($before) . ' → ' : '') . $this->n($l['stats']['after']['total']);
            } elseif (isset($l['stats']['legacy']['rows'])) {
                $tot = $this->n($l['stats']['legacy']['rows']) . ' lignes';
            }
            $moves = $sim ? '+' . $this->n($sim['added_net']) . ' / −' . $this->n($sim['deleted_net']) . ' / ' . $this->n($sim['dups_in_base'] + $sim['dups_in_file']) . ' doubl.' : '';
            $links = '<a href="' . $this->h($this->baseUrl() . '&msm_lot=' . (int) $l['id_lot']) . '">détail</a>';
            if ($l['backup_file'] !== '') {
                $links .= ' · <a href="' . $this->h($this->dlUrl(['msm_download' => 'backup', 'id_lot' => (int) $l['id_lot']])) . '">sauvegarde</a>';
            }
            if ($l['status'] === MsMountabilityLots::ST_APPLIED && $svc->canRestore((int) $l['id_lot'])['ok']) {
                $links .= ' · <a href="' . $this->h($this->baseUrl() . '&msm_restore=' . (int) $l['id_lot']) . '">restaurer</a>';
            }
            $rows .= '<tr><td>#' . (int) $l['id_lot'] . '</td><td>' . $this->h($l['date_applied'] ?: $l['date_add']) . '</td><td>' . $this->h($l['employee_name']) . '</td>'
                . '<td>' . $this->h(isset(self::MODE_LABELS[$l['mode']]) ? self::MODE_LABELS[$l['mode']] : $l['mode']) . ($l['include_manual'] ? ' + manuel' : '') . '</td>'
                . '<td>' . $this->h($l['marque']) . '</td><td>' . $this->h($l['filename']) . ($l['tool_version'] !== '' ? ' (' . $this->h($l['tool_version']) . ')' : '') . '</td>'
                . '<td>' . $this->statusBadge($l['status']) . '</td><td class="text-right">' . $moves . '</td><td class="text-right">' . $tot . '</td><td>' . $links . '</td></tr>';
        }

        return '<div class="panel"><h3><i class="icon-time"></i> Historique des imports (30 derniers)</h3>'
            . '<table class="table table-condensed"><thead><tr><th>Lot</th><th>Date</th><th>Utilisateur</th><th>Mode</th><th>Marque</th><th>Fichier</th><th>Statut</th>'
            . '<th class="text-right">Ajout / suppr. / doublons</th><th class="text-right">Total table</th><th></th></tr></thead><tbody>'
            . ($rows !== '' ? $rows : '<tr><td colspan="10">Aucun lot.</td></tr>') . '</tbody></table>'
            . '<p class="help-block">Seul le dernier lot appliqué est restaurable. Les ' . (int) (Configuration::get('MS_MOUNTABILITY_KEEP_BACKUPS') ?: MsMountabilityLots::DEFAULT_KEEP_BACKUPS)
            . ' dernières sauvegardes sont conservées, hors de la racine web.</p></div>';
    }

    /**
     * Produits compatibles avec toutes les motos (coques smartphone…) : ils
     * remontent pour toute moto filtrée, et leur fiche affiche « toutes les
     * motos » au lieu de la liste. Saisie par référence, résolue à l'exécution.
     */
    private function renderUniversalForm()
    {
        $refs = MsMountability::universalReferences();
        $ids  = MsMountability::universalProductIds();
        $found = [];
        if ($ids) {
            $found = Db::getInstance()->executeS(
                'SELECT `id_product`, `reference` FROM `' . _DB_PREFIX_ . 'product`
                 WHERE `id_product` IN (' . implode(',', array_map('intval', $ids)) . ') ORDER BY `reference`'
            ) ?: [];
        }
        $list = '';
        foreach ($found as $f) {
            $list .= '<li>' . htmlspecialchars($f['reference']) . ' (#' . (int) $f['id_product'] . ')</li>';
        }

        return '<div class="panel">
            <h3><i class="icon-globe"></i> ' . $this->l('Produits compatibles avec toutes les motos') . '</h3>
            <form method="post" class="form-horizontal">' . $this->csrfField() . '
                <div class="form-group">
                    <label class="control-label col-lg-3">' . $this->l('Références') . '</label>
                    <div class="col-lg-6">
                        <textarea name="universal_refs" rows="6" class="form-control">' . htmlspecialchars(implode("\n", $refs)) . '</textarea>
                        <p class="help-block">' . $this->l('Une référence par ligne : produit simple, parent ou déclinaison. Ces produits apparaissent pour toute moto filtrée, et leur fiche affiche « Compatible avec toutes les motos ».') . '</p>
                    </div>
                </div>
                ' . ($list ? '<p>' . sprintf($this->l('%d produit(s) trouvé(s) au catalogue :'), count($found)) . '</p><ul>' . $list . '</ul>' : '') . '
                <div class="panel-footer">
                    <button type="submit" name="submitMsMountabilityUniversal" class="btn btn-default pull-right">
                        <i class="process-icon-save"></i> ' . $this->l('Enregistrer') . '
                    </button>
                </div>
            </form>
        </div>';
    }
}
