<?php
/**
 * Module megaservice_microfiches — Vues éclatées OEM pour motos KTM/HQV/GASGAS.
 *
 * V0.1.0 — squelette : install/uninstall + création des 4 tables + ObjectModels.
 * Les hooks sont enregistrés à l'install pour éviter une re-install plus tard,
 * les méthodes hookXxx seront implémentées au fil des PRs suivantes.
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

require_once __DIR__ . '/classes/MsMoto.php';
require_once __DIR__ . '/classes/MsMicroficheCategorie.php';
require_once __DIR__ . '/classes/MsMicrofiche.php';
require_once __DIR__ . '/classes/MsMicroficheHotspot.php';
require_once __DIR__ . '/classes/importers/CsvReader.php';
require_once __DIR__ . '/classes/importers/MotosTaxonomy.php';
require_once __DIR__ . '/classes/importers/MotosImportReport.php';
require_once __DIR__ . '/classes/importers/MotosImporter.php';
require_once __DIR__ . '/classes/importers/MicrofichesTaxonomy.php';
require_once __DIR__ . '/classes/importers/MicrofichesImportReport.php';
require_once __DIR__ . '/classes/importers/MicrofichesImporter.php';
require_once __DIR__ . '/classes/HotspotProductMatcher.php';

class Megaservice_microfiches extends Module
{
    public function __construct()
    {
        $this->name = 'megaservice_microfiches';
        $this->tab = 'front_office_features';
        $this->version = '0.1.0';
        $this->author = 'Megaservice';
        $this->need_instance = 0;
        $this->ps_versions_compliancy = ['min' => '8.0', 'max' => _PS_VERSION_];
        $this->bootstrap = true;

        parent::__construct();

        $this->displayName = $this->l('Megaservice Microfiches');
        $this->description = $this->l('Gestion des vues éclatées (microfiches OEM) pour motos KTM/Husqvarna/GASGAS.');
        $this->confirmUninstall = $this->l('Désinstaller le module ? Les données en base sont conservées.');
    }

    public function install(): bool
    {
        return parent::install()
            && $this->installSql()
            && $this->installTabs()
            && $this->registerHook('displayHeader')
            && $this->registerHook('displayBackOfficeHeader')
            && $this->registerHook('actionProductAdd')
            && $this->registerHook('actionProductUpdate')
            && $this->registerHook('moduleRoutes');
    }

    /**
     * URLs propres (friendly URLs) des pages front du module.
     * Schéma id-based (robuste, comme produits/catégories PS) :
     *   - /motos/{id}-{slug}              → page moto (toutes parties)
     *   - /motos/{id}-{slug}/{partie}     → moto scopée cycle|moteur
     *   - /microfiches/{id}-{slug}        → PDP microfiche
     * Les contrôleurs résolvent par id_moto / id_microfiche ; le slug est SEO.
     */
    public function hookModuleRoutes(array $params): array
    {
        $base = ['fc' => 'module', 'module' => $this->name];

        return [
            // Route partie d'abord (plus spécifique).
            'module-megaservice_microfiches-moto-partie' => [
                'controller' => 'moto',
                'rule'       => 'motos/{id_moto}-{slug}/{partie}',
                'keywords'   => [
                    'id_moto' => ['regexp' => '[0-9]+',          'param' => 'id_moto'],
                    'slug'    => ['regexp' => '[_a-zA-Z0-9-]*',  'param' => 'slug'],
                    'partie'  => ['regexp' => '(?:cycle|moteur)', 'param' => 'partie'],
                ],
                'params'     => $base,
            ],
            'module-megaservice_microfiches-moto' => [
                'controller' => 'moto',
                'rule'       => 'motos/{id_moto}-{slug}',
                'keywords'   => [
                    'id_moto' => ['regexp' => '[0-9]+',         'param' => 'id_moto'],
                    'slug'    => ['regexp' => '[_a-zA-Z0-9-]*', 'param' => 'slug'],
                ],
                'params'     => $base,
            ],
            'module-megaservice_microfiches-microfiche' => [
                'controller' => 'microfiche',
                'rule'       => 'microfiches/{id_microfiche}-{slug}',
                'keywords'   => [
                    'id_microfiche' => ['regexp' => '[0-9]+',         'param' => 'id_microfiche'],
                    'slug'          => ['regexp' => '[_a-zA-Z0-9-]*', 'param' => 'slug'],
                ],
                'params'     => $base,
            ],
            // Adresse sans slug (/microfiches/123) : le contrôleur répond par une 301
            // vers /microfiches/123-{slug}. Identifiant de route distinct : les liens
            // générés passent toujours par la route avec slug ci-dessus.
            'module-megaservice_microfiches-microfiche-sans-slug' => [
                'controller' => 'microfiche',
                'rule'       => 'microfiches/{id_microfiche}',
                'keywords'   => [
                    'id_microfiche' => ['regexp' => '[0-9]+', 'param' => 'id_microfiche'],
                ],
                'params'     => $base,
            ],
        ];
    }

    /**
     * On NE drop PAS les tables à l'uninstall — protection anti-perte de données.
     * Les tabs BO sont supprimés (cosmétique, recréables).
     * Pour réellement nettoyer la base, appeler dropTables() explicitement.
     */
    public function uninstall(): bool
    {
        $this->uninstallTabs();
        return parent::uninstall();
    }

    /**
     * Installe l'arborescence Tabs BO sous le menu "Catalogue" :
     *   AdminCatalog (Catalogue) [existant PS]
     *     └── Microfiches (parent)
     *         ├── Motos          → AdminMsMotos
     *         ├── Microfiches    → AdminMsMicrofiches
     *         └── Catégories     → AdminMsCategories
     *
     * Note PS 8 : on NE peut PAS ajouter un Tab top-level (id_parent=0) qui
     * apparaîtra dans le menu — la racine utilise une whitelist côté
     * Symfony. Il faut s'accrocher sous un Tab existant (Catalogue = logique
     * pour des données catalogue motos/microfiches).
     */
    private function installTabs(): bool
    {
        $catalogId = (int) Tab::getIdFromClassName('AdminCatalog');
        if ($catalogId <= 0) {
            // Très improbable (AdminCatalog est core PS) — fallback id_parent=0.
            $catalogId = 0;
        }

        $parentId = (int) Tab::getIdFromClassName(self::TAB_PARENT_CLASS);
        if ($parentId <= 0) {
            $parentId = $this->createTab(self::TAB_PARENT_CLASS, 'Microfiches', $catalogId);
            if ($parentId <= 0) {
                return false;
            }
        }
        foreach (self::CHILD_TABS as $className => $name) {
            if ((int) Tab::getIdFromClassName($className) > 0) {
                continue; // déjà installé (cas d'un upgrade partiel)
            }
            if ($this->createTab($className, $name, $parentId) <= 0) {
                return false;
            }
        }
        return true;
    }

    private function uninstallTabs(): bool
    {
        // Enfants d'abord pour éviter un parent orphelin (PrestaShop le gère
        // mais on reste explicite).
        $ok = true;
        foreach (self::CHILD_TABS as $className => $_) {
            $ok = $this->deleteTabByClass($className) && $ok;
        }
        $ok = $this->deleteTabByClass(self::TAB_PARENT_CLASS) && $ok;
        return $ok;
    }

    private function createTab(string $className, string $name, int $parentId): int
    {
        $tab             = new Tab();
        $tab->class_name = $className;
        // Tous nos tabs portent le module : le parent "Microfiches" est aussi
        // créé par nous (le module owner permet à PS de les déréférencer
        // proprement à l'uninstall si appelé via Module::uninstall()).
        $tab->module     = $this->name;
        $tab->id_parent  = $parentId;
        $tab->active     = 1;
        // Nom localisé pour toutes les langues installées.
        $tab->name = [];
        foreach (Language::getLanguages(false) as $lang) {
            $tab->name[(int) $lang['id_lang']] = $name;
        }
        return $tab->add() ? (int) $tab->id : 0;
    }

    private function deleteTabByClass(string $className): bool
    {
        $id = (int) Tab::getIdFromClassName($className);
        if ($id <= 0) {
            return true; // rien à supprimer
        }
        $tab = new Tab($id);
        return (bool) $tab->delete();
    }

    /**
     * Hook BO appelé sur chaque page admin. Sert ici à s'assurer que les
     * Tabs sont à jour sans exiger une visite manuelle de la page Configurer.
     *
     * On garde un flag Configuration::MS_MICROFICHES_TABS_VERSION qui doit
     * matcher self::TABS_VERSION (constante incrémentée à chaque ajout de
     * Tab) — si différent, on lance installTabs() et on met à jour le flag.
     * Coût : 1 SELECT Configuration::get() par pageview BO une fois sync'd.
     */
    public function hookDisplayBackOfficeHeader(): void
    {
        if ((int) Configuration::get('MS_MICROFICHES_TABS_VERSION') < self::TABS_VERSION) {
            if ($this->installTabs()) {
                Configuration::updateValue('MS_MICROFICHES_TABS_VERSION', self::TABS_VERSION);
            }
        }

        // Enregistre moduleRoutes sur les installations existantes (ajouté après
        // coup) sans exiger un désinstall/réinstall. Idempotent (1 SELECT/pageview
        // BO une fois enregistré).
        if (!$this->isRegisteredInHook('moduleRoutes')) {
            $this->registerHook('moduleRoutes');
        }
    }

    // =====================================================================
    // PR8 — Rattachement produit ↔ hotspot (par référence OEM).
    // Régime hook = NON-DESTRUCTIF : on ne remplit que les hotspots orphelins.
    // Le réalignement autoritatif se fait via le bouton "Rematcher tout"
    // (cf. getContent / HotspotProductMatcher::matchAll).
    // =====================================================================

    public function hookActionProductAdd(array $params): void
    {
        $this->matchHookProduct($params);
    }

    public function hookActionProductUpdate(array $params): void
    {
        $this->matchHookProduct($params);
    }

    /**
     * Facteur commun aux 2 hooks : résout le produit + sa référence depuis les
     * params du hook, puis lie les hotspots orphelins de même article_ref.
     * Silencieux si produit inactif / sans référence (rien à lier).
     */
    private function matchHookProduct(array $params): void
    {
        $product   = $params['product'] ?? null;
        $idProduct = (int) ($params['id_product'] ?? (is_object($product) ? ($product->id ?? 0) : 0));
        if ($idProduct <= 0) {
            return;
        }

        if (!($product instanceof Product)) {
            $product = new Product($idProduct);
        }
        if (!Validate::isLoadedObject($product) || !(bool) $product->active) {
            return;
        }

        $reference = (string) $product->reference;
        if ($reference === '') {
            return;
        }

        HotspotProductMatcher::matchProduct($idProduct, $reference);
    }

    /**
     * Version courante de la liste CHILD_TABS. À incrémenter à chaque ajout
     * d'un nouveau Tab dans CHILD_TABS pour déclencher l'auto-install sur
     * les installations existantes (sans désinstall/réinstall manuel).
     *
     * Historique :
     *   1 : Motos, Microfiches, Catégories (PR4)
     *   2 : + Hotspots (PR5-bis)
     */
    private const TABS_VERSION = 2;

    /** Classname du Tab parent (top-level) — référencé par les sous-tabs. */
    private const TAB_PARENT_CLASS = 'AdminMsMicrofichesParent';

    /**
     * Sous-tabs enfants : classname → libellé (FR).
     * Ajoutés au fur et à mesure des PRs. installTabs() est idempotent
     * (skip les Tabs déjà installés), donc un nouveau classname dans cette
     * liste est créé automatiquement au prochain appel de getContent().
     */
    private const CHILD_TABS = [
        'AdminMsMotos'       => 'Motos',
        'AdminMsMicrofiches' => 'Microfiches',
        'AdminMsCategories'  => 'Catégories',
        'AdminMsHotspots'    => 'Hotspots',
    ];

    private function installSql(): bool
    {
        return $this->runSqlFile(__DIR__ . '/sql/install.sql');
    }

    /**
     * Drop manuel des 4 tables — à appeler explicitement (non câblé à uninstall).
     */
    public function dropTables(): bool
    {
        return $this->runSqlFile(__DIR__ . '/sql/uninstall.sql');
    }

    private function runSqlFile(string $path): bool
    {
        if (!file_exists($path)) {
            return false;
        }

        $sql = (string) file_get_contents($path);
        $sql = str_replace('PREFIX_', _DB_PREFIX_, $sql);

        // Strip les commentaires '--' AVANT de splitter sur ';' : sinon un
        // commentaire qui contient ';' (ex. "spec ; on a vu...") casse le
        // parser naïf et MariaDB voit la 2e moitié comme du SQL invalide.
        $lines = preg_split('/\R/', $sql) ?: [];
        $clean = [];
        foreach ($lines as $line) {
            $trimmed = ltrim($line);
            if ($trimmed === '' || strncmp($trimmed, '--', 2) === 0) {
                continue;
            }
            $clean[] = $line;
        }
        $sql = implode("\n", $clean);

        foreach (array_filter(array_map('trim', explode(';', $sql))) as $query) {
            if (!Db::getInstance()->execute($query)) {
                return false;
            }
        }

        return true;
    }

    // =====================================================================
    // Page de configuration BO (PrestaShop appelle getContent() sur "Configurer").
    // 2 modes :
    //   - upload direct d'un CSV depuis le navigateur → déposé dans
    //     data/imports/<MARQUE>_MOTORCYCLES.csv puis import immédiat
    //   - import des CSV déjà présents dans data/imports/ (SCP/SSH)
    // =====================================================================

    /**
     * Budget de temps par lot AJAX (secondes). Volontairement loin en-deçà des
     * limites web les plus courantes (30s), pour qu'un lot termine toujours
     * largement avant une coupure serveur.
     */
    const MICROFICHES_BATCH_TIME_BUDGET = 15;

    /** Garde-fou dur, au cas où des fichiers minuscules rendraient le budget de temps inopérant. */
    const MICROFICHES_BATCH_MAX_FILES = 200;

    public function getContent(): string
    {
        $importsDir = _PS_ROOT_DIR_ . '/data/imports';

        // ── AJAX : un lot de l'import "Tout importer ce qui est nouveau" ──
        //
        // Un clic unique traitait TOUT le backlog dans une seule requête HTTP,
        // sans limite de temps gérée : au-delà de quelques dizaines de fichiers,
        // le serveur coupe la requête en plein milieu de la liste (triée par
        // ordre alphabétique de serial), sans erreur ni trace. Tout ce qui suit
        // alphabétiquement le point de coupure reste indéfiniment "à importer".
        //
        // La coupure ne se fait JAMAIS en plein milieu d'un fichier : un fichier
        // est entièrement traité ou pas du tout, jamais partiellement (sans quoi
        // il ne serait plus "nouveau" au prochain lot — nb_microfiches=0 est le
        // seul critère — alors que son import serait resté incomplet).
        if (Tools::isSubmit('ajaxImportNewMicrofichesBatch')) {
            $this->ajaxImportNewMicrofichesBatch($importsDir);
            // ajaxImportNewMicrofichesBatch() se termine toujours par exit().
        }

        // ── AJAX : bouton « Importer » / « Réimporter » d'une ligne ──
        // Le formulaire rechargeait la page, qui revenait sur le premier onglet
        // (« Motos ») : il fallait recliquer sur Microfiches puis sur « CSV
        // microfiches présents » après chaque moto importée.
        if (Tools::isSubmit('ajaxImportOneMicrofiche')) {
            $this->ajaxImportOneMicrofiche($importsDir);
            // ajaxImportOneMicrofiche() se termine toujours par exit().
        }

        $output = '';

        // Idempotent : crée les Tabs ajoutés via mise à jour du module sans
        // exiger un désinstall/réinstall manuel (utile quand on ajoute un
        // nouveau controller admin entre deux versions).
        $this->installTabs();

        // Crée le dossier s'il n'existe pas (cas d'un premier déploiement).
        if (!is_dir($importsDir) && !@mkdir($importsDir, 0755, true)) {
            return $this->renderAlert('danger', sprintf(
                'Impossible de créer le dossier %s — vérifier les droits.',
                $importsDir
            ));
        }

        // -- Motos --------------------------------------------------------
        if (Tools::isSubmit('submitUploadMotosCsv')) {
            $output .= $this->handleUploadAndImport($importsDir);
        }
        $csvs = $this->scanMotosCsvs($importsDir);
        if (Tools::isSubmit('submitImportAllMotos') && $csvs !== []) {
            $output .= $this->runMotosImports($csvs);
        } else {
            foreach (MsMoto::MARQUES as $marque) {
                if (Tools::isSubmit('submitImportMotos_' . $marque) && isset($csvs[$marque])) {
                    $output .= $this->runMotosImports([$marque => $csvs[$marque]]);
                    break;
                }
            }
        }
        $output .= $this->renderImportPage($importsDir, $csvs);

        // -- Microfiches --------------------------------------------------
        if (Tools::isSubmit('submitUploadMicrofichesCsv')) {
            $output .= $this->handleUploadAndImportMicrofiches($importsDir);
        }
        if (Tools::isSubmit('submitUploadMicrofichesZip')) {
            $output .= $this->handleUploadZipMicrofiches($importsDir);
        }
        $microficheCsvs = $this->scanMicrofichesCsvs($importsDir);
        if (Tools::isSubmit('submitImportNewMicrofiches')) {
            // Filtre les CSV jamais importés (nb_microfiches = 0)
            $newCsvs = array_filter($microficheCsvs, static fn($info) => ($info['nb_microfiches'] ?? 0) === 0);
            if ($newCsvs !== []) {
                $output .= $this->runMicrofichesImports($newCsvs);
                // Rafraîchir les stats après import
                $microficheCsvs = $this->scanMicrofichesCsvs($importsDir);
            } else {
                $output .= $this->renderAlert('info', 'Aucun CSV à importer : tous ont déjà été traités au moins une fois.');
            }
        } else {
            foreach ($microficheCsvs as $serial => $info) {
                if (Tools::isSubmit('submitImportMicrofiches_' . $serial)) {
                    $output .= $this->runMicrofichesImports([$serial => $info]);
                    $microficheCsvs = $this->scanMicrofichesCsvs($importsDir);
                    break;
                }
            }
        }
        $output .= $this->renderMicrofichesPage($importsDir, $microficheCsvs);

        // -- Rattachement produits ↔ hotspots (PR8) -----------------------
        if (Tools::isSubmit('submitRematchAll')) {
            $res = HotspotProductMatcher::matchAll();
            $output .= $this->renderAlert('success', sprintf(
                'Rematch terminé : %d hotspot(s) lié(s), %d délié(s).',
                $res['linked'],
                $res['unlinked']
            ));
        }
        $output .= $this->renderRematchPage();

        return $output;
    }

    /**
     * Panel BO « Rattachement produits » : stats de liaison + bouton autoritatif
     * « Rematcher tout » (réaligne hotspot.id_product sur ps_product.reference).
     *
     * À utiliser après avoir créé/importé des produits OEM dont la `reference`
     * correspond aux `article_ref` des hotspots. Les nouveaux produits se lient
     * ensuite automatiquement (hooks actionProductAdd/Update), ce bouton sert
     * au backfill des produits déjà présents + au nettoyage des liens obsolètes.
     */
    private function renderRematchPage(): string
    {
        $s   = HotspotProductMatcher::stats();
        $pct = $s['total'] > 0 ? round($s['linked'] / $s['total'] * 100, 1) : 0;

        return '<div class="panel">'
            . '<h3>Rattachement produits ↔ hotspots</h3>'
            . '<p>État courant : <strong>' . (int) $s['linked'] . '</strong> hotspot(s) lié(s) à un produit '
            . 'sur <strong>' . (int) $s['total'] . '</strong> au total '
            . '(<strong>' . $pct . '%</strong>) — '
            . '<strong>' . (int) $s['orphans'] . '</strong> orphelin(s).</p>'
            . '<form method="post" action="">'
            . '<p><button type="submit" name="submitRematchAll" value="1" class="btn btn-primary">'
            . 'Rematcher tout</button></p>'
            . '<p class="help-block"><em>Autoritatif : lie chaque hotspot au produit actif dont '
            . '<code>reference = article_ref</code>, et délie les hotspots dont la référence n\'a plus '
            . 'aucun produit correspondant. Les produits créés/modifiés après le déploiement de PR8 '
            . 'se lient automatiquement (hooks) — ce bouton sert au backfill des produits déjà présents.</em></p>'
            . '</form>'
            . '</div>';
    }

    /**
     * Gère l'upload d'un CSV motos depuis le BO, le déplace dans data/imports/
     * sous le nom canonique <MARQUE>_MOTORCYCLES.csv puis lance l'import.
     */
    private function handleUploadAndImport(string $importsDir): string
    {
        $upload = $_FILES['csv_file'] ?? null;
        if ($upload === null || ($upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            return $this->renderAlert('danger', $this->describeUploadError($upload['error'] ?? UPLOAD_ERR_NO_FILE));
        }

        $originalName = (string) ($upload['name'] ?? '');
        if (strtolower((string) pathinfo($originalName, PATHINFO_EXTENSION)) !== 'csv') {
            return $this->renderAlert('danger', 'Le fichier doit avoir l\'extension .csv (reçu : '
                . htmlspecialchars($originalName) . ')');
        }

        try {
            $marque = MotosImporter::deduceMarque($originalName);
        } catch (Throwable $e) {
            return $this->renderAlert('danger',
                'Marque indéterminable depuis le nom du fichier : doit contenir KTM, HQV ou GASGAS (reçu : '
                . htmlspecialchars($originalName) . ')');
        }

        $destPath = $importsDir . '/' . $marque . '_MOTORCYCLES.csv';
        $writeError = self::placeFile($destPath, (string) $upload['tmp_name'], null);
        if ($writeError !== null) {
            return $this->renderAlert('danger', sprintf(
                'Impossible d’enregistrer le fichier vers %s : %s',
                htmlspecialchars($destPath),
                htmlspecialchars($writeError)
            ));
        }

        $sizeMb = round(filesize($destPath) / 1024 / 1024, 2);
        $out    = $this->renderAlert('success', sprintf(
            'Upload réussi : %s (%s Mo). Import en cours…',
            $marque, $sizeMb
        ));

        $out .= $this->runMotosImports([
            $marque => [
                'path'     => $destPath,
                'size_mb'  => $sizeMb,
                'modified' => date('Y-m-d H:i:s'),
            ],
        ]);

        return $out;
    }

    private function describeUploadError(int $code): string
    {
        $umax = ini_get('upload_max_filesize');
        $pmax = ini_get('post_max_size');
        switch ($code) {
            case UPLOAD_ERR_INI_SIZE:
                return "Fichier trop volumineux pour PHP (upload_max_filesize=$umax). "
                    . "Augmenter cette valeur dans le php.ini ou via .htaccess.";
            case UPLOAD_ERR_FORM_SIZE:
                return 'Fichier trop volumineux (limite côté formulaire dépassée).';
            case UPLOAD_ERR_PARTIAL:
                return "Upload interrompu (post_max_size=$pmax peut être trop bas).";
            case UPLOAD_ERR_NO_FILE:
                return 'Aucun fichier sélectionné.';
            case UPLOAD_ERR_NO_TMP_DIR:
                return 'Dossier temporaire PHP introuvable côté serveur.';
            case UPLOAD_ERR_CANT_WRITE:
                return 'Impossible d\'écrire le fichier uploadé sur le disque côté serveur.';
            case UPLOAD_ERR_EXTENSION:
                return 'Upload bloqué par une extension PHP.';
            default:
                return "Erreur d'upload inconnue (code $code).";
        }
    }

    /**
     * Scanne <PS root>/data/imports/ pour les CSV motos attendus.
     * @return array<string, array{path: string, size_mb: float, modified: string}>
     */
    private function scanMotosCsvs(string $importsDir): array
    {
        $found = [];
        foreach (MsMoto::MARQUES as $marque) {
            $path = $importsDir . '/' . $marque . '_MOTORCYCLES.csv';
            if (is_file($path) && is_readable($path)) {
                $found[$marque] = [
                    'path'     => $path,
                    'size_mb'  => round(filesize($path) / 1024 / 1024, 2),
                    'modified' => date('Y-m-d H:i:s', filemtime($path)),
                ];
            }
        }
        return $found;
    }

    /**
     * @param array<string, array{path: string, size_mb: float, modified: string}> $csvs
     */
    private function runMotosImports(array $csvs): string
    {
        $importer = new MotosImporter();
        $reports  = [];
        foreach ($csvs as $marque => $csv) {
            try {
                $reports[$marque] = $importer->importFile($csv['path'], $marque);
            } catch (Throwable $e) {
                return $this->renderAlert('danger', sprintf(
                    'Erreur fatale sur %s : %s',
                    $marque,
                    $e->getMessage()
                ));
            }
        }
        return $this->renderReports($reports);
    }

    /**
     * Rend UN panneau à onglets (vanilla JS, indépendant de la version de
     * Bootstrap JS du BO). $tabs : liste de ['label' => string, 'html' => string] ;
     * le premier onglet est actif par défaut.
     */
    private function renderTabbedPanel(string $title, array $tabs): string
    {
        static $jsPrinted = false;
        $uid = 'mstab' . substr(md5($title . count($tabs) . microtime(true)), 0, 8);

        $nav = $content = '';
        $i = 0;
        foreach ($tabs as $tab) {
            $active = ($i === 0);
            $tid = $uid . '_' . $i;
            $nav .= '<li role="presentation" class="' . ($active ? 'active' : '') . '">'
                . '<a href="#' . $tid . '" class="js-ms-tab" data-ms-tab="' . $tid . '">'
                . htmlspecialchars($tab['label']) . '</a></li>';
            $content .= '<div class="tab-pane' . ($active ? ' active' : '') . '" id="' . $tid . '"'
                . ' style="padding-top:15px;' . ($active ? '' : 'display:none;') . '">'
                . $tab['html'] . '</div>';
            $i++;
        }

        // Bascule d'onglet en vanilla JS : ne dépend pas de data-toggle="tab"
        // (donc pas du plugin Bootstrap JS, dont la version varie selon le BO).
        // Imprimé une seule fois par rendu de page (plusieurs sections = 1 handler).
        $js = '';
        if (!$jsPrinted) {
            $jsPrinted = true;
            $js = '<script>document.addEventListener("click",function(e){'
                . 'var a=e.target.closest&&e.target.closest(".js-ms-tab");if(!a)return;e.preventDefault();'
                . 'var panel=a.closest(".panel");if(!panel)return;'
                . 'panel.querySelectorAll(".nav-tabs > li").forEach(function(li){li.classList.remove("active");});'
                . 'a.parentNode.classList.add("active");'
                . 'panel.querySelectorAll(".tab-content > .tab-pane").forEach(function(p){p.style.display="none";p.classList.remove("active");});'
                . 'var t=document.getElementById(a.getAttribute("data-ms-tab"));'
                . 'if(t){t.style.display="";t.classList.add("active");}'
                . '});</script>';
        }

        return '<div class="panel">'
            . ($title !== '' ? '<h3>' . htmlspecialchars($title) . '</h3>' : '')
            . '<ul class="nav nav-tabs" role="tablist">' . $nav . '</ul>'
            . '<div class="tab-content">' . $content . '</div>'
            . '</div>' . $js;
    }

    /**
     * @param array<string, array{path: string, size_mb: float, modified: string}> $csvs
     */
    private function renderImportPage(string $importsDir, array $csvs): string
    {
        $dir   = htmlspecialchars($importsDir);
        $umax  = htmlspecialchars((string) ini_get('upload_max_filesize'));
        $pmax  = htmlspecialchars((string) ini_get('post_max_size'));

        // -- Onglet 1 : téléverser un nouveau CSV -----------------------------
        $tabUpload = '<h4 style="margin-top:0">Téléverser un CSV motos</h4>'
            . '<form method="post" action="" enctype="multipart/form-data">'
            . '<p>Sélectionner un fichier <code>.csv</code> dont le nom contient '
            . '<strong>KTM</strong>, <strong>HQV</strong> ou <strong>GASGAS</strong> '
            . '(ex. <code>KTM_MOTORCYCLES.csv</code>). Le fichier est déposé dans '
            . '<code>' . $dir . '</code> sous le nom canonique '
            . '<code>&lt;MARQUE&gt;_MOTORCYCLES.csv</code> puis importé immédiatement.</p>'
            . '<p><input type="file" name="csv_file" accept=".csv" required /> '
            . '<button type="submit" name="submitUploadMotosCsv" value="1" class="btn btn-primary">'
            . 'Téléverser et importer</button></p>'
            . '<p class="help-block"><em>Limites PHP serveur : upload_max_filesize=' . $umax
            . ', post_max_size=' . $pmax . '. KTM_MOTORCYCLES.csv fait ~32 Mo — '
            . 'si l\'upload échoue, augmenter ces valeurs dans php.ini ou .htaccess.</em></p>'
            . '</form>';

        // -- Onglet 2 : réimporter un CSV déjà présent ------------------------
        $desc = '<p class="alert alert-info" style="margin-top:0">'
            . '<strong>À quoi sert cet onglet ?</strong> Il liste les CSV motos <strong>déjà présents '
            . 'sur le serveur</strong> (dossier <code>' . $dir . '</code>) et permet de <strong>relancer '
            . 'leur import sans les re-téléverser</strong> — utile après une mise à jour du code d\'import '
            . 'ou pour réappliquer un fichier déjà déposé. Pour ajouter un nouveau fichier, utilisez '
            . 'l\'onglet « Téléverser un nouveau CSV ».</p>';

        if ($csvs === []) {
            $tabReimport = $desc
                . '<p><em>Aucun CSV motos présent dans <code>' . $dir . '</code> pour l\'instant.</em></p>';
        } else {
            $rows = '';
            foreach (MsMoto::MARQUES as $marque) {
                if (!isset($csvs[$marque])) {
                    $rows .= sprintf(
                        '<tr><td><strong>%s</strong></td><td colspan="2"><em>fichier absent</em></td><td>&mdash;</td></tr>',
                        $marque
                    );
                    continue;
                }
                $c = $csvs[$marque];
                $rows .= sprintf(
                    '<tr><td><strong>%s</strong></td><td>%s Mo</td><td>%s</td>'
                    . '<td><button type="submit" name="submitImportMotos_%s" value="1" class="btn btn-default">Importer %s</button></td></tr>',
                    $marque,
                    $c['size_mb'],
                    $c['modified'],
                    $marque,
                    $marque
                );
            }

            $tabReimport = $desc
                . '<form method="post" action="">'
                . '<table class="table">'
                . '<thead><tr><th>Marque</th><th>Taille</th><th>Modifié</th><th>Action</th></tr></thead>'
                . '<tbody>' . $rows . '</tbody>'
                . '</table>'
                . '<p><button type="submit" name="submitImportAllMotos" value="1" class="btn btn-primary">'
                . 'Importer les ' . count($csvs) . ' CSV disponibles'
                . '</button></p>'
                . '<p class="help-block"><em>Idempotent : un réimport met à jour les motos existantes (clé : MODELNUMBER), ne réactive pas une moto désactivée manuellement.</em></p>'
                . '</form>';
        }

        return $this->renderTabbedPanel('Import motos', [
            ['label' => 'Téléverser un nouveau CSV', 'html' => $tabUpload],
            ['label' => 'Réimporter un CSV déjà présent', 'html' => $tabReimport],
        ]);
    }

    /**
     * @param array<string, MotosImportReport> $reports
     */
    private function renderReports(array $reports): string
    {
        $out = '<div class="panel"><h3>Rapport d\'import</h3>';
        foreach ($reports as $marque => $r) {
            $a          = $r->toArray();
            $alertClass = (count($r->errors) > 0 || count($r->yearMismatches) > 0)
                ? 'alert-warning'
                : 'alert-success';
            $out .= sprintf(
                '<div class="alert %s">'
                . '<h4>%s &mdash; %s</h4>'
                . '<ul>'
                . '<li>Lues : <strong>%d</strong></li>'
                . '<li>Insérées : <strong>%d</strong></li>'
                . '<li>Mises à jour : <strong>%d</strong></li>'
                . '<li>Dédupliquées (MODELNUMBER doublon) : <strong>%d</strong></li>'
                . '<li>Skippées (bruit / invalides) : <strong>%d</strong></li>'
                . '<li>Tombées en <code>Autres</code> (à corriger en BO) : <strong>%d</strong></li>'
                . '<li>Année contredite par le nom du modèle : <strong>%d</strong></li>'
                . '<li>Durée : <strong>%d ms</strong></li>'
                . '<li>Erreurs SQL : <strong>%d</strong></li>'
                . '</ul>'
                . '</div>',
                $alertClass,
                htmlspecialchars($marque),
                htmlspecialchars($a['csv']),
                $a['read'], $a['inserted'], $a['updated'], $a['deduped'],
                $a['skipped'], $a['autres'], $a['year_mismatches'],
                $a['duration_ms'], count($r->errors)
            );

            if (count($r->errors) > 0) {
                $out .= '<h5>Erreurs SQL (10 premières) :</h5><ul>';
                foreach (array_slice($r->errors, 0, 10) as $err) {
                    $out .= sprintf(
                        '<li><code>%s</code> &mdash; %s</li>',
                        htmlspecialchars($err['modelnumber']),
                        htmlspecialchars($err['error'])
                    );
                }
                if (count($r->errors) > 10) {
                    $out .= sprintf('<li><em>&hellip; et %d autres</em></li>', count($r->errors) - 10);
                }
                $out .= '</ul>';
            }

            if (count($r->yearMismatches) > 0) {
                $out .= '<h5>Année du CSV contredite par le nom du modèle '
                      . '(10 premières) &mdash; <em>importées telles quelles, '
                      . 'à corriger à la source</em> :</h5><ul>';
                foreach (array_slice($r->yearMismatches, 0, 10) as $ym) {
                    $out .= sprintf(
                        '<li><code>%s</code> &mdash; colonne année : <strong>%d</strong>, '
                        . 'nom du modèle : <strong>%d</strong></li>',
                        htmlspecialchars($ym['modelnumber']),
                        (int) $ym['annee'],
                        (int) $ym['declared']
                    );
                }
                if (count($r->yearMismatches) > 10) {
                    $out .= sprintf(
                        '<li><em>&hellip; et %d autres</em></li>',
                        count($r->yearMismatches) - 10
                    );
                }
                $out .= '</ul>';
            }

            if (count($r->autresFound) > 0) {
                $out .= '<h5>Motos classées <code>Autres</code> (10 premières) :</h5><ul>';
                foreach (array_slice($r->autresFound, 0, 10) as $au) {
                    $out .= sprintf(
                        '<li><code>%s</code> &rarr; %s</li>',
                        htmlspecialchars($au['modelnumber']),
                        htmlspecialchars($au['core_name'])
                    );
                }
                if (count($r->autresFound) > 10) {
                    $out .= sprintf('<li><em>&hellip; et %d autres</em></li>', count($r->autresFound) - 10);
                }
                $out .= '</ul>';
            }
        }
        $out .= '</div>';
        return $out;
    }

    // =====================================================================
    // Microfiches : upload + import + listing
    // =====================================================================

    /**
     * Gère l'upload d'UN OU PLUSIEURS CSV microfiches depuis le BO.
     * Le nom de chaque fichier (sans .csv) sert de pivot moto via
     * ms_moto.serial_constructeur. Validation + déplacement + import sont
     * appliqués indépendamment fichier par fichier — un échec sur un fichier
     * n'arrête pas le traitement des autres.
     *
     * Le champ form `microfiches_csv_files[]` est un input type=file multiple.
     * $_FILES['microfiches_csv_files'] a alors une structure transposée
     * (clés name/tmp_name/error/size deviennent des arrays).
     */
    private function handleUploadAndImportMicrofiches(string $importsDir): string
    {
        $uploads = $_FILES['microfiches_csv_files'] ?? null;
        if ($uploads === null || empty($uploads['name'])) {
            return $this->renderAlert('danger', 'Aucun fichier sélectionné.');
        }

        $files         = self::transposeMultipleUpload($uploads);
        $perFileReport = [];
        $csvsToImport  = [];

        foreach ($files as $file) {
            $name = (string) ($file['name'] ?? '');
            if ($name === '') {
                continue; // slot vide (rare en multiple, mais safe)
            }

            $err = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
            if ($err !== UPLOAD_ERR_OK) {
                $perFileReport[] = ['file' => $name, 'ok' => false, 'msg' => $this->describeUploadError($err)];
                continue;
            }

            if (strtolower((string) pathinfo($name, PATHINFO_EXTENSION)) !== 'csv') {
                $perFileReport[] = ['file' => $name, 'ok' => false, 'msg' => 'Extension .csv requise.'];
                continue;
            }

            $serial = pathinfo($name, PATHINFO_FILENAME);
            if ($serial === '' || preg_match('/^[A-Za-z0-9_-]+$/', $serial) !== 1) {
                $perFileReport[] = ['file' => $name, 'ok' => false, 'msg' => 'Nom invalide (attendu : alphanumérique + "_" + "-" uniquement).'];
                continue;
            }

            $destPath = $importsDir . '/' . $serial . '.csv';
            $writeError = self::placeFile($destPath, (string) ($file['tmp_name'] ?? ''), null);
            if ($writeError !== null) {
                $perFileReport[] = ['file' => $name, 'ok' => false, 'msg' => 'Échec de l’enregistrement vers ' . htmlspecialchars($destPath) . ' : ' . htmlspecialchars($writeError)];
                continue;
            }

            $csvsToImport[$serial] = [
                'path'     => $destPath,
                'size_ko'  => round(filesize($destPath) / 1024, 1),
                'modified' => date('Y-m-d H:i:s'),
            ];
            $perFileReport[] = ['file' => $name, 'ok' => true, 'msg' => 'Déposé : ' . basename($destPath)];
        }

        $out = $this->renderUploadBatchSummary($perFileReport);
        if ($csvsToImport !== []) {
            // Découplage upload / import (tickets #91, #87) : on NE lance PLUS
            // l'import en ligne ici. Un import synchrone de tous les fichiers dans
            // la requête d'upload dépassait le time-out serveur (504 sur gros ZIP).
            // Les fichiers sont déposés dans data/imports/ ; l'import réel se fait
            // ensuite via le bouton « Importer les nouveaux », qui tourne PAR LOTS
            // et reprend jusqu'à épuisement sans jamais time-outer
            // (cf. ajaxImportNewMicrofichesBatch).
            $out .= $this->renderAlert('success', sprintf(
                '%d fichier(s) CSV déposé(s) et prêt(s). Cliquez sur « Importer les nouveaux » '
                . 'ci-dessous pour lancer l\'import par lots (sans risque de time-out).',
                count($csvsToImport)
            ));
        }
        return $out;
    }

    /**
     * Place un fichier (upload ou contenu en mémoire) à $destPath en remplaçant
     * l'éventuel fichier existant.
     *
     * On écrit d'abord dans un fichier temporaire du même dossier, puis on le
     * renomme sur la destination : un rename() remplace le fichier existant même
     * s'il appartient à un autre utilisateur (ex. root après un import en CLI),
     * là où une écriture directe échoue en « permission denied ».
     *
     * @return string|null null si OK, sinon la cause de l'échec
     */
    private static function placeFile(string $destPath, ?string $uploadTmp, ?string $content): ?string
    {
        $dir = dirname($destPath);
        if (!is_dir($dir) || !is_writable($dir)) {
            return 'dossier ' . $dir . ' absent ou non accessible en écriture';
        }

        $tmp = $dir . '/.' . basename($destPath) . '.' . bin2hex(random_bytes(4)) . '.tmp';
        $ok  = $uploadTmp !== null
            ? @move_uploaded_file($uploadTmp, $tmp)
            : @file_put_contents($tmp, (string) $content) !== false;
        if (!$ok) {
            $last = error_get_last();
            @unlink($tmp);
            return 'écriture du fichier temporaire impossible' . ($last ? ' (' . $last['message'] . ')' : '');
        }

        @chmod($tmp, 0644);
        if (!@rename($tmp, $destPath)) {
            $last = error_get_last();
            @unlink($tmp);
            return 'remplacement du fichier existant impossible' . ($last ? ' (' . $last['message'] . ')' : '');
        }
        return null;
    }

    /**
     * Transforme $_FILES['xxx'] tel que reçu pour un input multiple
     * (arrays parallèles) en liste d'uploads individuels indexés.
     *
     * @return array<int, array{name: string, tmp_name: string, error: int, size: int}>
     */
    private static function transposeMultipleUpload(array $uploads): array
    {
        $files = [];
        $names = (array) ($uploads['name'] ?? []);
        foreach (array_keys($names) as $i) {
            $files[] = [
                'name'     => (string) ($uploads['name'][$i]     ?? ''),
                'tmp_name' => (string) ($uploads['tmp_name'][$i] ?? ''),
                'error'    => (int)    ($uploads['error'][$i]    ?? UPLOAD_ERR_NO_FILE),
                'size'     => (int)    ($uploads['size'][$i]     ?? 0),
            ];
        }
        return $files;
    }

    /**
     * Récap visuel du batch d'upload : 1 alerte agrégée + liste détaillée
     * des fichiers en erreur. Les fichiers OK ne sont pas listés individuellement
     * pour ne pas noyer l'affichage en cas de batch volumineux.
     *
     * @param array<int, array{file: string, ok: bool, msg: string}> $reports
     */
    private function renderUploadBatchSummary(array $reports): string
    {
        if ($reports === []) {
            return '';
        }
        $okCount = 0;
        $koReports = [];
        foreach ($reports as $r) {
            if ($r['ok']) {
                $okCount++;
            } else {
                $koReports[] = $r;
            }
        }
        $alertType = $koReports !== [] ? ($okCount > 0 ? 'warning' : 'danger') : 'success';
        $out = sprintf(
            '<div class="alert alert-%s"><p><strong>Upload :</strong> %d réussi(s), %d erreur(s).</p>',
            $alertType, $okCount, count($koReports)
        );
        if ($koReports !== []) {
            $out .= '<ul>';
            foreach ($koReports as $r) {
                $out .= sprintf(
                    '<li><code>%s</code> &mdash; %s</li>',
                    htmlspecialchars($r['file']),
                    $r['msg'] // msg contient déjà du HTML safe (htmlspecialchars sur destPath)
                );
            }
            $out .= '</ul>';
        }
        $out .= '</div>';
        return $out;
    }

    /**
     * Gère l'upload d'un ZIP contenant N CSV microfiches.
     * Bypass la limite post_max_size + upload_max_filesize en ne payant
     * qu'un seul transfert HTTP au lieu de N.
     *
     * Sécurité :
     *   - Chaque entrée du ZIP est aplatie via basename() pour éviter le
     *     path traversal (entrée "../etc/passwd" → ignorée car basename = "passwd"
     *     sans extension .csv reconnue).
     *   - Seuls les .csv avec nom serial valide (alphanum + _ + -) sont extraits.
     *   - Garde-fou anti zip-bomb : maxFiles=5000.
     *   - ZIP temporaire supprimé après extraction.
     */
    private function handleUploadZipMicrofiches(string $importsDir): string
    {
        if (!class_exists('ZipArchive')) {
            return $this->renderAlert('danger', 'L\'extension PHP ZipArchive n\'est pas disponible sur ce serveur.');
        }

        $upload = $_FILES['microfiches_zip_file'] ?? null;
        if ($upload === null || ($upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            return $this->renderAlert('danger', $this->describeUploadError($upload['error'] ?? UPLOAD_ERR_NO_FILE));
        }

        $originalName = (string) ($upload['name'] ?? '');
        if (strtolower((string) pathinfo($originalName, PATHINFO_EXTENSION)) !== 'zip') {
            return $this->renderAlert('danger', 'Le fichier doit avoir l\'extension .zip (reçu : '
                . htmlspecialchars($originalName) . ')');
        }

        $zipTmp = $importsDir . '/.upload_' . uniqid('', true) . '.zip';
        if (!move_uploaded_file((string) $upload['tmp_name'], $zipTmp)) {
            return $this->renderAlert('danger', 'Impossible de déplacer le ZIP uploadé.');
        }

        $zip = new ZipArchive();
        if ($zip->open($zipTmp) !== true) {
            @unlink($zipTmp);
            return $this->renderAlert('danger', 'Impossible d\'ouvrir le ZIP (corrompu ou format invalide).');
        }

        $perFileReport = [];
        $csvsToImport  = [];
        $maxFiles      = 5000; // garde-fou anti zip-bomb

        for ($i = 0; $i < $zip->numFiles && $i < $maxFiles; $i++) {
            $entryName = (string) $zip->getNameIndex($i);
            $baseName  = basename($entryName);

            // Skip silencieux : dossiers + métadonnées macOS (__MACOSX/, ._*)
            // + autres fichiers cachés type .DS_Store. Ce sont des artefacts
            // de l'archiveur (Finder Apple par défaut), pas des fichiers
            // utilisateur — pas la peine de les reporter comme erreurs.
            if ($baseName === '' || substr($entryName, -1) === '/') {
                continue;
            }
            if (strpos($entryName, '__MACOSX/') === 0
                || strpos($baseName, '._') === 0
                || $baseName === '.DS_Store') {
                continue;
            }
            // Ignore tout ce qui n'est pas .csv
            if (strtolower((string) pathinfo($baseName, PATHINFO_EXTENSION)) !== 'csv') {
                $perFileReport[] = ['file' => $entryName, 'ok' => false, 'msg' => 'Ignoré (pas un .csv).'];
                continue;
            }
            // Valide le serial
            $serial = pathinfo($baseName, PATHINFO_FILENAME);
            if (preg_match('/^[A-Za-z0-9_-]+$/', $serial) !== 1) {
                $perFileReport[] = ['file' => $entryName, 'ok' => false, 'msg' => 'Nom invalide (attendu : alphanumérique + "_" + "-").'];
                continue;
            }

            $destPath = $importsDir . '/' . $serial . '.csv';
            $content  = $zip->getFromIndex($i);
            $writeError = $content === false ? 'lecture impossible dans le ZIP' : self::placeFile($destPath, null, $content);
            if ($writeError !== null) {
                $perFileReport[] = ['file' => $entryName, 'ok' => false, 'msg' => 'Échec extraction : ' . htmlspecialchars($writeError)];
                continue;
            }

            $csvsToImport[$serial] = [
                'path'     => $destPath,
                'size_ko'  => round(filesize($destPath) / 1024, 1),
                'modified' => date('Y-m-d H:i:s'),
            ];
            $perFileReport[] = ['file' => $entryName, 'ok' => true, 'msg' => 'Extrait : ' . basename($destPath)];
        }

        $zip->close();
        @unlink($zipTmp);

        $out = $this->renderUploadBatchSummary($perFileReport);
        if ($csvsToImport !== []) {
            // Découplage upload / import (tickets #91, #87) : on NE lance PLUS
            // l'import en ligne ici. Un import synchrone de tous les fichiers dans
            // la requête d'upload dépassait le time-out serveur (504 sur gros ZIP).
            // Les fichiers sont déposés dans data/imports/ ; l'import réel se fait
            // ensuite via le bouton « Importer les nouveaux », qui tourne PAR LOTS
            // et reprend jusqu'à épuisement sans jamais time-outer
            // (cf. ajaxImportNewMicrofichesBatch).
            $out .= $this->renderAlert('success', sprintf(
                '%d fichier(s) CSV déposé(s) et prêt(s). Cliquez sur « Importer les nouveaux » '
                . 'ci-dessous pour lancer l\'import par lots (sans risque de time-out).',
                count($csvsToImport)
            ));
        }
        return $out;
    }

    /**
     * Scanne data/imports/ pour tout .csv qui n'est PAS un CSV motos, et
     * enrichit chaque entrée avec les statistiques BDD (statut import,
     * nb microfiches, nb hotspots, date du dernier import).
     *
     * @return array<string, array{
     *   path: string, size_ko: float, modified: string,
     *   id_moto: ?int, nb_microfiches: int, nb_hotspots: int, last_import: ?string,
     * }>
     */
    private function scanMicrofichesCsvs(string $importsDir): array
    {
        $excluded = [];
        foreach (MsMoto::MARQUES as $marque) {
            $excluded[$marque . '_MOTORCYCLES.csv'] = true;
        }
        $found = [];
        $files = @scandir($importsDir);
        if ($files === false) {
            return $found;
        }
        foreach ($files as $f) {
            if (substr($f, -4) !== '.csv' || isset($excluded[$f])) {
                continue;
            }
            $path = $importsDir . '/' . $f;
            if (!is_file($path) || !is_readable($path)) {
                continue;
            }
            $serial = pathinfo($f, PATHINFO_FILENAME);
            $found[$serial] = [
                'path'           => $path,
                'size_ko'        => round(filesize($path) / 1024, 1),
                'modified'       => date('Y-m-d H:i:s', filemtime($path)),
                'id_moto'        => null,
                'nb_microfiches' => 0,
                'nb_hotspots'    => 0,
                'last_import'    => null,
            ];
        }
        ksort($found);

        // Enrichissement BDD : 1 SELECT pour les stats microfiches, 1 pour
        // les hotspots (ces 2 jointures cumulées en une seule génèreraient
        // un produit cartésien lourd).
        //
        // Le serial du fichier est résolu via ms_moto_serial, EXACTEMENT comme
        // le fait MicrofichesImporter::resolveMotoId(). L'ancienne jointure sur
        // ms_moto.serial_constructeur (un seul serial par moto) ne voyait ni
        // les serials « frères », ni la bonne ligne quand un serial reste porté
        // par une ancienne ligne désactivée (import motos du 04/12) : 1 032
        // fichiers déjà importés s'affichaient à 0 microfiche, étaient donc
        // « nouveaux » pour toujours, et le traitement global les réimportait à
        // chaque lot sans jamais atteindre les vrais nouveaux fichiers (REC-92).
        // ms_moto_serial.serial est la clé primaire : une ligne par fichier.
        foreach ($this->fetchMicroficheStats(array_keys($found)) as $s => $stats) {
            if (isset($found[$s])) {
                $found[$s] = array_merge($found[$s], $stats);
            }
        }

        return $found;
    }

    /**
     * Statistiques BDD (moto résolue, nb microfiches, nb hotspots, dernier
     * import) pour une liste de serials de fichiers. Partagé par le scan de la
     * liste et par l'import AJAX d'une ligne, pour que la ligne mise à jour
     * après import affiche exactement ce que donnerait un rechargement.
     *
     * Un serial absent de ms_moto_serial n'a pas d'entrée dans le résultat.
     *
     * @param array<int,string> $serials
     * @return array<string, array{id_moto:int, nb_microfiches:int, last_import:?string, nb_hotspots:int}>
     */
    private function fetchMicroficheStats(array $serials): array
    {
        $stats = [];
        if ($serials === []) {
            return $stats;
        }
        $serialList = "'" . implode("','", array_map('pSQL', $serials)) . "'";
        $db         = Db::getInstance();

        $statsRows = (array) $db->executeS(
            'SELECT s.`serial`, s.`id_moto`, '
            . 'COUNT(DISTINCT mf.`id_microfiche`) AS `nb_microfiches`, '
            . 'MAX(mf.`date_upd`) AS `last_import` '
            . 'FROM `' . _DB_PREFIX_ . 'ms_moto_serial` s '
            . 'LEFT JOIN `' . _DB_PREFIX_ . 'ms_microfiche` mf ON mf.`id_moto` = s.`id_moto` '
            . "WHERE s.`serial` IN ($serialList) "
            . 'GROUP BY s.`serial`, s.`id_moto`'
        );
        foreach ($statsRows as $r) {
            $s = (string) $r['serial'];
            $stats[$s] = [
                'id_moto'        => (int) $r['id_moto'],
                'nb_microfiches' => (int) $r['nb_microfiches'],
                'last_import'    => ($r['last_import'] && $r['last_import'] !== '0000-00-00 00:00:00')
                    ? (string) $r['last_import'] : null,
                'nb_hotspots'    => 0,
            ];
        }

        $hotspotsRows = (array) $db->executeS(
            'SELECT s.`serial`, COUNT(*) AS `nb_hotspots` '
            . 'FROM `' . _DB_PREFIX_ . 'ms_moto_serial` s '
            . 'JOIN `' . _DB_PREFIX_ . 'ms_microfiche` mf ON mf.`id_moto` = s.`id_moto` '
            . 'JOIN `' . _DB_PREFIX_ . 'ms_microfiche_hotspot` h ON h.`id_microfiche` = mf.`id_microfiche` '
            . "WHERE s.`serial` IN ($serialList) "
            . 'GROUP BY s.`serial`'
        );
        foreach ($hotspotsRows as $r) {
            $s = (string) $r['serial'];
            if (isset($stats[$s])) {
                $stats[$s]['nb_hotspots'] = (int) $r['nb_hotspots'];
            }
        }

        return $stats;
    }

    /**
     * @param array<string, array{path: string, size_ko: float, modified: string}> $csvs
     */
    /**
     * JS du bouton "Tout importer ce qui est nouveau" : appels AJAX répétés à
     * ajaxImportNewMicrofichesBatch() jusqu'à épuisement du backlog, avec
     * barre de progression. Remplace l'ancien clic bloquant qui traitait tout
     * en une seule requête HTTP sans limite de temps (REC — diagnostic KTM
     * motocross/enduro 2022 du 07/10 : le serveur coupait la requête en plein
     * milieu de la liste, sans erreur, laissant le reste indéfiniment "à
     * importer"). Inline, comme le reste de cet écran (pas de fichier JS
     * séparé pour cette page).
     */
    private function microfichesImportBatchScript(): string
    {
        return <<<'HTML'
<script>
(function () {
  var btn = document.getElementById('ms-mf-import-new-btn');
  if (!btn) { return; }

  var wrap   = document.getElementById('ms-mf-import-progress');
  var bar    = document.getElementById('ms-mf-import-bar');
  var status = document.getElementById('ms-mf-import-status');
  var total  = parseInt(btn.dataset.total, 10) || 0;

  function setProgress(doneCount, label) {
    // Plafonné à 100 : "total" vient du chargement de page, la BDD a pu
    // changer entre-temps (réimport manuel concurrent, etc.) — sans ce clamp,
    // un doneCount qui dépasse total affiche une largeur >100% et la barre
    // paraît déjà "pleine"/figée alors que des lots continuent d'arriver.
    var pct = total > 0 ? Math.min(100, Math.round((doneCount / total) * 100)) : 100;
    bar.style.width = pct + '%';
    bar.textContent = pct + '%';
    status.textContent = label;
  }

  function nextBatch(doneSoFar, errorsSoFar) {
    var url = new URL(window.location.href);
    url.searchParams.set('ajaxImportNewMicrofichesBatch', '1');

    fetch(url.toString(), {
      method: 'GET',
      headers: { 'X-Requested-With': 'XMLHttpRequest' },
      credentials: 'same-origin'
    })
      .then(function (r) { return r.json(); })
      .then(function (data) {
        var batchErrors = data.processed.filter(function (p) { return p.errors > 0 || p.fatal; }).length;
        var newDone = doneSoFar + data.processed.length;
        var newErrors = errorsSoFar + batchErrors;
        // Statique, jamais rebouclé : ce sont des fichiers que ce lot a
        // explicitement exclus du périmètre (moto absente de la base), pas
        // des fichiers en attente du prochain appel.
        var unresolvableNote = data.unresolvable_count > 0
          ? (' · ' + data.unresolvable_count + ' fichier(s) ignoré(s) sans moto correspondante')
          : '';

        setProgress(newDone, newDone + ' / ' + total + ' fichiers traités'
          + (newErrors > 0 ? ' — ' + newErrors + ' en erreur' : '')
          + unresolvableNote);

        if (!data.done && data.processed.length > 0) {
          // Un lot a progressé : on continue tant qu'il en reste.
          nextBatch(newDone, newErrors);
        } else {
          status.textContent = 'Terminé : ' + newDone + ' fichier(s) traité(s)'
            + (newErrors > 0 ? ', ' + newErrors + ' en erreur (voir la colonne Statut après rechargement)' : '')
            + unresolvableNote
            + '. Rechargement...';
          bar.style.width = '100%';
          bar.textContent = '100%';
          bar.classList.remove('active');
          setTimeout(function () { window.location.reload(); }, 1200);
        }
      })
      .catch(function () {
        status.textContent = 'Erreur réseau — relance le bouton pour continuer (reprend où ça s\'est arrêté).';
        bar.classList.remove('active');
        btn.disabled = false;
      });
  }

  btn.addEventListener('click', function () {
    btn.disabled = true;
    wrap.style.display = '';
    setProgress(0, 'Démarrage…');
    nextBatch(0, 0);
  });
})();
</script>
HTML;
    }

    /**
     * JS des boutons « Importer » / « Réimporter » de chaque ligne : appel AJAX
     * à ajaxImportOneMicrofiche(), puis mise à jour de la ligne sur place
     * (statut, compteurs, date) et du compteur du bouton global. Aucun
     * rechargement : on reste sur l'onglet « CSV microfiches présents » avec
     * le filtre saisi, on peut enchaîner les motos.
     */
    private function microfichesImportOneScript(): string
    {
        return <<<'HTML'
<script>
(function () {
  var table = document.getElementById('ms-microfiches-csv-table');
  if (!table) { return; }

  function fmt(n) { return (parseInt(n, 10) || 0).toLocaleString('fr-FR'); }

  function setResult(box, text, cls) {
    box.className = 'js-mf-result help-block' + (cls ? ' ' + cls : '');
    box.style.display = '';
    box.textContent = text;
  }

  // Le bouton global annonce un nombre de fichiers nouveaux : on le tient à
  // jour quand une ligne « À importer » vient d'être importée à la main.
  function decrementNewCount() {
    var btn = document.getElementById('ms-mf-import-new-btn');
    if (!btn) { return; }
    var n = Math.max(0, (parseInt(btn.dataset.total, 10) || 0) - 1);
    btn.dataset.total = String(n);
    btn.textContent = 'Tout importer ce qui est nouveau (' + n + ')';
    if (n === 0) { btn.disabled = true; }
  }

  table.addEventListener('click', function (e) {
    var btn = e.target.closest && e.target.closest('.js-mf-import-one');
    if (!btn || btn.disabled) { return; }
    e.preventDefault();

    var tr  = btn.closest('tr');
    var box = tr.querySelector('.js-mf-result');
    var label = btn.textContent;
    btn.disabled = true;
    btn.textContent = 'Import en cours…';
    setResult(box, '', '');
    box.style.display = 'none';

    var body = new FormData();
    body.append('ajaxImportOneMicrofiche', '1');
    body.append('serial', btn.dataset.serial);

    fetch(window.location.href, {
      method: 'POST',
      body: body,
      headers: { 'X-Requested-With': 'XMLHttpRequest' },
      credentials: 'same-origin'
    })
      .then(function (r) { return r.json(); })
      .then(function (data) {
        btn.disabled = false;
        if (!data.report) {
          btn.textContent = label;
          setResult(box, data.message || 'Import impossible.', 'text-danger');
          return;
        }
        if (!data.moto_found) {
          btn.textContent = label;
          setResult(box, 'Moto introuvable en base : importer d\'abord le CSV motos correspondant.', 'text-danger');
          return;
        }

        var r = data.report;
        tr.querySelector('.js-mf-nb').textContent = fmt(data.nb_microfiches);
        tr.querySelector('.js-mf-hot').textContent = fmt(data.nb_hotspots);
        tr.querySelector('.js-mf-last').textContent = data.last_import || '—';
        if (data.nb_microfiches > 0) {
          var status = tr.querySelector('.js-mf-status');
          status.innerHTML = '';
          var span = document.createElement('span');
          span.className = 'label label-success';
          span.title = 'Importé le ' + (data.last_import || '');
          span.textContent = '✓ Importé';
          status.appendChild(span);
          btn.textContent = 'Réimporter';
          if (tr.dataset.new === '1') {
            tr.dataset.new = '0';
            decrementNewCount();
          }
        } else {
          btn.textContent = label;
        }

        var text = fmt(r.microfiches_inserted) + ' microfiche(s) ajoutée(s), '
          + fmt(r.microfiches_updated) + ' mise(s) à jour · '
          + fmt(r.hotspots_inserted) + ' hotspot(s) ajouté(s), '
          + fmt(r.hotspots_updated) + ' mis à jour · '
          + (r.duration_ms / 1000).toLocaleString('fr-FR', { maximumFractionDigits: 1 }) + ' s';
        if (r.errors > 0) {
          text += ' · ' + r.errors + ' erreur(s) : ' + (data.error_messages || []).join(' | ');
        }
        setResult(box, text, r.errors > 0 ? 'text-warning' : 'text-success');
      })
      .catch(function () {
        btn.disabled = false;
        btn.textContent = label;
        setResult(box, 'Erreur réseau ou serveur : relancer l\'import de cette ligne.', 'text-danger');
      });
  });
})();
</script>
HTML;
    }

    /**
     * Un lot de l'import "Tout importer ce qui est nouveau", appelé en AJAX
     * répété par le JS de la page jusqu'à épuisement du backlog. Répond en
     * JSON et quitte — jamais de rendu de page.
     *
     * Sans état côté serveur entre deux appels : "nouveau" (nb_microfiches=0)
     * est recalculé à chaque appel depuis la BDD, donc reprendre après une
     * page rechargée, un onglet fermé ou une coupure réseau ne perd rien et
     * ne duplique rien (idempotent, comme l'import lui-même).
     */
    private function ajaxImportNewMicrofichesBatch(string $importsDir): void
    {
        header('Content-Type: application/json; charset=utf-8');

        $microficheCsvs = $this->scanMicrofichesCsvs($importsDir);
        $newCsvs = array_filter($microficheCsvs, static fn($info) => ($info['nb_microfiches'] ?? 0) === 0);

        // "nouveau" (nb_microfiches=0) n'est PAS la même chose que "traitable
        // par ce lot". Un fichier dont la moto n'existe pas en base reste à
        // nb_microfiches=0 pour toujours — il ne peut jamais réussir. Sans ce
        // tri, la boucle le recompte comme "restant" à chaque appel, sans fin
        // (constaté le 07/10 : compteur passé largement au-delà du total de
        // départ, la page n'atteignait jamais "terminé").
        //
        // On ne retire PAS ces fichiers de la liste "nouveau" affichée dans le
        // tableau (ils y restent, utile pour voir lesquels manquent de moto) :
        // on les exclut seulement du PÉRIMÈTRE QUE CE LOT BOUCLE.
        $resolvable = $this->filterResolvableMotoSerials(array_keys($newCsvs));
        $loopableCsvs = array_intersect_key($newCsvs, array_flip($resolvable));
        $unresolvableCount = count($newCsvs) - count($loopableCsvs);
        $remainingBefore = count($loopableCsvs);

        $importer = new MicrofichesImporter();
        $processed = [];
        $start = microtime(true);

        // L'ordre (alphabétique du serial, hérité de scanMicrofichesCsvs) est
        // CONSERVÉ : un lot traite toujours le début de la même liste triée
        // que le précédent aurait continué, jamais un sous-ensemble arbitraire.
        foreach ($loopableCsvs as $serial => $csv) {
            try {
                $report = $importer->importFile($csv['path'], $serial);
                $arr = $report->toArray();
                $processed[] = ['serial' => $serial, 'errors' => $arr['errors'], 'microfiches' => $arr['microfiches_inserted']];
            } catch (Throwable $e) {
                $processed[] = ['serial' => $serial, 'errors' => 1, 'fatal' => $e->getMessage()];
            }

            // Vérifié APRÈS un fichier complet, jamais en cours de fichier :
            // un fichier est entièrement traité ou pas du tout.
            if ((microtime(true) - $start) >= self::MICROFICHES_BATCH_TIME_BUDGET
                || count($processed) >= self::MICROFICHES_BATCH_MAX_FILES) {
                break;
            }
        }

        die(json_encode([
            'remaining_before'   => $remainingBefore,
            'remaining_after'    => max(0, $remainingBefore - count($processed)),
            'processed'          => $processed,
            'unresolvable_count' => $unresolvableCount,
            'done'               => $remainingBefore - count($processed) <= 0,
        ]));
    }

    /**
     * Import (ou réimport) d'UN fichier, appelé en AJAX par le bouton de sa
     * ligne. Répond en JSON avec le rapport et les nouvelles statistiques de
     * la ligne, puis quitte : la page n'est pas rechargée, l'onglet ouvert et
     * le filtre saisi restent en place.
     */
    private function ajaxImportOneMicrofiche(string $importsDir): void
    {
        header('Content-Type: application/json; charset=utf-8');

        $serial = (string) Tools::getValue('serial');
        // Même alphabet que les noms acceptés à l'upload : interdit tout
        // chemin (« ../ ») dans le nom reçu.
        if (!preg_match('/^[A-Za-z0-9_-]+$/', $serial)) {
            die(json_encode(['ok' => false, 'serial' => $serial, 'message' => 'Serial invalide.']));
        }
        $path = $importsDir . '/' . $serial . '.csv';
        if (!is_file($path) || !is_readable($path)) {
            die(json_encode(['ok' => false, 'serial' => $serial, 'message' => 'Fichier introuvable sur le serveur.']));
        }

        try {
            $report = (new MicrofichesImporter())->importFile($path, $serial);
        } catch (Throwable $e) {
            die(json_encode(['ok' => false, 'serial' => $serial, 'message' => 'Erreur fatale : ' . $e->getMessage()]));
        }

        $a      = $report->toArray();
        $stats  = $this->fetchMicroficheStats([$serial]);
        $row    = $stats[$serial] ?? ['id_moto' => 0, 'nb_microfiches' => 0, 'last_import' => null, 'nb_hotspots' => 0];
        $errors = array_map(static function ($err) {
            return '[' . $err['level'] . '] ' . $err['key'] . ' — ' . $err['error'];
        }, array_slice($report->errors, 0, 5));

        die(json_encode([
            'ok'             => $report->motoId !== null && $a['errors'] === 0,
            'serial'         => $serial,
            'moto_found'     => $report->motoId !== null,
            'report'         => $a,
            'error_messages' => $errors,
            'nb_microfiches' => $row['nb_microfiches'],
            'nb_hotspots'    => $row['nb_hotspots'],
            'last_import'    => $row['last_import'],
        ]));
    }

    /**
     * Parmi une liste de serials, lesquels ont une moto correspondante en
     * base ? Une seule requête batch (pas une par fichier).
     *
     * @param array<int,string> $serials
     * @return array<int,string>
     */
    private function filterResolvableMotoSerials(array $serials): array
    {
        if ($serials === []) {
            return [];
        }
        $list = "'" . implode("','", array_map('pSQL', $serials)) . "'";
        $rows = Db::getInstance()->executeS(
            'SELECT `serial` FROM `' . _DB_PREFIX_ . 'ms_moto_serial` '
            . "WHERE `serial` IN ($list)"
        );

        return array_column((array) $rows, 'serial');
    }

    private function runMicrofichesImports(array $csvs): string
    {
        $importer = new MicrofichesImporter();
        $reports  = [];
        foreach ($csvs as $serial => $csv) {
            try {
                $reports[$serial] = $importer->importFile($csv['path'], $serial);
            } catch (Throwable $e) {
                return $this->renderAlert('danger', sprintf(
                    'Erreur fatale sur %s : %s',
                    $serial, $e->getMessage()
                ));
            }
        }
        return $this->renderMicrofichesReports($reports);
    }

    /**
     * @param array<string, array{path: string, size_ko: float, modified: string}> $csvs
     */
    private function renderMicrofichesPage(string $importsDir, array $csvs): string
    {
        $dir  = htmlspecialchars($importsDir);
        $umax = htmlspecialchars((string) ini_get('upload_max_filesize'));
        $pmax = htmlspecialchars((string) ini_get('post_max_size'));

        // -- Onglet 1 : téléverser (multi-CSV + ZIP) ----------------------
        $tabUpload = '<h4 style="margin-top:0">Téléverser un ou plusieurs CSV microfiches</h4>'
            . '<form method="post" action="" enctype="multipart/form-data">'
            . '<p>Sélectionner <strong>un ou plusieurs</strong> fichiers <code>.csv</code> '
            . '(Ctrl+clic / Cmd+clic pour multi-sélection). Le nom de chaque fichier (sans extension) '
            . 'doit correspondre au <strong>serial constructeur</strong> d\'une moto déjà en BDD '
            . '(ex. <code>F0403X7.csv</code> pour la GASGAS EC 300 2024). '
            . 'Chaque fichier est déposé dans <code>' . $dir . '</code> ; lancez ensuite l\'import '
            . 'depuis l\'onglet « CSV microfiches présents ».</p>'
            . '<p><input type="file" name="microfiches_csv_files[]" accept=".csv" multiple required /> '
            . '<button type="submit" name="submitUploadMicrofichesCsv" value="1" class="btn btn-primary">'
            . 'Téléverser</button></p>'
            . '<p class="help-block"><em>Pré-requis : importer d\'abord le CSV motos correspondant '
            . '(la moto pivot doit exister dans <code>ps_ms_moto</code>). '
            . 'Limites PHP serveur : upload_max_filesize=' . $umax . ', post_max_size=' . $pmax
            . ' (somme des fichiers).</em></p>'
            . '</form>'
            . '<hr />'
            . '<h4>Téléverser un ZIP contenant N CSV microfiches</h4>'
            . '<form method="post" action="" enctype="multipart/form-data">'
            . '<p>Pour les très gros batches (au-delà des limites HTTP du multi-file), envoyer '
            . 'un <strong>fichier ZIP</strong> contenant les CSV à plat (1 seul niveau, pas de sous-dossiers). '
            . 'Chaque CSV à l\'intérieur doit suivre la convention '
            . '<code>&lt;SERIAL&gt;.csv</code> (autres fichiers ignorés).</p>'
            . '<p><input type="file" name="microfiches_zip_file" accept=".zip,application/zip" required /> '
            . '<button type="submit" name="submitUploadMicrofichesZip" value="1" class="btn btn-primary">'
            . 'Téléverser le ZIP</button></p>'
            . '<p class="help-block"><em>Sécurité : seuls les <code>.csv</code> à nom valide sont '
            . 'extraits, les chemins sont aplatis (basename). Garde-fou anti zip-bomb à 5000 fichiers. '
            . 'Après l\'upload, lancez l\'import depuis l\'onglet « CSV microfiches présents ».</em></p>'
            . '</form>';

        // -- Onglet 2 : CSV présents --------------------------------------
        $descPresent = '<p class="alert alert-info" style="margin-top:0">'
            . 'CSV microfiches <strong>présents sur le serveur</strong> (<code>' . $dir . '</code>). '
            . 'Statut « À importer » = pas encore en base, « ✓ Importé » = déjà traité, « Moto absente » = aucune moto ne porte ce serial (importer d\'abord le CSV motos). '
            . 'Après un upload (CSV ou ZIP), cliquez <strong>« Tout importer ce qui est nouveau »</strong> '
            . '(traitement par lots, sans time-out) ; ou importez un fichier précis via son bouton, sans rechargement de la page.</p>';

        if ($csvs === []) {
            $tabPresent = $descPresent
                . '<p><em>Aucun CSV microfiches présent dans <code>' . $dir . '</code> pour l\'instant.</em></p>';

            return $this->renderTabbedPanel('Import microfiches', [
                ['label' => 'Téléverser des CSV', 'html' => $tabUpload],
                ['label' => 'CSV microfiches présents', 'html' => $tabPresent],
            ]);
        }

        // Compte les CSV jamais importés pour informer le bouton "Tout importer".
        // Le total affiché/utilisé par la barre de progression DOIT être le
        // même que celui que la boucle AJAX va réellement traiter (resolvable
        // uniquement) — sinon le compteur de fichiers traités dépasse le total
        // affiché et la barre semble "terminée" (100%+) alors que ça continue
        // encore (constaté le 07/10, avant ce correctif).
        $newSerials = [];
        foreach ($csvs as $serial => $c) {
            if (($c['nb_microfiches'] ?? 0) === 0) {
                $newSerials[] = $serial;
            }
        }
        $resolvableSerials = $this->filterResolvableMotoSerials($newSerials);
        $newCount = count($resolvableSerials);
        $unresolvableNewCount = count($newSerials) - $newCount;

        // Fichiers « À importer » dont la moto n'existe pas en base : l'import
        // échouerait forcément (« Moto introuvable »). On le dit sur la ligne
        // au lieu de les confondre avec les vrais nouveaux fichiers.
        $resolvableSet = array_flip(array_map('strval', $resolvableSerials));

        $rows = '';
        foreach ($csvs as $serial => $c) {
            $serial    = (string) $serial;
            $serialEsc = htmlspecialchars($serial);
            $isImported = ($c['nb_microfiches'] ?? 0) > 0;
            $motoMissing = !$isImported && !isset($resolvableSet[$serial]);
            if ($isImported) {
                $statusLabel = sprintf(
                    '<span class="label label-success" title="Importé le %s">✓ Importé</span>',
                    htmlspecialchars((string) $c['last_import'])
                );
                $lastImport = htmlspecialchars((string) ($c['last_import'] ?? ''));
            } elseif ($motoMissing) {
                $statusLabel = '<span class="label label-default" title="Aucune moto ne porte ce serial en base : '
                    . 'importer d\'abord le CSV motos correspondant.">Moto absente</span>';
                $lastImport  = '<em class="text-muted">&mdash;</em>';
            } else {
                $statusLabel = '<span class="label label-warning">À importer</span>';
                $lastImport  = '<em class="text-muted">&mdash;</em>';
            }
            $rows .= sprintf(
                '<tr data-serial="%s" data-new="%d">'
                . '<td><strong>%s</strong></td>'
                . '<td class="js-mf-status">%s</td>'
                . '<td class="js-mf-nb" style="text-align:right">%d</td>'
                . '<td class="js-mf-hot" style="text-align:right">%d</td>'
                . '<td class="js-mf-last">%s</td>'
                . '<td>%s Ko</td>'
                . '<td>%s</td>'
                . '<td><button type="button" class="btn btn-default js-mf-import-one" data-serial="%s"%s>%s</button>'
                . '<div class="js-mf-result help-block" style="margin:4px 0 0;display:none"></div></td>'
                . '</tr>',
                strtolower($serialEsc),
                (!$isImported && !$motoMissing) ? 1 : 0,
                $serialEsc,
                $statusLabel,
                (int) ($c['nb_microfiches'] ?? 0),
                (int) ($c['nb_hotspots'] ?? 0),
                $lastImport,
                $c['size_ko'],
                htmlspecialchars((string) ($c['modified'] ?? '')),
                $serialEsc,
                $motoMissing ? ' disabled title="Moto absente de la base : import impossible."' : '',
                $isImported ? 'Réimporter' : 'Importer'
            );
        }

        // Search JS inline : filtre les rows par data-serial (lowercase) qui contient le texte tapé.
        $searchJs = "(function(input){"
            . "var q=(input.value||'').toLowerCase();"
            . "document.querySelectorAll('#ms-microfiches-csv-table tbody tr').forEach(function(r){"
            . "r.style.display=(r.dataset.serial||'').indexOf(q)!==-1?'':'none';"
            . "});"
            . "})(this);";

        // En-têtes de colonnes collants (sticky) pour rester visibles pendant le
        // scroll interne de la liste.
        $stickyTh = 'position:sticky;top:0;background:#fafafa;z-index:1';

        $tabPresent = $descPresent
            . '<form method="post" action="">'
            . '<div class="row" style="margin-bottom:10px">'
            . '<div class="col-md-6">'
            . '<input type="text" class="form-control" placeholder="Filtrer par serial moto (ex. F040)..." '
            . 'oninput="' . $searchJs . '" />'
            . '</div>'
            . '<div class="col-md-6" style="text-align:right">'
            . sprintf(
                '<button type="button" id="ms-mf-import-new-btn" class="btn btn-primary" data-total="%d" %s>'
                . 'Tout importer ce qui est nouveau (%d)</button>'
                . ($unresolvableNewCount > 0
                    ? sprintf(
                        ' <span class="help-block" style="display:inline-block;margin:4px 0 0">'
                        . '%d fichier(s) ignoré(s) : moto absente de la base, import impossible.</span>',
                        $unresolvableNewCount
                    )
                    : ''),
                $newCount,
                $newCount === 0 ? 'disabled' : '',
                $newCount
            )
            . '</div>'
            . '</div>'
            . '<div id="ms-mf-import-progress" style="display:none;margin-bottom:10px">'
            . '<div class="progress" style="height:20px;margin-bottom:4px">'
            . '<div id="ms-mf-import-bar" class="progress-bar progress-bar-striped active" role="progressbar" '
            . 'style="width:0%;min-width:2em">0%</div>'
            . '</div>'
            . '<p id="ms-mf-import-status" class="help-block" style="margin:0"></p>'
            . '</div>'
            // Scroll interne : la liste peut compter des milliers de CSV, on la
            // cantonne dans une zone à hauteur fixe plutôt que d'étirer la page.
            . '<div style="max-height:460px;overflow:auto;border:1px solid #ddd;border-radius:3px">'
            . '<table id="ms-microfiches-csv-table" class="table" style="margin-bottom:0">'
            . '<thead><tr>'
            . '<th style="' . $stickyTh . '">Serial moto</th>'
            . '<th style="' . $stickyTh . '">Statut</th>'
            . '<th style="text-align:right;' . $stickyTh . '">Microfiches</th>'
            . '<th style="text-align:right;' . $stickyTh . '">Hotspots</th>'
            . '<th style="' . $stickyTh . '">Dernier import</th>'
            . '<th style="' . $stickyTh . '">Taille</th>'
            . '<th style="' . $stickyTh . '">Fichier modifié</th>'
            . '<th style="' . $stickyTh . '">Action</th>'
            . '</tr></thead>'
            . '<tbody>' . $rows . '</tbody>'
            . '</table>'
            . '</div>'
            . '<p class="help-block"><em>Idempotent : un réimport met à jour les microfiches '
            . 'et hotspots existants (clés : (moto+catégorie+nom) et (microfiche+article+sequence)). '
            . '<strong>Tout importer ce qui est nouveau</strong> traite uniquement les CSV avec '
            . '0 microfiche en BDD (statut "À importer") — utile après un upload batch ZIP ou multi-file. '
            . 'Traité par petits lots (requêtes répétées) : un gros backlog ne bloque plus le navigateur '
            . 'ni le serveur sur une seule requête sans fin.</em></p>'
            . '</form>'
            . $this->microfichesImportBatchScript()
            . $this->microfichesImportOneScript();

        return $this->renderTabbedPanel('Import microfiches', [
            ['label' => 'Téléverser des CSV', 'html' => $tabUpload],
            ['label' => 'CSV microfiches présents', 'html' => $tabPresent],
        ]);
    }

    /**
     * @param array<string, MicrofichesImportReport> $reports
     */
    private function renderMicrofichesReports(array $reports): string
    {
        $out = '<div class="panel"><h3>Rapport d\'import microfiches</h3>';
        foreach ($reports as $serial => $r) {
            $a = $r->toArray();
            if ($r->motoId === null) {
                $out .= sprintf(
                    '<div class="alert alert-warning">'
                    . '<h4>%s &mdash; %s</h4>'
                    . '<p>⚠️ <strong>Moto pivot introuvable</strong> : <code>%s</code> n\'existe pas dans <code>ps_ms_moto.serial_constructeur</code>. '
                    . 'Importer d\'abord le CSV motos correspondant, puis relancer cet import.</p>'
                    . '</div>',
                    htmlspecialchars($serial), htmlspecialchars($a['csv']), htmlspecialchars($serial)
                );
                continue;
            }
            $alertClass = count($r->errors) > 0 ? 'alert-warning' : 'alert-success';
            $out .= sprintf(
                '<div class="alert %s">'
                . '<h4>%s &mdash; %s</h4>'
                . '<ul>'
                . '<li>Moto résolue : id_moto = <strong>%d</strong></li>'
                . '<li>Hotspots lus : <strong>%d</strong></li>'
                . '<li>Hotspots skippés (invalides) : <strong>%d</strong></li>'
                . '<li>Catégories créées (auto) / réutilisées : <strong>%d / %d</strong></li>'
                . '<li>Microfiches insérées / mises à jour : <strong>%d / %d</strong></li>'
                . '<li>Hotspots insérés / mis à jour : <strong>%d / %d</strong></li>'
                . '<li>Durée : <strong>%d ms</strong></li>'
                . '<li>Erreurs SQL : <strong>%d</strong></li>'
                . '</ul>'
                . '</div>',
                $alertClass,
                htmlspecialchars($serial), htmlspecialchars($a['csv']),
                $a['moto_id'], $a['rows_read'], $a['rows_skipped'],
                $a['categories_created'], $a['categories_reused'],
                $a['microfiches_inserted'], $a['microfiches_updated'],
                $a['hotspots_inserted'], $a['hotspots_updated'],
                $a['duration_ms'], count($r->errors)
            );

            if (count($r->errors) > 0) {
                $out .= '<h5>Erreurs SQL (10 premières) :</h5><ul>';
                foreach (array_slice($r->errors, 0, 10) as $err) {
                    $out .= sprintf(
                        '<li><code>[%s] %s</code> &mdash; %s</li>',
                        htmlspecialchars($err['level']),
                        htmlspecialchars($err['key']),
                        htmlspecialchars($err['error'])
                    );
                }
                if (count($r->errors) > 10) {
                    $out .= sprintf('<li><em>&hellip; et %d autres</em></li>', count($r->errors) - 10);
                }
                $out .= '</ul>';
            }

            if (count($r->categoriesAutoCreated) > 0) {
                $out .= '<h5>Catégories auto-créées (à renommer en BO &mdash; brief §6.1.E) :</h5><ul>';
                foreach ($r->categoriesAutoCreated as $cat) {
                    $out .= sprintf(
                        '<li><code>%s</code> (partie=%s, numero=%d) &mdash; nom_fr = NULL</li>',
                        htmlspecialchars($cat['code']),
                        htmlspecialchars($cat['partie']),
                        $cat['numero']
                    );
                }
                $out .= '</ul>';
            }
        }
        $out .= '</div>';
        return $out;
    }

    private function renderAlert(string $type, string $msg): string
    {
        return sprintf(
            '<div class="alert alert-%s">%s</div>',
            htmlspecialchars($type),
            htmlspecialchars($msg)
        );
    }
}
