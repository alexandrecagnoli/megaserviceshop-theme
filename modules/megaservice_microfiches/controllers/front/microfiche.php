<?php
/**
 * PR7 — PDP microfiche : vue éclatée d'une partie moto + hotspots cliquables
 * + liste des pièces (réf OEM, qté recommandée, prix/panier si produit lié).
 *
 * URL V1 : /module/megaservice_microfiches/microfiche?id_microfiche=123
 *
 * Conforme à la maquette PDP_microfiche : image éclatée à gauche avec pastilles
 * numérotées positionnées, liste des pièces à droite. Les pièces dont le hotspot
 * est lié à un produit (PR8) affichent prix + dispo + ajout panier ; les autres
 * (id_product NULL) affichent un état "Bientôt disponible" (réf seule).
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

require_once _PS_MODULE_DIR_ . 'megaservice_microfiches/classes/MsMicrofiche.php';
require_once _PS_MODULE_DIR_ . 'megaservice_microfiches/classes/MsMicroficheCategorie.php';
require_once _PS_MODULE_DIR_ . 'megaservice_microfiches/classes/MsMoto.php';
// Règle de disponibilité commune du site (fiche, listing, panier, tunnel, planches).
require_once _PS_MODULE_DIR_ . 'megaservice_availability/classes/MsAvailabilityRule.php';

class Megaservice_microfichesMicroficheModuleFrontController extends ModuleFrontController
{
    /** @var MsMicrofiche|null */
    protected $microfiche;
    /** @var MsMoto|null */
    protected $moto;
    /** @var MsMicroficheCategorie|null */
    protected $categorie;

    /** SEO (Volet 1) : meta + canonical. */
    protected $msMetaTitle = '';
    protected $msMetaDescription = '';
    protected $msCanonical = '';

    public function init()
    {
        $idMicrofiche = (int) Tools::getValue('id_microfiche');

        if ($idMicrofiche > 0) {
            $microfiche = new MsMicrofiche($idMicrofiche);
            if (Validate::isLoadedObject($microfiche) && (bool) $microfiche->active) {
                $this->microfiche = $microfiche;
                $this->moto       = new MsMoto((int) $microfiche->id_moto);
                $this->categorie  = new MsMicroficheCategorie((int) $microfiche->id_categorie);
            }
        }

        if ($this->microfiche === null || !Validate::isLoadedObject($this->moto)) {
            Tools::redirect('index.php?controller=404');
        }

        $this->redirectToCanonicalSlug();

        parent::init();
    }

    /**
     * 301 vers l'adresse canonique quand le slug demandé n'est pas celui du
     * titre actuel : anciennes adresses anglaises, titres provisoires, slug
     * inventé, adresse sans slug. La planche est résolue par son numéro (stable),
     * le slug n'est que cosmétique : un titre renommé plus tard ne casse donc
     * aucune adresse déjà indexée.
     *
     * Sans boucle : la cible est construite avec exactement le slug attendu, que
     * cette même comparaison accepte. Paramètres d'adresse conservés (pagination,
     * filtres, suivi), hors paramètres de routage. Requêtes GET non-AJAX seules.
     */
    protected function redirectToCanonicalSlug()
    {
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET' || Tools::getValue('ajax')) {
            return;
        }
        $name     = (string) ($this->microfiche->nom_fr ?: $this->microfiche->nom_constructeur);
        $expected = Tools::str2url($name);
        $given    = (string) Tools::getValue('slug', '');
        if ($expected === '' || $given === $expected) {
            return;
        }

        $url = $this->context->link->getModuleLink(
            'megaservice_microfiches', 'microfiche',
            ['id_microfiche' => (int) $this->microfiche->id, 'slug' => $expected]
        );

        // Paramètres de la requête d'origine (hors routage) : conservés tels quels.
        $query = [];
        parse_str((string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_QUERY), $query);
        foreach (['fc', 'module', 'controller', 'id_microfiche', 'slug', 'isolang', 'id_lang'] as $routing) {
            unset($query[$routing]);
        }
        if ($query !== []) {
            $url .= (strpos($url, '?') === false ? '?' : '&') . http_build_query($query);
        }

        header('HTTP/1.1 301 Moved Permanently');
        header('Location: ' . $url);
        header('Cache-Control: no-cache');
        exit;
    }

    public function initContent()
    {
        parent::initContent();

        $hotspots = $this->fetchHotspots((int) $this->microfiche->id);

        $this->context->smarty->assign([
            'ms_microfiche' => $this->microficheToTemplate(),
            'ms_moto'       => $this->motoToTemplate(),
            'ms_hotspots'   => $hotspots,
            'ms_related'    => $this->fetchRelatedMicrofiches(),
            'ms_cart_url'   => $this->context->shop->getBaseURL(true) . 'index.php',
            'ms_cart_token' => Tools::getToken(false),
        ]);

        $this->setTemplate('module:megaservice_microfiches/views/templates/front/microfiche.tpl');
    }

    /**
     * Calcule meta + canonical PARESSEUSEMENT (getTemplateVarPage est appelé
     * pendant parent::initContent, avant la fin de notre initContent).
     */
    protected function ensureSeo()
    {
        if ($this->msMetaTitle !== ''
            || !Validate::isLoadedObject($this->microfiche)
            || !Validate::isLoadedObject($this->moto)) {
            return;
        }
        $mfName = $this->microfiche->nom_fr ?: $this->microfiche->nom_constructeur;
        $label  = trim($this->moto->marque . ' ' . $this->moto->core_name . ' ' . $this->moto->annee);

        $this->msMetaTitle       = $mfName . ' — ' . $label;
        $this->msMetaDescription = 'Vue éclatée et pièces d\'origine : ' . $mfName . ' pour ' . $label
            . '. Mega Service Shop.';
        $this->msCanonical = $this->context->link->getModuleLink(
            'megaservice_microfiches', 'microfiche',
            ['id_microfiche' => (int) $this->microfiche->id, 'slug' => Tools::str2url($mfName)]
        );
    }

    public function getTemplateVarPage()
    {
        $page = parent::getTemplateVarPage();
        $this->ensureSeo();
        if ($this->msMetaTitle !== '') {
            $page['meta']['title']       = $this->msMetaTitle;
            $page['meta']['description'] = $this->msMetaDescription;
        }

        return $page;
    }

    public function getCanonicalURL()
    {
        $this->ensureSeo();

        return $this->msCanonical !== '' ? $this->msCanonical : parent::getCanonicalURL();
    }

    /**
     * Hotspots de la microfiche, ordonnés par séquence, enrichis du produit lié
     * (prix TTC + dispo) et de leur position overlay en pourcentages.
     *
     * @return array<int,array<string,mixed>>
     */
    protected function fetchHotspots(int $idMicrofiche): array
    {
        $rows = Db::getInstance()->executeS(
            'SELECT `id_hotspot`, `id_product`, `article_ref`, `article_label`,
                    `sequence_number`, `position_x`, `position_y`, `qty_recommended`
             FROM `' . _DB_PREFIX_ . 'ms_microfiche_hotspot`
             WHERE `id_microfiche` = ' . $idMicrofiche . '
             ORDER BY `sequence_number` ASC, `id_hotspot` ASC'
        ) ?: [];

        $imgW = max(1, (int) $this->microfiche->image_width);
        $imgH = max(1, (int) $this->microfiche->image_height);

        // Disponibilité de TOUTES les pièces en une requête groupée
        // (MsAvailabilityRule::forProducts) — jamais une requête par pièce.
        $products = MsAvailabilityRule::forProducts(array_column($rows, 'id_product'), MsAvailabilityRule::SURFACE_MICROFICHE);
        $prices   = [];

        foreach ($rows as &$h) {
            $h['id_hotspot']      = (int) $h['id_hotspot'];
            $h['sequence_number'] = (int) $h['sequence_number'];
            $h['qty_recommended'] = max(1, (int) $h['qty_recommended']);
            // Position overlay : x depuis la gauche, y depuis le BAS (convention
            // BO, cf. AdminMsMicrofichesController). Bornées [0,100].
            $h['pos_left']   = min(100, max(0, (int) $h['position_x'] / $imgW * 100));
            $h['pos_bottom'] = min(100, max(0, (int) $h['position_y'] / $imgH * 100));

            $idProduct = (int) $h['id_product'];
            $h['has_product'] = false;
            $h['state'] = 'unlinked';
            if ($idProduct > 0 && isset($products[$idProduct])) {
                $this->enrichWithProduct($h, $products[$idProduct], $prices);
            }
        }
        unset($h);

        return $rows;
    }

    /**
     * Prix, disponibilité, lien et formulaire panier d'une pièce liée, à partir
     * de la ligne déjà chargée par MsAvailabilityRule::forProducts().
     *
     * Produit désactivé : « Non disponible », sans prix ni bouton. Produit
     * supprimé (lien orphelin) : traité comme une pièce non liée.
     *
     * Déclinaisons (décision du 24/12/2026) :
     *   - UNE seule déclinaison sans référence ni impact prix/poids (artefact
     *     d'import, 644 produits) = produit simple : ajout direct ;
     *   - plusieurs déclinaisons : le bouton ouvre la fiche pour choisir, jamais
     *     d'ajout silencieux de la déclinaison par défaut.
     *
     * @param array<string,mixed> $h
     * @param array<string,mixed> $p ligne forProducts()
     * @param array<int,float>    $prices cache des prix TTC par produit
     */
    protected function enrichWithProduct(array &$h, array $p, array &$prices): void
    {
        $idProduct = (int) $p['id_product'];
        $a         = $p['availability'];
        $nbComb    = (int) $p['nb_combinations'];
        $simple    = $nbComb === 0 || ($nbComb === 1 && (int) $p['combination_neutral'] === 1);

        $h['has_product'] = true;
        $h['id_product']  = $idProduct;
        $h['avail']       = $a;
        $h['state']       = $a['state'];
        $h['id_product_attribute'] = $simple ? (int) $p['cache_default_attribute'] : 0;
        $h['product_url'] = $this->context->link->getProductLink(
            $idProduct, $p['link_rewrite'], $p['category_rewrite'], $p['ean13'] ?: null
        );

        // Prix TTC, une fois par produit (une pièce peut figurer plusieurs fois).
        // Masqué quand la fiche le masque ; absent ou nul : ni prix ni bouton.
        $raw = null;
        if ($a['show_price']) {
            if (!isset($prices[$idProduct])) {
                $prices[$idProduct] = (float) Product::getPriceStatic($idProduct, true, $h['id_product_attribute'] ?: null);
            }
            $raw = $prices[$idProduct];
        }
        $h['price'] = $raw > 0
            ? ($this->context->currentLocale
                ? $this->context->currentLocale->formatPrice($raw, $this->context->currency->iso_code)
                : Tools::displayPrice($raw))
            : null;

        $action = MsAvailabilityRule::microficheAction($a, $raw, $nbComb, (int) $p['combination_neutral'] === 1);
        $h['can_add']      = $action === 'add';
        $h['needs_choice'] = $action === 'choose';
        $max = MsAvailabilityRule::microficheMaxQty($a, MsAvailabilityRule::extendedPurchase());
        $h['max_qty']     = $max;
        $h['default_qty'] = max(1, min((int) $h['qty_recommended'], $max));
        // URL d'ajout panier au format natif PS (même construction que les
        // miniatures produit) → interceptée par le handler AJAX d'app.js
        // (.js-ajax-add-to-cart) qui ouvre le panneau latéral.
        $h['add_to_cart_url'] = $this->context->link->getPageLink('cart', true, null, [
            'add'                  => 1,
            'id_product'           => $idProduct,
            'id_product_attribute' => $h['id_product_attribute'],
            'token'                => Tools::getToken(false),
        ]);
    }

    /**
     * Autres microfiches de la même moto (carrousel "pièces d'origine
     * compatibles"). Exclut la microfiche courante. Limité à 8.
     *
     * @return array<int,array<string,mixed>>
     */
    protected function fetchRelatedMicrofiches(): array
    {
        $rows = Db::getInstance()->executeS(
            'SELECT mf.`id_microfiche`, mf.`nom_constructeur`, mf.`nom_fr`,
                    mf.`image_thumb_url`, mf.`image_full_url`,
                    COUNT(h.`id_hotspot`) AS nb_pieces
             FROM `' . _DB_PREFIX_ . 'ms_microfiche` mf
             LEFT JOIN `' . _DB_PREFIX_ . 'ms_microfiche_hotspot` h
                    ON h.`id_microfiche` = mf.`id_microfiche`
             WHERE mf.`id_moto` = ' . (int) $this->moto->id . '
               AND mf.`active` = 1
               AND mf.`id_microfiche` <> ' . (int) $this->microfiche->id . '
             GROUP BY mf.`id_microfiche`
             ORDER BY mf.`nom_constructeur` ASC
             LIMIT 8'
        ) ?: [];

        foreach ($rows as &$r) {
            $r['id_microfiche'] = (int) $r['id_microfiche'];
            $r['nb_pieces']     = (int) $r['nb_pieces'];
            $r['display_name']  = ($r['nom_fr'] !== null && $r['nom_fr'] !== '')
                ? $r['nom_fr'] : $r['nom_constructeur'];
            $r['thumb']         = ($r['image_thumb_url'] !== null && $r['image_thumb_url'] !== '')
                ? $r['image_thumb_url'] : $r['image_full_url'];
            $r['url']           = $this->context->link->getModuleLink(
                'megaservice_microfiches', 'microfiche',
                ['id_microfiche' => $r['id_microfiche'], 'slug' => Tools::str2url($r['display_name'])]
            );
        }
        unset($r);

        return $rows;
    }

    /** @return array<string,mixed> */
    protected function microficheToTemplate(): array
    {
        $name = ($this->microfiche->nom_fr !== null && $this->microfiche->nom_fr !== '')
            ? $this->microfiche->nom_fr
            : $this->microfiche->nom_constructeur;

        return [
            'id_microfiche' => (int) $this->microfiche->id,
            'display_name'  => $name,
            'image_url'     => $this->microfiche->image_full_url,
            'image_width'   => (int) $this->microfiche->image_width,
            'image_height'  => (int) $this->microfiche->image_height,
            'partie'        => Validate::isLoadedObject($this->categorie) ? $this->categorie->partie : '',
        ];
    }

    /** @return array<string,mixed> */
    protected function motoToTemplate(): array
    {
        return [
            'id_moto'   => (int) $this->moto->id,
            'marque'    => $this->moto->marque,
            'annee'     => (int) $this->moto->annee,
            'nom_fr'    => $this->moto->nom_fr,
            'core_name' => $this->moto->core_name,
            // Nom de fichier brut : conservé pour les appelants qui le veulent tel quel.
            'picture'   => $this->moto->picture_main,
            // URL prête à l'emploi, détourée d'abord (cf. MsMoto). Le bandeau du
            // hero affichait l'image générique du thème en dur, quelle que soit
            // la moto — un reliquat d'avant la livraison des visuels.
            // Même règle que la page moto : photo du modèle, sinon photo de
            // partie déposée à la main (KTM 250 SX-F Factory Edition 2026).
            'picture_url' => $this->moto->pictureUrl(),
            'url'       => $this->context->link->getModuleLink(
                'megaservice_microfiches', 'moto',
                ['id_moto' => (int) $this->moto->id, 'slug' => $this->moto->slug()]
            ),
        ];
    }

    /**
     * Fil d'Ariane : Accueil > Pièces détachées > [moto] > [microfiche].
     */
    public function getBreadcrumbLinks()
    {
        $breadcrumb = parent::getBreadcrumbLinks();

        $breadcrumb['links'][] = [
            'title' => $this->module->l('Pièces détachées d\'origine', 'microfiche'),
            'url'   => '#',
        ];
        $motoSlug = $this->moto->slug();
        $breadcrumb['links'][] = [
            'title' => $this->moto->nom_fr,
            'url'   => $this->context->link->getModuleLink(
                'megaservice_microfiches', 'moto', ['id_moto' => (int) $this->moto->id, 'slug' => $motoSlug]
            ),
        ];

        // Niveau "Partie" (cycle / moteur) dérivé de la catégorie de la microfiche.
        $partie = Validate::isLoadedObject($this->categorie) ? (string) $this->categorie->partie : '';
        if (in_array($partie, MsMicroficheCategorie::PARTIES, true)) {
            $breadcrumb['links'][] = [
                'title' => $partie === 'moteur'
                    ? $this->module->l('Partie moteur', 'microfiche')
                    : $this->module->l('Partie cycle', 'microfiche'),
                'url'   => $this->context->link->getModuleLink(
                    'megaservice_microfiches', 'moto',
                    ['id_moto' => (int) $this->moto->id, 'slug' => $motoSlug, 'partie' => $partie]
                ),
            ];
        }

        $breadcrumb['links'][] = [
            'title' => $this->microfiche->nom_fr ?: $this->microfiche->nom_constructeur,
            'url'   => $this->context->link->getModuleLink(
                'megaservice_microfiches', 'microfiche',
                ['id_microfiche' => (int) $this->microfiche->id, 'slug' => Tools::str2url($this->microfiche->nom_fr ?: $this->microfiche->nom_constructeur)]
            ),
        ];

        return $breadcrumb;
    }
}
