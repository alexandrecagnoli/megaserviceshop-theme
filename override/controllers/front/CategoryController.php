<?php

class CategoryController extends CategoryControllerCore
{
    /**
     * Racines dont LA PAGE RACINE elle-même passe en layout plein-largeur sans
     * sidebar ('full'). Test EXACT (cf. $template, ligne ~149) : seule la racine
     * est concernée, JAMAIS son sous-arbre — toute sous-catégorie en dessous garde
     * le layout 'default' (3 colonnes + sidebar filtres), car elle a de vrais
     * produits et de vrais filtres à proposer.
     *
     *   14  Sportswear et accessoires (Lifestyle) — page de présentation
     *   15  Équipement du motard (Équipements pilotes) — page de présentation
     *   533 Accessoires moto (PowerParts refondu) — la racine agrège 6 000+
     *       produits de toutes les familles : une sidebar de filtres y est
     *       illisible (toutes les valeurs de toutes les familles mélangées). On
     *       présente donc la racine SANS colonne de filtres (comme Sportswear),
     *       et on remplace le filtrage par un cocon sémantique « Type de pièce »
     *       sous la liste (cf. ms_type_piece_cocon). Les FAMILLES de 533, elles,
     *       gardent la sidebar + ses facettes (cf. configure_facets_533.php).
     *
     * À ne pas refusionner avec $SUBCAT_NAV_ROOT_IDS : la ligne d'ICÔNES de
     * navigation (ms_show_subcat_nav) s'affiche sur TOUT le sous-arbre (14/15/533),
     * layout plein-largeur ou pas — elle est injectée dans les DEUX variantes de
     * hero (cf. category-header.tpl et category-header-full.tpl).
     *
     * Templates disponibles :
     *   'default' — 3 colonnes + sidebar filtres
     *   'full'    — 4 colonnes pleine largeur, pas de sidebar
     */
    private static $FULL_WIDTH_ROOT_IDS = [14, 15, 533];

    /**
     * Racines dont le sous-arbre affiche la LIGNE D'ICÔNES de navigation entre
     * catégories (le « carousel » de catégories du hero). Superset de
     * $FULL_WIDTH_ROOT_IDS, volontairement découplé :
     *
     *   14  Sportswear et accessoires (PowerWear)
     *   15  Équipement du motard (PowerWear)
     *   533 Accessoires moto (= PowerParts refondu, branche import COMPLET)
     *
     * 533 partage la ligne d'icônes sur tout son sous-arbre. Sa RACINE est aussi
     * plein-largeur (cf. $FULL_WIDTH_ROOT_IDS), mais ses FAMILLES restent en layout
     * 'default' (3 colonnes + sidebar) : le carousel et le plein-largeur sont deux
     * réglages distincts, c'est pourquoi les deux listes sont découplées.
     * NB : l'ancienne branche « Accessoires powerparts » (41) a été supprimée le
     * 30/11/2026 ; le carousel a été déplacé de 41 vers 533, la vraie branche PowerParts.
     */
    private static $SUBCAT_NAV_ROOT_IDS = [14, 15, 533];

    /**
     * Catégories racines qui affichent le contexte "moto sélectionnée"
     * (bandeau moto + badge "Compatible"). Le FILTRAGE réel des produits/facettes
     * se fait dans ps_facetedsearch via le hook actionFacetedSearchFilters du
     * module megaservice_mountability — pas ici.
     */
    private static $MOTO_CONTEXT_ROOT_IDS = [
        560, // Kits pièces de rechange d'origine — les kits ne figurent sur aucune
             // vue éclatée, la compatibilité moto est leur seul filtre d'accès.
             // Remplace l'ancien placeholder vide 488 (désactivé).
        533, // Accessoires moto (PowerParts refondu) : reprend la compatibilité
             // moto de l'ex-41 (supprimée). À tenir synchro avec MOUNTABILITY_ROOT_CATEGORIES du
             // module megaservice_mountability (qui exécute le filtrage réel).
    ];

    /**
     * Racines dont le sous-arbre propose le grand sélecteur moto (celui de la
     * home) quand AUCUN filtre n'est actif.
     *
     *   12  Pièces détachées d'origine — couvre partie cycle (39), partie
     *       moteur (40) et les kits (488), qui en sont les enfants
     *   41  Accessoires Powerparts
     *
     * Sur ces pages, naviguer sans moto n'a guère de sens : le client tombe sur
     * des dizaines de milliers de références indifférenciées. On lui propose
     * donc de choisir sa moto avant de parcourir, plutôt qu'après.
     *
     * Volontairement plus large que $MOTO_CONTEXT_ROOT_IDS : le sélecteur est
     * une invitation, le bandeau de contexte une conséquence du filtre actif.
     */
    private static $MOTO_FINDER_ROOT_IDS = [12];

    /**
     * Racines où le grand sélecteur cède la place à un bandeau discret quand
     * AUCUNE moto n'est choisie (décision COPROJ du 01/10, REC-48).
     *
     * Sur Pièces d'origine le choix de la moto reste imposé par le grand
     * sélecteur ; sur PowerParts et les Kits, il masquait la liste qu'on vient
     * précisément chercher.
     *
     *   533 Accessoires moto (PowerParts refondu) : même bandeau discret, la
     *       liste reste visible dessous. Pas besoin de 533 dans $MOTO_FINDER_ROOT_IDS :
     *       le prompt prime déjà sur le grand sélecteur (cf. showMotoFinder).
     *   560 Kits pièces de rechange d'origine : sous Pièces d'origine (12), donc
     *       dans $MOTO_FINDER_ROOT_IDS — le prompt prime et remplace le grand
     *       sélecteur, comme sur PowerParts.
     */
    private static $MOTO_PROMPT_ROOT_IDS = [533, 560];

