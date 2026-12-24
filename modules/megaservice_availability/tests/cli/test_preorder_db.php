<?php
/**
 * Précommande : preuve cas par cas sur des pièces RÉELLES de la préprod, dans une
 * transaction ANNULÉE à la fin (aucune date, aucun stock, aucun panier conservé).
 *
 *   P. une pièce de précommande par marque : date en base, fourchette d+5 / d+7
 *   1. date = aujourd'hui            → stock constructeur (pas précommande)
 *   2. date passée + stock constr.   → stock constructeur, date ignorée
 *   3. date passée, sans stock       → indisponible, pas de « retour prévu »
 *   4. date future + stock magasin   → en stock (48 h) ; qté > stock → précommande + reliquat
 *   5. date future sur une déclinaison
 *   6. panier mixte magasin + constructeur + précommande, un délai par ligne
 *
 * Usage (racine PrestaShop) : php modules/megaservice_availability/tests/cli/test_preorder_db.php
 */
if (PHP_SAPI !== 'cli') {
    exit(1);
}
$root = dirname(__DIR__, 4);
chdir($root);
require $root . '/config/config.inc.php';
require_once __DIR__ . '/../../classes/MsAvailabilityRule.php';

$pass = 0; $fail = 0;
function check($label, $actual, $expected)
{
    global $pass, $fail;
    if ($actual === $expected) { $pass++; printf("  ok   %s\n", $label); return; }
    $fail++;
    printf("  FAIL %s\n       attendu = %s\n       obtenu  = %s\n", $label, var_export($expected, true), var_export($actual, true));
}
function plus($d, $n) { return date('Y-m-d', strtotime("$d +$n days")); }

$db  = Db::getInstance();
$p   = _DB_PREFIX_;
$ctx = Context::getContext();
$ctx->shop = new Shop(1);
$ctx->currency = new Currency((int) Configuration::get('PS_CURRENCY_DEFAULT'));
$ctx->language = new Language((int) Configuration::get('PS_LANG_DEFAULT'));
$ctx->customer = new Customer();
$today = date('Y-m-d');
$M = MsAvailabilityRule::SURFACE_MICROFICHE;

