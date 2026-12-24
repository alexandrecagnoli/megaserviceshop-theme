<?php
/**
 * Règle de disponibilité UNIQUE du site — fiche produit, cartes de listing,
 * panier, tunnel et planches de microfiches passent tous par ici.
 *
 * Sources (docs/SPEC_disponibilite_stock.md §2, CDC §5.4 à §5.6) :
 *   - stock magasin      = StockAvailable.quantity (G8 — pas encore branché,
 *                          vaut 0 presque partout) ; PRIORITAIRE ;
 *   - stock constructeur = available_for_order (écrit par l'import) ;
 *   - date constructeur  = available_date (hqETADate).
 *
 * États (CDC §5.4) et délais (décision du 24/09/2026) :
 *   immediate     Disponible immédiatement   stock magasin ≥ quantité     48 h
 *   on_order      Disponible sur commande    stock constructeur          5 à 7 jours
 *   preorder      Disponible sur commande    date constructeur future    date + 5 à 7 jours
 *   unavailable   Indisponible temporairement ni stock ni date           aucun délai, pas de bouton
 *   not_sellable  Non disponible              produit désactivé, ou non vendu en ligne
 *                                             (extensions logicielles)    pas de bouton
 *
 * Quand G8 écrira le stock magasin, l'état « immediate » s'appliquera tout seul :
 * aucune autre condition que quantity > 0 n'est testée.
 *
 * Interrupteur MS_ACHAT_SUR_COMMANDE (désactivé par défaut) — retour arrière
 * immédiat, sans redéploiement :
 *   - désactivé : comportement d'achat d'avant le 24/12 — précommande non
 *     commandable (ancienne règle §13) ; depuis une planche, achat seulement
 *     en stock magasin ;
 *   - activé    : précommande commandable partout (§17), et achat sur commande
 *     depuis les planches.
 * Les libellés et délais, eux, s'affichent dans les deux cas.
 *
 * Classe PURE pour compute() (aucun accès base) : testable sans PrestaShop.
 */
class MsAvailabilityRule
{
    const IMMEDIATE    = 'immediate';
    const ON_ORDER     = 'on_order';
    const PREORDER     = 'preorder';
    const UNAVAILABLE  = 'unavailable';
    const NOT_SELLABLE = 'not_sellable';

    const SURFACE_CATALOG    = 'catalog';
    const SURFACE_MICROFICHE = 'microfiche';

    const CONFIG_SWITCH = 'MS_ACHAT_SUR_COMMANDE';

    /** Catégories « visibles, non vendues en ligne » (décision du 19/11/2026). */
    const CONFIG_NOT_SELLABLE_CATEGORIES = 'MS_CATEGORIES_NON_VENDUES';
    const DEFAULT_NOT_SELLABLE_CATEGORIES = [815]; // Extensions logicielles (préprod)

    const DELAY_MIN_DAYS = 5;
    const DELAY_MAX_DAYS = 7;

    /**
     * @param array $d clés : active, store_qty, available_for_order,
     *                 available_date (Y-m-d|''), show_price, id_category_default
     * @param int    $qty      quantité demandée (ligne de panier) — 1 ailleurs
     * @param string $surface  catalog | microfiche
     * @param bool   $extended interrupteur MS_ACHAT_SUR_COMMANDE
     * @param string $today    Y-m-d (injectable pour les tests)
     * @param int[]  $notSellableCategories
     *
     * @return array{state:string, orderable:bool, show_price:bool, store_qty:int,
     *               date:?string, date_from:?string, date_to:?string, partial_immediate:int}
     */
    public static function compute(array $d, $qty = 1, $surface = self::SURFACE_CATALOG, $extended = false, $today = null, array $notSellableCategories = self::DEFAULT_NOT_SELLABLE_CATEGORIES)
    {
        $today    = $today ?: date('Y-m-d');
        $qty      = max(1, (int) $qty);
        $active   = !isset($d['active']) || (bool) $d['active'];
        $store    = (int) ($d['store_qty'] ?? 0);
        $afo      = (bool) ($d['available_for_order'] ?? false);
        $date     = self::normalizeDate($d['available_date'] ?? '');
        $future   = $date !== null && $date > $today;
        $category = (int) ($d['id_category_default'] ?? 0);

        $res = [
            'state'             => self::UNAVAILABLE,
            'orderable'         => false,
            'show_price'        => (bool) ($d['show_price'] ?? true),
            'store_qty'         => max(0, $store),
            'date'              => $future ? $date : null,
            'date_from'         => null,
            'date_to'           => null,
            'partial_immediate' => 0,
            'reason'            => null, // not_sellable : inactive | offline
        ];

        if (!$active) {
            $res['state'] = self::NOT_SELLABLE;
            $res['reason'] = 'inactive';
            $res['show_price'] = false;

            return $res;
        }

        // Visibles avec leur prix, jamais commandables en ligne (installation en
        // concession) — quelle que soit la valeur écrite par l'import.
        if ($category && in_array($category, $notSellableCategories, true)) {
            $res['state'] = self::NOT_SELLABLE;
            $res['reason'] = 'offline';

            return $res;
        }

        // 1. Stock magasin, prioritaire (CDC §5.6). Le bouton exige en plus
        //    available_for_order : PrestaShop refuse sinon l'ajout au panier
        //    (Cart::updateQty). Point à régler au branchement de G8 : une pièce
        //    en stock magasin mais en rupture constructeur s'affichera « en
        //    stock » sans bouton tant que l'import met available_for_order à 0.
        if ($store > 0 && $store >= $qty) {
            $res['state'] = self::IMMEDIATE;
            $res['orderable'] = $afo;

            return $res;
        }

        // 2. Stock constructeur (dont le reliquat d'une quantité > stock magasin).
        if ($afo) {
            $res['partial_immediate'] = max(0, $store);
            if ($future) {
                $res['state']     = self::PREORDER;
                $res['date_from'] = self::addDays($date, self::DELAY_MIN_DAYS);
                $res['date_to']   = self::addDays($date, self::DELAY_MAX_DAYS);
                $res['orderable'] = (bool) $extended;
            } else {
                $res['state']     = self::ON_ORDER;
                // Sur la fiche, la commande sur stock constructeur existait déjà ;
                // sur une planche, elle dépend de l'interrupteur.
                $res['orderable'] = $surface === self::SURFACE_MICROFICHE ? (bool) $extended : true;
            }

            return $res;
        }

        // 3. Ni stock ni commande constructeur.
        $res['state'] = self::UNAVAILABLE;

        return $res;
    }