    /**
     * Catégories dont la page devient un hub d'orientation au lieu d'une liste.
     *
     *   12  Pièces détachées d'origine
     *
     * Sous le sélecteur, cette page remontait 40 897 produits sur 3 409 pages —
     * et les premiers affichés étaient des manuels d'utilisateur sans photo. Une
     * liste n'a aucun sens ici : sans moto, la compatibilité n'est pas connue, et
     * la compatibilité des pièces d'origine passe de toute façon par les vues
     * éclatées, pas par la montabilité (cf. $MOTO_CONTEXT_ROOT_IDS).
     *
     * On remplace donc la liste par deux chemins vers la même fin : le sélecteur
     * pour qui connaît sa moto, la navigation par gamme pour qui la cherche. Les
     * deux mènent au hub moto, inchangé.
     *
     * Volontairement limité à 12 : ses enfants (39 partie cycle, 40 partie
     * moteur) souffrent du même défaut, mais les y étendre se décide, cf. le
     * commentaire de showPartsHub().
     */
    private static $PARTS_HUB_CATEGORY_IDS = [12];

    /** Millésimes affichés sur une carte modèle avant le repli « + N ». */
    const HUB_YEARS_SHOWN = 6;

    /** Modèles affichés quand aucune gamme n'est choisie. */
    const HUB_MODELS_DEFAULT = 12;

    /** Garde-fou : une gamme très fournie ne doit pas rendre 300 cartes. */
    const HUB_MODELS_MAX = 60;

    /** Racine PowerParts refondue : layout plein-largeur + cocon « Type de pièce ». */
    const POWERPARTS_ROOT_ID = 533;

    /** Caractéristique « Type de pièce » (ps_feature) — alimente le cocon sémantique. */
    const TYPE_PIECE_FEATURE_ID = 62;

    /** @var int|null id_moto du "garage" (cookie), mémoïsé. */
    private $motoFilterId;

    public function init()
    {
        parent::init();

        // Retrait du filtre garage : ?ms_clear_moto=1 → efface le cookie + URL propre.
        if ((int) Tools::getValue('ms_clear_moto') === 1) {
            $this->context->cookie->ms_moto = 0;
            $this->context->cookie->write();
            Tools::redirect($this->context->link->getCategoryLink((int) $this->category->id));
        }
    }

    public function initContent()
    {
        // AVANT parent::initContent() : sur un clic de facette, ps_facetedsearch
        // ne redemande que la liste (ajax=1&action=productlist) et le parent rend
        // puis interrompt la requête. Posées après, ces variables n'existaient pas
        // dans ce rendu — le badge « Compatible » disparaissait jusqu'au prochain
        // chargement complet de la page (d'où sa réapparition au retour navigateur).
        $this->assignMotoContext();

        parent::initContent();
    }

    /**
     * Variables de contexte moto pour les templates de listing et les miniatures.
     */
    private function assignMotoContext()
    {
        // Exact — pas le sous-arbre : cf. commentaire de $FULL_WIDTH_ROOT_IDS.
        $template = in_array((int) $this->category->id, self::$FULL_WIDTH_ROOT_IDS, true)
            ? 'full'
            : 'default';

        $motoFilter = $this->motoFilterBanner();

        $this->context->smarty->assign([
            'ms_category_template'  => $template,
            'ms_is_full_width'      => $template === 'full',
            // Ligne d'icônes (carousel de catégories) : tout le sous-arbre
            // 14/15 ET 533, layout ou pas (cf. $SUBCAT_NAV_ROOT_IDS, subcatNavRoot()).
            'ms_show_subcat_nav'    => (bool) $this->subcatNavRoot(),
            // Suffixe de titre réservé à la racine PowerParts refondue (533) : le nom de
            // catégorie reste « Accessoires moto » (menu + fil d'Ariane courts), mais le
            // H1 (et le meta_title côté BO) affiche « Accessoires moto (Power Parts) ».
            'ms_h1_suffix'          => ((int) $this->category->id === self::POWERPARTS_ROOT_ID) ? ' (Power Parts)' : '',
            // Cocon sémantique « Type de pièce » sous la liste, racine 533 seule
            // (page plein-largeur sans facettes). [] ailleurs → bloc non rendu.
            'ms_type_piece_cocon'   => $this->typePieceCocon(),
            // Badge "Compatible" + contexte : uniquement quand un filtre moto est ACTIF.
            'ms_show_moto_context'  => (bool) $motoFilter,
            'ms_moto_filter'        => $motoFilter,
            // Listing vide FAUTE DE DONNÉES pour cette moto (≠ moto connue sans
            // pièce dans cette catégorie). Sans ce flag, le template servait le
            // générique "Aucun produit disponible pour le moment" — illisible
            // face à une catégorie de 4 000 produits.
            'ms_moto_no_data'       => $this->motoHasNoMountabilityData(),
            // Grand sélecteur moto (section de la home) quand aucun filtre n'est actif.
            'ms_show_moto_finder'   => $this->showMotoFinder(),
            // Bandeau discret « Choisir ma moto » (PowerParts, sans filtre actif).
            'ms_show_moto_prompt'   => $this->showMotoPrompt(),
            // Racine de branche pour le bloc « parent catégorie » de la sidebar.
            'ms_moto_context_root'  => $this->motoContextRoot(),
            // Produits réellement compatibles : le badge « Compatible » de la
            // carte doit vérifier, pas supposer (cf. compatibleProductIds).
            'ms_compatible_ids'     => $this->compatibleProductIds(),
        ]);

        $this->assignPartsHub();
    }

    /**
     * Racine (14/15) dont dépend la catégorie courante — racine elle-même,
     * dossier de niveau 3 (ex. "T-shirts - Polos - Chemises") ou feuille de
     * niveau 4 en-dessous. Null hors de ces deux branches.
     *
     * @return Category|null
     */
    private function fullWidthRoot()
    {
        return $this->rootContaining(self::$FULL_WIDTH_ROOT_IDS);
    }

    /**
     * Racine (14/15/533) dont le sous-arbre porte la ligne d'icônes du hero, ou
     * null hors de ces branches. Sert ms_show_subcat_nav et le choix des
     * catégories affichées (cf. getTemplateVarSubCategories).
     *
     * @return Category|null
     */
    private function subcatNavRoot()
    {
        return $this->rootContaining(self::$SUBCAT_NAV_ROOT_IDS);
    }