// P : une pièce de précommande par marque (marque de la moto de la planche).
$pre = [];
foreach (['GASGAS', 'KTM', 'HQV'] as $brand) {
    $not = $pre ? 'AND ps.id_product NOT IN (' . implode(',', array_map('intval', array_column($pre, 'id_product'))) . ')' : '';
    $row = $db->getRow("SELECT ps.id_product, p.reference, ps.available_date, h.id_microfiche
        FROM {$p}product_shop ps JOIN {$p}product p ON p.id_product = ps.id_product
        JOIN {$p}ms_microfiche_hotspot h ON h.id_product = ps.id_product
        JOIN {$p}ms_microfiche mf ON mf.id_microfiche = h.id_microfiche AND mf.active = 1
        JOIN {$p}ms_moto mo ON mo.id_moto = mf.id_moto AND mo.marque = '$brand'
        WHERE ps.id_shop = 1 AND ps.active = 1 AND ps.available_for_order = 1 AND ps.available_date > '$today'
          AND IFNULL(ps.cache_default_attribute, 0) = 0 $not
        ORDER BY (ps.id_product = 103005) DESC, ps.available_date, h.id_microfiche");
    if (!$row) { fwrite(STDERR, "Aucune pièce de précommande $brand : arrêt.\n"); exit(2); }
    $pre[$brand] = $row;
}
// 2 : date passée + stock constructeur (réel)
$id2 = (int) $db->getValue("SELECT ps.id_product FROM {$p}product_shop ps JOIN {$p}ms_microfiche_hotspot h ON h.id_product = ps.id_product
    WHERE ps.id_shop = 1 AND ps.active = 1 AND ps.available_for_order = 1 AND ps.available_date > '2000-01-01' AND ps.available_date < '$today'
      AND IFNULL(ps.cache_default_attribute, 0) = 0 AND ps.id_category_default <> 815 ORDER BY ps.id_product");
// 5 : un produit à déclinaison(s)
$id5 = 129169;
$ipa5 = (int) $db->getValue("SELECT id_product_attribute FROM {$p}product_attribute WHERE id_product = $id5 ORDER BY default_on DESC");
// 6 : une pièce en stock constructeur sans date
$id6 = (int) $db->getValue("SELECT ps.id_product FROM {$p}product_shop ps JOIN {$p}ms_microfiche_hotspot h ON h.id_product = ps.id_product
    WHERE h.id_microfiche = 124 AND ps.active = 1 AND ps.available_for_order = 1 AND ps.available_date < '1000-01-01'
      AND IFNULL(ps.cache_default_attribute, 0) = 0 ORDER BY ps.id_product");
if (!$id2 || !$ipa5 || !$id6) { fwrite(STDERR, "Pièce de test introuvable : arrêt.\n"); exit(2); }

$ids = array_merge(array_map('intval', array_column($pre, 'id_product')), [$id2]);
$r = MsAvailabilityRule::forProducts($ids, $M);

echo "P. Une pièce de précommande par marque\n";
foreach ($pre as $brand => $x) {
    $id = (int) $x['id_product']; $a = $r[$id]['availability'];
    printf("  %-6s #%d %s — planche %d — date en base %s → affiché %s / %s\n", $brand, $id, $x['reference'], $x['id_microfiche'], $x['available_date'], $a['date_from'], $a['date_to']);
    check("$brand précommande", $a['state'], 'preorder');
    check("$brand fourchette = d+5 / d+7", [$a['date_from'], $a['date_to']], [plus($x['available_date'], 5), plus($x['available_date'], 7)]);
}

echo "2. Date passée + stock constructeur (réel)\n";
$a2 = $r[$id2]['availability'];
printf("  #%d date en base %s\n", $id2, $db->getValue("SELECT available_date FROM {$p}product_shop WHERE id_product = $id2 AND id_shop = 1"));
check('stock constructeur, date passée non affichée', [$a2['state'], $a2['date']], ['on_order', null]);

$cartId = 0;
$db->execute('START TRANSACTION');
try {
    $k = (int) $pre['KTM']['id_product'];
    $cart = new Cart();
    $cart->id_currency = $ctx->currency->id; $cart->id_lang = $ctx->language->id; $cart->id_shop = 1;
    $cart->add(); $ctx->cart = $cart; $cartId = (int) $cart->id;

    echo "1. Date = aujourd'hui (simulée sur #$k)\n";
    $db->execute("UPDATE {$p}product_shop SET available_date = '$today' WHERE id_product = $k AND id_shop = 1");
    $a = MsAvailabilityRule::forProducts([$k], $M)[$k]['availability'];
    check("date = aujourd'hui : stock constructeur, pas précommande", [$a['state'], $a['date_from']], ['on_order', null]);
    $db->execute("UPDATE {$p}product_shop SET available_date = '" . pSQL($pre['KTM']['available_date']) . "' WHERE id_product = $k AND id_shop = 1");

    echo "3. Date passée sans stock constructeur (simulée sur #$id2 : available_for_order = 0)\n";
    $db->execute("UPDATE {$p}product_shop SET available_for_order = 0 WHERE id_product = $id2 AND id_shop = 1");
    $a = MsAvailabilityRule::forProducts([$id2], $M)[$id2]['availability'];
    check('indisponible, pas de bouton, pas de date de retour', [$a['state'], $a['orderable'], $a['date']], ['unavailable', false, null]);

    echo "4. Date future + stock magasin 2 (simulé sur #$k)\n";
    $db->execute("UPDATE {$p}stock_available SET quantity = 2, physical_quantity = 2 WHERE id_product = $k AND id_product_attribute = 0");
    $a = MsAvailabilityRule::forProducts([$k], $M)[$k]['availability'];
    check('le magasin prime : en stock (48 h)', $a['state'], 'immediate');
    $q3 = MsAvailabilityRule::compute(['active' => 1, 'store_qty' => 2, 'available_for_order' => 1, 'available_date' => $pre['KTM']['available_date']], 3, $M, true);
    check('quantité 3 > stock 2 : précommande avec reliquat, dont 2 immédiats', [$q3['state'], $q3['partial_immediate']], ['preorder', 2]);

    echo "5. Date future sur une déclinaison (#$id5, déclinaison $ipa5)\n";
    $d5 = plus($today, 40);
    $db->execute("UPDATE {$p}product_attribute_shop SET available_date = '$d5' WHERE id_product_attribute = $ipa5 AND id_shop = 1");
    $db->execute("UPDATE {$p}product_attribute SET available_date = '$d5' WHERE id_product_attribute = $ipa5");
    $pres = Product::getProductProperties($ctx->language->id, ['id_product' => $id5, 'id_product_attribute' => $ipa5] + $db->getRow("SELECT p.*, ps.*, pl.name, pl.link_rewrite FROM {$p}product p JOIN {$p}product_shop ps ON ps.id_product = p.id_product AND ps.id_shop = 1 JOIN {$p}product_lang pl ON pl.id_product = p.id_product AND pl.id_shop = 1 AND pl.id_lang = " . (int) $ctx->language->id . " WHERE p.id_product = $id5"));
    $a = MsAvailabilityRule::forPresentedProduct($pres);
    printf("  fiche (produit présenté) : available_date = %s → %s\n", $pres['available_date'] ?? '?', $a['state']);
    check('fiche : date de la déclinaison prise en compte (précommande)', $a['state'], 'preorder');
    $a = MsAvailabilityRule::forProducts([$id5], $M)[$id5]['availability'];
    printf("  planche (requête groupée) : %s\n", $a['state']);
    check('planche : date de la déclinaison neutre prise en compte', $a['state'], 'preorder');

    echo "6. Panier mixte : magasin (#$k simulé, qté 1) + constructeur (#$id6) + précommande (#" . (int) $pre['GASGAS']['id_product'] . ")\n";
    $cart->updateQty(1, $k); $cart->updateQty(2, $id6); $cart->updateQty(1, (int) $pre['GASGAS']['id_product']);
    $lines = [];
    foreach ($cart->getProducts(true) as $line) {
        $line['cart_quantity'] = (int) $line['cart_quantity'];
        $lines[(int) $line['id_product']] = MsAvailabilityRule::forPresentedProduct($line);
    }
    check('ligne magasin : en stock (48 h)', $lines[$k]['state'] ?? null, 'immediate');
    check('ligne constructeur : 5 à 7 jours', $lines[$id6]['state'] ?? null, 'on_order');
    $g = (int) $pre['GASGAS']['id_product'];
    check('ligne précommande : fourchette d+5 / d+7', [$lines[$g]['state'] ?? null, $lines[$g]['date_from'] ?? null, $lines[$g]['date_to'] ?? null],
        ['preorder', plus($pre['GASGAS']['available_date'], 5), plus($pre['GASGAS']['available_date'], 7)]);
    check('tunnel : contrôle des quantités avant paiement', $cart->checkQuantities(), true);
} finally {
    $db->execute('ROLLBACK');
}
echo "Retour à l'état initial\n";
check('date KTM inchangée', $db->getValue("SELECT available_date FROM {$p}product_shop WHERE id_product = $k AND id_shop = 1"), $pre['KTM']['available_date']);
check('stock KTM revenu à 0', (int) $db->getValue("SELECT quantity FROM {$p}stock_available WHERE id_product = $k AND id_product_attribute = 0"), 0);
check("#$id2 de nouveau commandable", (int) $db->getValue("SELECT available_for_order FROM {$p}product_shop WHERE id_product = $id2 AND id_shop = 1"), 1);
check('déclinaison sans date', (string) $db->getValue("SELECT IFNULL(available_date, '') FROM {$p}product_attribute_shop WHERE id_product_attribute = $ipa5 AND id_shop = 1") < '1000-01-01', true);
check('panier de test supprimé', (int) $db->getValue("SELECT COUNT(*) FROM {$p}cart WHERE id_cart = $cartId"), 0);

printf("%d/%d OK\n", $pass, $pass + $fail);
exit($fail ? 1 : 0);