    /**
     * Action proposée depuis une planche de microfiche.
     *
     *   add     ajout direct au panier (produit simple, ou UNE déclinaison sans
     *           référence ni impact prix/poids — artefact d'import, décision du 24/12)
     *   choose  plusieurs déclinaisons : renvoi vers la fiche pour choisir
     *   none    pas de bouton (non commandable, ou prix absent / nul)
     *
     * @param array      $a       résultat de compute()
     * @param float|null $price   prix TTC (null = masqué)
     * @param int        $nbCombinations
     * @param bool       $combinationNeutral
     */
    public static function microficheAction(array $a, $price, $nbCombinations, $combinationNeutral)
    {
        if (!$a['orderable'] || $price === null || (float) $price <= 0) {
            return 'none';
        }
        $simple = (int) $nbCombinations === 0 || ((int) $nbCombinations === 1 && $combinationNeutral);

        return $simple ? 'add' : 'choose';
    }

    /**
     * Quantité maximale proposée depuis une planche : bornée au stock magasin
     * tant que l'achat sur commande est coupé (le panier refuserait l'excédent),
     * 10 sinon (validé en préprod, à confirmer avec Jérôme).
     */
    public static function microficheMaxQty(array $a, $extended)
    {
        if ($a['state'] === self::IMMEDIATE && !$extended) {
            return max(1, min(10, (int) $a['store_qty']));
        }

        return 10;
    }

    /** Interrupteur, lu une fois par requête. */
    public static function extendedPurchase()
    {
        static $v = null;
        if ($v === null) {
            $v = (bool) Configuration::get(self::CONFIG_SWITCH);
        }

        return $v;
    }

    /** @return int[] */
    public static function notSellableCategories()
    {
        static $v = null;
        if ($v === null) {
            $raw = (string) Configuration::get(self::CONFIG_NOT_SELLABLE_CATEGORIES);
            $v = $raw === '' ? self::DEFAULT_NOT_SELLABLE_CATEGORIES : array_values(array_filter(array_map('intval', explode(',', $raw))));
        }

        return $v;
    }