    /**
     * Première racine, parmi $rootIds, dont l'intervalle nleft/nright contient
     * la catégorie courante (donc à n'importe quelle profondeur du sous-arbre),
     * ou null. Mutualise le parcours de fullWidthRoot() et subcatNavRoot().
     *
     * @param  int[] $rootIds
     * @return Category|null
     */
    private function rootContaining(array $rootIds)
    {
        if (!$this->category->id) {
            return null;
        }

        foreach ($rootIds as $rootId) {
            $root = new Category((int) $rootId, (int) $this->context->language->id);
            if (!$root->id) {
                continue;
            }
            if ($this->category->nleft >= $root->nleft && $this->category->nright <= $root->nright) {
                return $root;
            }
        }

        return null;
    }

    /**
     * La ligne d'icônes du hero montre toujours les catégories juste sous la
     * racine (14/15/533), jamais les enfants de la page
     * courante : sur une feuille (ex. "Casques", qui n'a pas d'enfants), le
     * getSubCategories() natif renverrait un tableau vide et la ligne
     * disparaîtrait. On affiche donc systématiquement la fratrie de niveau 3,
     * avec celle qui contient la page courante marquée 'active' — qu'on soit
     * dessus directement ou sur une de ses feuilles de niveau 4 (ex. "T-shirt"
     * sous "T-shirts - Polos - Chemises").
     *
     * Hors des branches 14/15/533 : comportement natif inchangé.
     */
    protected function getTemplateVarSubCategories()
    {
        $root = $this->subcatNavRoot();
        if (!$root) {
            return $this->sortSubcategoriesByName(parent::getTemplateVarSubCategories());
        }

        $currentNleft  = $this->category->nleft;
        $currentNright = $this->category->nright;

        $subcategories = $this->withoutEmptySubcategories(
            $root->getSubCategories($this->context->language->id),
            $currentNleft,
            $currentNright
        );

        // Moto filtrée : les liens gardent ?moto= (l'URL est la source de vérité du filtre),
        // sinon un clic sur une famille ramenait au catalogue complet.
        $idMoto = $this->motoLinkId();

        return $this->sortSubcategoriesByName(array_map(function (array $category) use ($currentNleft, $currentNright, $idMoto) {
            $object = new Category((int) $category['id_category'], (int) $this->context->language->id);

            $category['image'] = $this->getImage($object, $object->id_image);
            $category['url']   = $idMoto
                ? MsMountability::motoFilteredCategoryUrl((int) $category['id_category'], $idMoto)
                : $this->context->link->getCategoryLink(
                    $category['id_category'],
                    $category['link_rewrite']
                );
            // Page courante = ce niveau 3 lui-même, ou une de ses feuilles de
            // niveau 4 (imbriquée dans son intervalle nleft/nright).
            $category['active'] = ($currentNleft >= $object->nleft && $currentNright <= $object->nright);

            return $category;
        }, $subcategories));
    }

    /**
     * Cartes de sous-catégories du hero triées par ordre alphabétique (demande
     * d'Alex du 24/12), au lieu de l'ordre des positions du back-office.
     * Tri à la française : accents et casse ignorés, nombres comparés comme des
     * nombres (« 2 temps » avant « 10 … »).
     *
     * @param array<int, array<string, mixed>> $subcategories
     */
    private function sortSubcategoriesByName(array $subcategories)
    {
        if (count($subcategories) < 2) {
            return $subcategories;
        }

        $collator = class_exists('Collator') ? new Collator('fr_FR') : null;
        if ($collator) {
            $collator->setStrength(Collator::SECONDARY);
            $collator->setAttribute(Collator::NUMERIC_COLLATION, Collator::ON);
        }

        usort($subcategories, function ($a, $b) use ($collator) {
            $na = isset($a['name']) ? (string) $a['name'] : '';
            $nb = isset($b['name']) ? (string) $b['name'] : '';
            if ($collator) {
                return $collator->compare($na, $nb);
            }

            return strnatcasecmp(Tools::replaceAccentedChars($na), Tools::replaceAccentedChars($nb));
        });

        return $subcategories;
    }

    /**
     * Retire de la ligne d'icônes les sous-catégories vides.
     *
     * Vide = aucun produit actif et visible dans tout son sous-arbre ; avec une
     * moto filtrée dans une branche à montabilité (533, 560), aucun produit
     * compatible avec cette moto (ex. « Suspensions WP », absente des fichiers de
     * montabilité, s'ouvrait sur une liste vide).
     *
     * Garde-fous : la catégorie qui contient la page courante reste toujours
     * affichée, et une moto sans aucune donnée de montabilité ne filtre rien de
     * plus (la page affiche déjà son message dédié, cf. motoHasNoMountabilityData).
     *
     * @param array<int, array<string, mixed>> $subcategories
     * @return array<int, array<string, mixed>>
     */
    private function withoutEmptySubcategories(array $subcategories, $currentNleft, $currentNright)
    {
        if (!$subcategories) {
            return $subcategories;
        }

        $ids  = array_map('intval', array_column($subcategories, 'id_category'));
        $rows = Db::getInstance()->executeS(
            'SELECT DISTINCT sub.`id_category` AS id_sub, cp.`id_product`
               FROM `' . _DB_PREFIX_ . 'category` sub
               JOIN `' . _DB_PREFIX_ . 'category` c
                 ON c.`nleft` >= sub.`nleft` AND c.`nright` <= sub.`nright`
               JOIN `' . _DB_PREFIX_ . 'category_product` cp ON cp.`id_category` = c.`id_category`
               JOIN `' . _DB_PREFIX_ . 'product_shop` ps
                 ON ps.`id_product` = cp.`id_product` AND ps.`id_shop` = ' . (int) $this->context->shop->id . '
                AND ps.`active` = 1 AND ps.`visibility` IN (\'both\', \'catalog\')
              WHERE sub.`id_category` IN (' . implode(',', $ids) . ')'
        ) ?: [];

        // Filtre moto : seulement là où la montabilité filtre réellement les produits.
        $compatible = null;
        if ($this->getMotoFilterId() && $this->isInMotoContextSubtree() && !$this->motoHasNoMountabilityData()) {
            $compatible = $this->compatibleProductIds();
        }

        $nonEmpty = [];
        foreach ($rows as $row) {
            if ($compatible === null || isset($compatible[(int) $row['id_product']])) {
                $nonEmpty[(int) $row['id_sub']] = true;
            }
        }

        return array_values(array_filter($subcategories, function (array $category) use ($nonEmpty, $currentNleft, $currentNright) {
            if (isset($nonEmpty[(int) $category['id_category']])) {
                return true;
            }
            $object = new Category((int) $category['id_category']);

            return $currentNleft >= $object->nleft && $currentNright <= $object->nright;
        }));
    }

    /**
     * Données du hub d'orientation qui remplace la liste produits (cf.
     * $PARTS_HUB_CATEGORY_IDS). Rien n'est posé hors de ces catégories : le
     * template ne rend le hub que sur `ms_show_parts_hub`.
     */
    private function assignPartsHub()
    {
        if (!$this->showPartsHub()) {
            $this->context->smarty->assign('ms_show_parts_hub', false);

            return;
        }

        // La gamme choisie reste dans l'URL (?gamme=Enduro) : pas de nouvelle
        // route à déclarer, et le lien est partageable et indexable.
        $gamme = trim((string) Tools::getValue('gamme'));
        if ($gamme !== '' && !in_array($gamme, MsMoto::TYPES, true)) {
            $gamme = '';
        }

        $this->context->smarty->assign([
            'ms_show_parts_hub' => true,
            'ms_hub_gammes'     => $this->partsHubGammes(),
            'ms_hub_gamme'      => $gamme,
            'ms_hub_models'     => $this->partsHubModels($gamme),
        ]);
    }

    /**
     * Le hub remplace-t-il la liste sur cette page ?
     *
     * Vrai avec ou sans moto en garage : sur ces branches le filtre moto ne
     * s'applique pas aux produits (cf. $MOTO_CONTEXT_ROOT_IDS), donc une liste y
     * est tout aussi indifférenciée dans les deux cas. Une moto en garage change
     * seulement ce que propose le hub, pas le fait qu'il s'affiche.
     *
     * Test sur l'identifiant exact, pas sur le sous-arbre : étendre aux enfants
     * 39 et 40 supprimerait leur liste produits, ce qui se décide avant de se
     * coder — elles sont des catégories marchandes à part entière.
     */
    private function showPartsHub()
    {
        return $this->category->id
            && in_array((int) $this->category->id, self::$PARTS_HUB_CATEGORY_IDS, true)
            && $this->motoClassesAvailable();
    }

    /**
     * MsMoto vit dans megaservice_microfiches, pas dans le thème : si le module
     * est désinstallé, le hub s'efface au lieu de casser la catégorie.
     */
    private function motoClassesAvailable()
    {
        if (class_exists('MsMoto')) {
            return true;
        }

        $file = _PS_MODULE_DIR_ . 'megaservice_microfiches/classes/MsMoto.php';
        if (is_file($file)) {
            require_once $file;
        }

        return class_exists('MsMoto');
    }

    /**
     * Les gammes (type de moto), avec leur nombre de modèles distincts et une
     * photo représentative — celle du millésime le plus récent qui en a une.
     *
     * @return array<int, array{type:string,label:string,nb:int,picture:string,url:string}>
     */
    private function partsHubGammes()
    {
        $table = _DB_PREFIX_ . 'ms_moto';

        $rows = Db::getInstance()->executeS(
            'SELECT t.`type`, t.`nb`,
                    (SELECT m2.`picture_main` FROM `' . $table . '` m2
                      WHERE m2.`type` = t.`type` AND m2.`active` = 1
                        AND m2.`picture_main` IS NOT NULL AND m2.`picture_main` <> ""
                      ORDER BY m2.`annee` DESC LIMIT 1) AS picture
               FROM (SELECT `type`, COUNT(DISTINCT CONCAT(`marque`, "|", `core_name`)) AS nb
                       FROM `' . $table . '`
                      WHERE `active` = 1
                      GROUP BY `type`) t'
        ) ?: [];

        $byType = [];
        foreach ($rows as $r) {
            $byType[(string) $r['type']] = $r;
        }

        // Ordre de MsMoto::TYPES plutôt que celui du SQL : l'ordre d'affichage
        // ne doit pas bouger au gré du catalogue.
        $out = [];
        foreach (MsMoto::TYPES as $type) {
            if (empty($byType[$type]) || (int) $byType[$type]['nb'] === 0) {
                continue;
            }
            $out[] = [
                'type'    => $type,
                'label'   => $this->gammeLabel($type),
                'nb'      => (int) $byType[$type]['nb'],
                'picture' => $this->motoPictureUrl((string) $byType[$type]['picture']),
                'url'     => $this->hubGammeUrl($type),
            ];
        }

        return $out;
    }

    /** `Electrique` est stocké sans accent (enum SQL) ; l'affichage en porte un. */
    private function gammeLabel($type)
    {
        return $type === 'Electrique' ? 'Électrique' : (string) $type;
    }

    /**
     * URL de la page courante filtrée sur une gamme.
     *
     * Le paramètre est ajouté à la main plutôt que passé à getCategoryLink() :
     * sa signature n'accepte pas de paramètres libres — son 4e argument est la
     * chaîne de facettes de ps_facetedsearch, pas un tableau de query string.
     */
    private function hubGammeUrl($type)
    {
        $url = $this->context->link->getCategoryLink($this->category);

        return $url
            . (strpos($url, '?') === false ? '?' : '&')
            . 'gamme=' . urlencode((string) $type);
    }

    /**
     * Les modèles à afficher : ceux de la gamme choisie, sinon les plus récents.
     *
     * Une ligne de ps_ms_moto = un couple (modèle, millésime). On regroupe par
     * modèle et on porte les millésimes SUR la carte : une pièce dépend de
     * l'année, le choix doit rester explicite — mais sans page intermédiaire
     * entre le modèle et son hub.
     *
     * @return array<int, array{marque:string,name:string,picture:string,years:array}>
     */
    private function partsHubModels($gamme)
    {
        $table = _DB_PREFIX_ . 'ms_moto';

        // Deux passes, et c'est voulu. Une seule requête avec LIMIT donnerait des
        // millésimes TRONQUÉS : limiter les lignes limite les couples
        // (modèle, année), pas les modèles. Une carte aurait annoncé « 2026,
        // 2025 » pour une moto produite depuis 2017 — faux, et sur un site de
        // pièces une année manquante se paie en retour client.
        //
        // Passe 1 : quels modèles afficher.
        $where = '`active` = 1';
        if ($gamme !== '') {
            $where .= ' AND `type` = "' . pSQL($gamme) . '"';
        }

        $max = $gamme !== '' ? self::HUB_MODELS_MAX : self::HUB_MODELS_DEFAULT;

        $keys = Db::getInstance()->executeS(
            'SELECT `marque`, `core_name`, MAX(`annee`) AS recent
               FROM `' . $table . '`
              WHERE ' . $where . '
              GROUP BY `marque`, `core_name`
              ORDER BY ' . ($gamme !== '' ? '`marque`, `core_name`' : 'recent DESC, `marque`, `core_name`') . '
              LIMIT ' . (int) $max
        ) ?: [];

        if (empty($keys)) {
            return [];
        }

        // Passe 2 : TOUS les millésimes de ces modèles, tronqués par personne.
        $pairs = [];
        foreach ($keys as $k) {
            $pairs[] = '(`marque` = "' . pSQL($k['marque']) . '"'
                     . ' AND `core_name` = "' . pSQL($k['core_name']) . '")';
        }

        $rows = Db::getInstance()->executeS(
            'SELECT `id_moto`, `marque`, `core_name`, `type`, `annee`, `picture_main`, `picture_cycle`, `picture_moteur`
               FROM `' . $table . '`
              WHERE `active` = 1 AND (' . implode(' OR ', $pairs) . ')
              ORDER BY `annee` DESC'
        ) ?: [];

        // L'ordre des cartes est celui de la passe 1, pas celui des millésimes.
        $models = [];
        foreach ($keys as $k) {
            $models[$k['marque'] . '|' . $k['core_name']] = [
                'marque'  => (string) $k['marque'],
                'name'    => (string) $k['core_name'],
                'picture' => '',
                'years'   => [],
            ];
        }

        foreach ($rows as $r) {
            $key = $r['marque'] . '|' . $r['core_name'];
            if (!isset($models[$key])) {
                continue;
            }

            if ($models[$key]['picture'] === '') {
                $models[$key]['picture'] = $this->motoPictureUrlFromRow($r);
            }

            $models[$key]['years'][] = [
                'annee' => (int) $r['annee'],
                'url'   => MsMoto::hubUrl(
                    $this->context,
                    (int) $r['id_moto'],
                    $r['marque'],
                    $r['core_name'],
                    $r['annee'],
                    $r['type']
                ),
            ];
        }

        // Millésimes du plus récent au plus ancien, quel que soit l'ordre SQL,
        // puis coupés : le surplus est annoncé, pas rendu. Le découpage est fait
        // ici et non dans le template, pour que le seuil reste une constante et
        // non un nombre recopié des deux côtés.
        foreach ($models as &$model) {
            usort($model['years'], function ($a, $b) {
                return $b['annee'] - $a['annee'];
            });

            $total = count($model['years']);
            $model['years_more'] = max(0, $total - self::HUB_YEARS_SHOWN);
            $model['years']      = array_slice($model['years'], 0, self::HUB_YEARS_SHOWN);
        }
        unset($model);

        return array_values($models);
    }

    /**
     * URL publique d'une photo de moto, ou '' si rien n'est disponible.
     *
     * Deux jeux coexistent, et on prend le meilleur disponible :
     *
     *   1. le DÉTOURÉ — `img/ms_moto/detoures/<nom>.webp`. Fond transparent, ce
     *      qui compte sur les cartes sombres du hub, et bien plus léger (113 Mo
     *      pour 1 755 fichiers, contre 375 Mo pour les originaux).
     *   2. l'ORIGINAL — `img/ms_moto/<picture_main>`, nom et extension exacts.
     *
     * Le repli n'est pas une précaution de principe : 103 visuels n'ont pas de
     * version détourée (déjà transparents à la source, ou écartés du traitement).
     * Sans lui, autant de motos perdraient leur image.
     *
     * L'extension change entre les deux jeux (.png/.jpg → .webp) : la base ne
     * stocke que le nom d'origine, on dérive donc le détouré en remplaçant
     * l'extension plutôt qu'en l'attendant du CSV.
     *
     * Même garde-fou que MotoController::partieImageUrl : un fichier absent rend
     * '' plutôt qu'une image cassée, le template a sa réserve.
     */
    /**
     * Photo d'une moto depuis sa ligne `ms_moto` : règle commune de
     * MsMoto::pictureUrlFromRow() (photo du modèle, puis photo de partie).
     * Sans le module microfiches, on garde la seule photo du modèle.
     */
    private function motoPictureUrlFromRow(array $row)
    {
        if ($this->motoClassesAvailable()) {
            return MsMoto::pictureUrlFromRow($row);
        }

        return $this->motoPictureUrl(isset($row['picture_main']) ? (string) $row['picture_main'] : '');
    }

    private function motoPictureUrl($relative)
    {
        $rel = trim((string) $relative);
        if ($rel === '' || strpos($rel, '..') !== false || strpos($rel, '/') !== false) {
            return '';
        }

        $base    = pathinfo($rel, PATHINFO_FILENAME);
        $detoure = 'detoures/' . $base . '.webp';

        foreach ([$detoure, $rel] as $candidate) {
            if (is_file(_PS_ROOT_DIR_ . '/img/ms_moto/' . $candidate)) {
                // « # » dans les noms constructeur : à encoder (REC-89).
                return __PS_BASE_URI__ . 'img/ms_moto/'
                    . implode('/', array_map('rawurlencode', explode('/', $candidate)));
            }
        }

        return '';
    }

    /**
     * Cocon sémantique « Type de pièce » affiché SOUS la liste, sur la seule
     * racine PowerParts (533) — page plein-largeur sans facettes (cf.
     * $FULL_WIDTH_ROOT_IDS). La racine agrège 6 000+ produits de toutes les
     * familles : une sidebar de filtres y est illisible. On la remplace par un
     * maillage interne vers chaque valeur de « Type de pièce », chaque lien
     * pointant la vue filtrée par la facette correspondante.
     *
     * Rend [] partout ailleurs : le template ne sort le bloc que si la variable
     * est non vide.
     *
     * L'URL de facette est produite par le sérialiseur NATIF de PrestaShop
     * (URLFragmentSerializer), celui-là même que ps_facetedsearch utilise pour
     * relire `q`. Il échappe les tirets internes des valeurs (« Protège-carter »
     * → « Protège--carter ») : une concaténation à la main produirait des liens
     * morts. On ne reproduit donc pas son format, on l'appelle.
     *
     * @return array<int, array{name:string,nb:int,url:string}>
     */
    private function typePieceCocon()
    {
        if ((int) $this->category->id !== self::POWERPARTS_ROOT_ID) {
            return [];
        }

        $serializerClass = 'PrestaShop\\PrestaShop\\Core\\Product\\Search\\URLFragmentSerializer';
        if (!class_exists($serializerClass)) {
            return [];
        }

        $idLang = (int) $this->context->language->id;
        $idShop = (int) $this->context->shop->id;

        // Valeurs de « Type de pièce » portées par au moins un produit VISIBLE
        // rattaché à la racine 533 (après rattachement chaîne complète, 533
        // « direct » couvre toute la branche — cf. associate_full_path_533.php).
        // Mêmes jointures que la magnitude d'une facette : le compteur colle à
        // ce que la vue filtrée affiche.
        $rows = Db::getInstance()->executeS(
            'SELECT fvl.value, COUNT(DISTINCT fp.id_product) AS nb
               FROM ' . _DB_PREFIX_ . 'feature_product fp
               JOIN ' . _DB_PREFIX_ . 'feature_value_lang fvl
                 ON fvl.id_feature_value = fp.id_feature_value AND fvl.id_lang = ' . $idLang . '
               JOIN ' . _DB_PREFIX_ . 'category_product cp
                 ON cp.id_product = fp.id_product AND cp.id_category = ' . self::POWERPARTS_ROOT_ID . '
               JOIN ' . _DB_PREFIX_ . 'product_shop ps
                 ON ps.id_product = fp.id_product AND ps.id_shop = ' . $idShop . '
                AND ps.active = 1 AND ps.visibility IN ("both", "catalog")
              WHERE fp.id_feature = ' . self::TYPE_PIECE_FEATURE_ID . '
              GROUP BY fp.id_feature_value
              ORDER BY fvl.value'
        ) ?: [];

        if (empty($rows)) {
            return [];
        }

        // Libellé de facette = nom de la caractéristique, exactement comme
        // ps_facetedsearch l'affiche et le relit (aucun nom d'URL custom ici).
        $facetLabel = (string) Db::getInstance()->getValue(
            'SELECT name FROM ' . _DB_PREFIX_ . 'feature_lang
              WHERE id_feature = ' . self::TYPE_PIECE_FEATURE_ID . ' AND id_lang = ' . $idLang
        );
        if ($facetLabel === '') {
            return [];
        }

        // Moto filtrée : compteurs limités aux produits compatibles (les types sans
        // aucun produit compatible disparaissent) et liens qui gardent ?moto=.
        $idMoto = $this->motoLinkId();
        if ($idMoto && !$this->motoHasNoMountabilityData()) {
            $compatible = $this->compatibleProductIds();
            $pairs = Db::getInstance()->executeS(
                'SELECT DISTINCT fvl.value, fp.id_product
                   FROM ' . _DB_PREFIX_ . 'feature_product fp
                   JOIN ' . _DB_PREFIX_ . 'feature_value_lang fvl
                     ON fvl.id_feature_value = fp.id_feature_value AND fvl.id_lang = ' . $idLang . '
                   JOIN ' . _DB_PREFIX_ . 'category_product cp
                     ON cp.id_product = fp.id_product AND cp.id_category = ' . self::POWERPARTS_ROOT_ID . '
                   JOIN ' . _DB_PREFIX_ . 'product_shop ps
                     ON ps.id_product = fp.id_product AND ps.id_shop = ' . $idShop . '
                    AND ps.active = 1 AND ps.visibility IN ("both", "catalog")
                  WHERE fp.id_feature = ' . self::TYPE_PIECE_FEATURE_ID
            ) ?: [];
            $counts = [];
            foreach ($pairs as $pair) {
                if (isset($compatible[(int) $pair['id_product']])) {
                    $counts[$pair['value']] = ($counts[$pair['value']] ?? 0) + 1;
                }
            }
            $rows = [];
            foreach ($counts as $value => $nb) {
                $rows[] = ['value' => $value, 'nb' => $nb];
            }
            usort($rows, function ($a, $b) {
                return strcoll((string) $a['value'], (string) $b['value']);
            });
            if (empty($rows)) {
                return [];
            }
        }

        $serializer = new $serializerClass();
        $base = $idMoto
            ? MsMountability::motoFilteredCategoryUrl((int) $this->category->id, $idMoto)
            : $this->context->link->getCategoryLink((int) $this->category->id);
        $glue = (strpos($base, '?') === false) ? '?' : '&';

        $out = [];
        foreach ($rows as $row) {
            $q = $serializer->serialize([$facetLabel => [(string) $row['value']]]);
            $out[] = [
                'name' => (string) $row['value'],
                'nb'   => (int) $row['nb'],
                'url'  => $base . $glue . 'q=' . rawurlencode($q),
            ];
        }

        return $out;
    }

    // ─────────────────────────────────────────────────────────────────────────
    // SEO (Volet 2, étapes 1-2 + 5) : canonical, non-redirection, meta
    // ─────────────────────────────────────────────────────────────────────────

    /** Canonical « moto seule » (sans facette q=) quand le filtre moto est actif. */
    public function getCanonicalURL()
    {
        if ($this->getMotoFilterId() && $this->isInMotoContextSubtree() && class_exists('MsMountability')) {
            return MsMountability::motoFilteredCategoryUrl((int) $this->category->id, $this->getMotoFilterId());
        }

        return parent::getCanonicalURL();
    }

    /**
     * Filtre moto actif → on NE redirige PAS : sinon PS ferait un 301 vers le
     * canonical « moto seule » et écraserait le param ?moto= et/ou les facettes.
     * Le <link rel="canonical"> (getCanonicalURL) suffit pour concentrer le SEO.
     */
    public function canonicalRedirection($canonicalURL = '')
    {
        if ($this->getMotoFilterId() && $this->isInMotoContextSubtree()) {
            return;
        }

        parent::canonicalRedirection($canonicalURL);
    }

    /** Title / meta dédiés à la moto + noindex des combinaisons moto + facette. */
    public function getTemplateVarPage()
    {
        $page = parent::getTemplateVarPage();

        $banner = ($this->getMotoFilterId() && $this->isInMotoContextSubtree())
            ? $this->motoFilterBanner()
            : null;

        if ($banner) {
            $page['meta']['title']       = 'Accessoires Powerparts pour ' . $banner['seo_label'];
            $page['meta']['description'] = 'Tous les accessoires Powerparts compatibles avec '
                . $banner['seo_label'] . ' — Mega Service Shop.';

            // Étape 5 (anti-duplication) : une facette EN PLUS de la moto → noindex.
            // Le canonical pointe déjà sur la vue « moto seule ».
            if (Tools::getValue('q')) {
                $page['meta']['robots'] = 'noindex,follow';
            }
        }

        return $page;
    }

    /** id_moto du filtre actif (URL prioritaire → cookie secours), 0 si absent. */
    /**
     * Moto à reporter dans les liens internes (?moto=), 0 sinon : seulement dans les
     * branches où la montabilité filtre les produits (533, 560).
     */
    private function motoLinkId()
    {
        if (!class_exists('MsMountability') || !$this->isInMotoContextSubtree()) {
            return 0;
        }

        return (int) $this->getMotoFilterId();
    }

    private function getMotoFilterId()
    {
        if ($this->motoFilterId === null) {
            $this->motoFilterId = $this->resolveMoto();
        }

        return $this->motoFilterId;
    }

    /** Délègue au module montabilité (même logique URL/cookie que le hook facetedsearch). */
    private function resolveMoto()
    {
        if (!class_exists('MsMountability')) {
            $file = _PS_MODULE_DIR_ . 'megaservice_mountability/classes/MsMountability.php';
            if (is_file($file)) {
                require_once $file;
            }
        }
        if (class_exists('MsMountability')) {
            return (int) MsMountability::resolveActiveMoto();
        }

        return (int) $this->context->cookie->ms_moto;
    }

    /**
     * Données du bandeau "Catalogue filtré sur X" (ou null si pas de filtre actif
     * sur cette catégorie). "changer" rouvre la modale (js-model-trigger),
     * "retirer" efface le cookie.
     *
     * @return array{label:string,clear_url:string}|null
     */
    private function motoFilterBanner()
    {
        $idMoto = $this->getMotoFilterId();
        if (!$idMoto || !$this->isInMotoContextSubtree()) {
            return null;
        }

        $row = Db::getInstance()->getRow(
            'SELECT `marque`, `annee`, `core_name`, `nom_fr`, `picture_main`, `picture_cycle`, `picture_moteur`
             FROM `' . _DB_PREFIX_ . 'ms_moto`
             WHERE `id_moto` = ' . (int) $idMoto . ' AND `active` = 1'
        );
        if (!$row) {
            return null;
        }

        $name  = $row['core_name'] !== '' ? $row['core_name'] : $row['nom_fr'];
        $base  = $this->context->link->getCategoryLink((int) $this->category->id);
        $clear = $base . (strpos($base, '?') !== false ? '&' : '?') . 'ms_clear_moto=1';

        return [
            'label'     => trim($row['annee'] . ' ' . $name),                        // bandeau (affichage)
            'seo_label' => trim($row['marque'] . ' ' . $name . ' ' . $row['annee']),  // title/meta
            // Fil d'Ariane : modèle PUIS année (« EC 300 2024 »), l'inverse du
            // bandeau. Le fil se lit comme un chemin, on y nomme d'abord la moto.
            'crumb'     => trim($name . ' ' . $row['annee']),
            'hub_url'   => $this->motoHubUrl((int) $idMoto),
            'clear_url' => $clear,
            // Photo du modèle, détourée d'abord. Le gabarit affichait l'image
            // générique du thème EN DUR : le bandeau montrait donc la même moto
            // quelle que soit celle du garage, alors que le hub, lui, affichait
            // la bonne. Même réserve qu'ailleurs si le fichier manque.
            // Règle commune MsMoto : photo de partie à défaut de photo du modèle.
            'picture_url' => $this->motoPictureUrlFromRow($row),
        ];
    }

    /**
     * Page « hub » de la moto (module microfiches). Chaîne vide si le module est
     * absent : l'override ne doit jamais dépendre de sa présence pour fonctionner.
     */
    private function motoHubUrl($idMoto)
    {
        if (!Module::isInstalled('megaservice_microfiches')) {
            return '';
        }
        $params = ['id_moto' => (int) $idMoto];
        if (class_exists('MsMountability')) {
            $slug = MsMountability::motoSlug($idMoto);
            if ($slug !== '') {
                $params['slug'] = $slug;
            }
        }

        return $this->context->link->getModuleLink('megaservice_microfiches', 'moto', $params);
    }

    /**
     * Fil d'Ariane sous filtre moto : on remplace le chemin de catégories par le
     * chemin de NAVIGATION réellement emprunté par le client.
     *
     *   Accueil > Pièces détachées d'origine > EC 300 2024 > Accessoires powerparts
     *
     * Sans ça, le fil affichait l'arborescence catalogue seule et le client
     * perdait la trace de la moto sur laquelle il filtre, sans moyen d'y revenir.
     * La structure reprend celle du fil du module microfiches (moto.php) pour que
     * les deux parcours se ressemblent.
     */
    public function getBreadcrumbLinks()
    {
        $breadcrumb = parent::getBreadcrumbLinks();

        $moto = $this->motoFilterBanner();
        if (!$moto || empty($breadcrumb['links'])) {
            return $breadcrumb;
        }

        // On ne garde que l'Accueil du fil natif, puis on reconstruit.
        $home = $breadcrumb['links'][0];
        $breadcrumb['links'] = [$home];

        // Même libellé et même url ('#') que le fil du module microfiches : ce
        // niveau est un intitulé de parcours, pas une catégorie navigable.
        $breadcrumb['links'][] = [
            'title' => 'Pièces détachées d\'origine',
            'url'   => '#',
        ];

        $breadcrumb['links'][] = [
            'title' => $moto['crumb'],
            'url'   => $moto['hub_url'] !== '' ? $moto['hub_url'] : '#',
        ];

        $breadcrumb['links'][] = [
            'title' => $this->category->name,
            'url'   => $this->context->link->getCategoryLink((int) $this->category->id),
        ];

        return $breadcrumb;
    }

    /**
     * Vrai quand un filtre moto est actif sur une catégorie Powerparts alors
     * qu'AUCUNE donnée de montabilité n'existe pour cette moto.
     *
     * Le hook actionFacetedSearchFilters force alors un résultat vide (filtre
     * `id_product IN (NULL)`), ce qui est le bon comportement — mais la page
     * doit le dire, sinon 4 000 produits disparaissent derrière un message
     * générique de catalogue vide. Cas courant tant que toutes les marques ne
     * sont pas importées : au moment de l'écriture, seul KTM l'était.
     */
    private function motoHasNoMountabilityData()
    {
        $idMoto = $this->getMotoFilterId();
        if (!$idMoto || !$this->isInMotoContextSubtree()) {
            return false;
        }
        if (!class_exists('MsMountability')) {
            return false;
        }

        return !MsMountability::hasMountabilityData($idMoto);
    }

    private function isInMotoContextSubtree()
    {
        return $this->isInSubtreeOf(self::$MOTO_CONTEXT_ROOT_IDS);
    }

    /**
     * Racine de la branche à contexte moto dont dépend la catégorie courante.
     *
     * Alimente le bloc « parent catégorie » de la sidebar, dont le libellé était
     * écrit en dur (« Accessoires powerparts ») du temps où la branche 41 était
     * seule concernée. Depuis l'ajout des Kits (488), il annonçait la mauvaise
     * catégorie.
     *
     * On renvoie la RACINE et non la catégorie courante : sur 41 > Freinage, le
     * bloc doit annoncer la branche (« Accessoires powerparts »), pas la
     * sous-catégorie où l'on se trouve.
     *
     * @return array{id:int,name:string}|null
     */
    private function motoContextRoot()
    {
        if (!$this->category->id) {
            return null;
        }

        foreach (self::$MOTO_CONTEXT_ROOT_IDS as $root_id) {
            $root = new Category((int) $root_id, (int) $this->context->language->id);
            if (!$root->id) {
                continue;
            }
            if ($this->category->nleft >= $root->nleft && $this->category->nright <= $root->nright) {
                return ['id' => (int) $root->id, 'name' => $root->name];
            }
        }

        return null;
    }

    /**
     * La catégorie courante est-elle dans le sous-arbre de l'une des racines ?
     *
     * S'appuie sur le nested set (nleft/nright). Attention : il doit être
     * cohérent — une corruption de l'arbre fausse silencieusement ce test, ce
     * qui s'est produit et a bloqué les facettes catégorie (cf.
     * data/sql/2026-09-23_reparation_arbre_categories.sql).
     *
     * @param int[] $rootIds
     */
    private function isInSubtreeOf(array $rootIds)
    {
        if (empty($rootIds) || !$this->category->id) {
            return false;
        }

        foreach ($rootIds as $root_id) {
            $root = new Category((int) $root_id);
            if (!$root->id) {
                continue; // racine supprimée ou pas encore créée
            }
            if ($this->category->nleft >= $root->nleft && $this->category->nright <= $root->nright) {
                return true;
            }
        }

        return false;
    }

    /**
     * Faut-il proposer le grand sélecteur moto (section de la home) ?
     *
     * Oui quand on est dans une branche « pièces » ET qu'aucun filtre moto n'est
     * actif. Dès qu'une moto est choisie, le bandeau de contexte prend le relais
     * et le sélecteur n'a plus lieu d'être — les deux ne coexistent jamais.
     */
    private function showMotoFinder()
    {
        if (!$this->isInSubtreeOf(self::$MOTO_FINDER_ROOT_IDS)) {
            return false;
        }

        // On ne masque le sélecteur QUE là où le bandeau de contexte le remplace
        // réellement, c'est-à-dire dans les branches où le filtre moto s'applique
        // aux produits (533, 560).
        //
        // Ailleurs — pièces détachées (12, 39, 40) — aucun filtrage n'a lieu : la
        // compatibilité y passe par les microfiches, pas par la montabilité. Le
        // sélecteur n'y est donc pas un filtre mais une PORTE D'ENTRÉE : on choisit
        // sa moto et on part sur sa page. Il doit rester visible même avec une moto
        // en garage, sinon ces pages n'affichent plus rien de moto — ni sélecteur
        // (masqué par le filtre) ni bandeau (hors périmètre de contexte).
        if ($this->getMotoFilterId() && $this->isInMotoContextSubtree()) {
            return false;
        }

        // PowerParts : le bandeau discret remplace le grand sélecteur, la liste
        // de pièces reste visible dessous (cf. showMotoPrompt).
        if ($this->isInSubtreeOf(self::$MOTO_PROMPT_ROOT_IDS)) {
            return false;
        }

        return true;
    }

    /**
     * Invitation discrète à choisir sa moto : sous-arbre PowerParts, aucun
     * filtre actif. Dès qu'une moto est en garage, le bandeau de contexte
     * prend le relais — les deux ne coexistent jamais.
     */
    private function showMotoPrompt()
    {
        return $this->isInSubtreeOf(self::$MOTO_PROMPT_ROOT_IDS) && !$this->getMotoFilterId();
    }

    /**
     * Identifiants des produits réellement compatibles avec la moto filtrée,
     * indexés en clés pour un test O(1) côté template.
     *
     * Le badge « Compatible » de la carte était affiché dès qu'un contexte moto
     * existait, sans jamais regarder le produit : sur une liste dont le filtre
     * de montabilité a sauté (facette Catégories), il affirmait donc du faux.
     * On lui donne de quoi vérifier.
     *
     * @return array<int, bool>
     */
    private function compatibleProductIds()
    {
        $idMoto = $this->getMotoFilterId();
        if (!$idMoto || !class_exists('MsMountability')) {
            return [];
        }

        $ids = MsMountability::getCompatibleProducts($idMoto);

        return $ids ? array_fill_keys(array_map('intval', $ids), true) : [];
    }
}