    /**
     * Calcul groupé pour une liste de produits — UNE requête, quel que soit le
     * nombre de pièces (planches de microfiches). Stock lu sur la déclinaison
     * par défaut.
     *
     * @param int[] $ids
     *
     * @return array<int, array> id_product => données brutes + 'availability'
     */
    public static function forProducts(array $ids, $surface = self::SURFACE_MICROFICHE)
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        if (!$ids) {
            return [];
        }
        $p     = _DB_PREFIX_;
        $shop  = (int) Context::getContext()->shop->id;
        $lang  = (int) Context::getContext()->language->id;
        $rows = Db::getInstance(_PS_USE_SQL_SLAVE_)->executeS(
            'SELECT ps.id_product, ps.active, ps.available_for_order,
                    -- Déclinaison par défaut datée : sa date prime (comme sur la fiche).
                    IF(pasd.available_date > "1000-01-01", pasd.available_date, ps.available_date) AS available_date,
                    ps.show_price,
                    ps.id_category_default, ps.cache_default_attribute, p.ean13,
                    pl.link_rewrite, cl.link_rewrite AS category_rewrite,
                    COALESCE(sa.quantity, 0) AS store_qty,
                    COALESCE(pa.nb, 0) AS nb_combinations, COALESCE(pa.neutral, 0) AS combination_neutral
             FROM ' . $p . 'product_shop ps
             JOIN ' . $p . 'product p ON p.id_product = ps.id_product
             LEFT JOIN ' . $p . 'product_lang pl ON pl.id_product = ps.id_product AND pl.id_lang = ' . $lang . ' AND pl.id_shop = ' . $shop . '
             LEFT JOIN ' . $p . 'category_lang cl ON cl.id_category = ps.id_category_default AND cl.id_lang = ' . $lang . ' AND cl.id_shop = ' . $shop . '
             LEFT JOIN ' . $p . 'stock_available sa ON sa.id_product = ps.id_product
                    AND sa.id_product_attribute = IFNULL(ps.cache_default_attribute, 0) AND sa.id_shop IN (0, ' . $shop . ')
             LEFT JOIN ' . $p . 'product_attribute_shop pasd ON pasd.id_product = ps.id_product
                    AND pasd.id_shop = ' . $shop . ' AND pasd.default_on = 1
             LEFT JOIN (
                 SELECT pa0.id_product, COUNT(*) AS nb,
                        MIN(pa0.reference = "" AND pas0.price = 0 AND pas0.weight = 0) AS neutral
                 FROM ' . $p . 'product_attribute pa0
                 JOIN ' . $p . 'product_attribute_shop pas0 ON pas0.id_product_attribute = pa0.id_product_attribute AND pas0.id_shop = ' . $shop . '
                 WHERE pa0.id_product IN (' . implode(',', $ids) . ')
                 GROUP BY pa0.id_product
             ) pa ON pa.id_product = ps.id_product
             WHERE ps.id_shop = ' . $shop . ' AND ps.id_product IN (' . implode(',', $ids) . ')'
        ) ?: [];

        $extended = self::extendedPurchase();
        $cats     = self::notSellableCategories();
        $out = [];
        foreach ($rows as $r) {
            $r['availability'] = self::compute($r, 1, $surface, $extended, null, $cats);
            $out[(int) $r['id_product']] = $r;
        }

        return $out;
    }

    /**
     * Pour les gabarits : accepte un produit présenté par PrestaShop
     * (ProductLazyArray de fiche ou de listing) ou une ligne de panier.
     *
     * @param array|\ArrayAccess $product
     */
    public static function forPresentedProduct($product, $surface = self::SURFACE_CATALOG)
    {
        $isCartLine = isset($product['cart_quantity']);
        $d = [
            'active'              => isset($product['active']) ? $product['active'] : 1,
            // Ligne de panier : `quantity` = quantité commandée, le stock est
            // dans `quantity_available`. Fiche / listing : `quantity` = stock.
            'store_qty'           => $isCartLine ? ($product['quantity_available'] ?? 0) : ($product['quantity'] ?? 0),
            'available_for_order' => $product['available_for_order'] ?? 0,
            'available_date'      => $product['available_date'] ?? '',
            'show_price'          => $product['show_price'] ?? 1,
            'id_category_default' => $product['id_category_default'] ?? 0,
        ];
        $qty = $isCartLine ? (int) $product['cart_quantity'] : 1;

        return self::compute($d, $qty, $surface, self::extendedPurchase(), null, self::notSellableCategories());
    }

    /**
     * Produit dont la catégorie par défaut fait partie des catégories non vendues
     * en ligne (815 par défaut). Sert au blocage côté serveur du panier.
     */
    public static function isNotSellableProduct($idProduct)
    {
        $cats = self::notSellableCategories();
        if (!$cats || !(int) $idProduct) {
            return false;
        }
        $cat = (int) Db::getInstance(_PS_USE_SQL_SLAVE_)->getValue(
            'SELECT id_category_default FROM ' . _DB_PREFIX_ . 'product_shop
             WHERE id_product = ' . (int) $idProduct . ' AND id_shop = ' . (int) Context::getContext()->shop->id
        );

        return $cat && in_array($cat, $cats, true);
    }

    /**
     * Ligne de commande (page de confirmation) : pas de stock ni de date dans la
     * ligne, on relit le produit (une requête par ligne, quelques lignes au plus)
     * et on applique la quantité commandée.
     *
     * @param array|\ArrayAccess $line
     */
    public static function forOrderLine($line)
    {
        $id  = (int) ($line['product_id'] ?? ($line['id_product'] ?? 0));
        $qty = (int) ($line['product_quantity'] ?? ($line['quantity'] ?? 1));
        $row = $id ? (self::forProducts([$id], self::SURFACE_CATALOG)[$id] ?? null) : null;
        if (!$row) {
            return null;
        }

        return self::compute($row, $qty, self::SURFACE_CATALOG, self::extendedPurchase(), null, self::notSellableCategories());
    }

    private static function normalizeDate($date)
    {
        $date = substr(trim((string) $date), 0, 10);

        return ($date === '' || $date < '1000-01-01') ? null : $date;
    }

    private static function addDays($date, $days)
    {
        return date('Y-m-d', strtotime($date . ' +' . (int) $days . ' days'));
    }
}
