<?php
/**
 * Cas a à l sur des pièces RÉELLES de la préprod, dans une transaction ANNULÉE
 * à la fin : aucun produit, stock ni panier n'est conservé.
 *
 * Vérifie, pour chaque cas : état calculé par la règle commune (forProducts,
 * comme la planche), action proposée sur la planche, ajout au panier
 * (Cart::updateQty, comme l'AJAX) et contrôle du tunnel (Cart::checkQuantities,
 * appelé avant le paiement).
 *
 * Usage (racine PrestaShop) : php modules/megaservice_availability/tests/cli/test_rule_db.php [--extended]
 *   --extended : simule l'interrupteur MS_ACHAT_SUR_COMMANDE activé (dans la transaction).
 */
if (PHP_SAPI !== 'cli') {
    exit(1);
}
$root = dirname(__DIR__, 4);
chdir($root);
require $root . '/config/config.inc.php';
require_once __DIR__ . '/../../classes/MsAvailabilityRule.php';

$extended = in_array('--extended', $argv, true);
$pass = 0; $fail = 0;
function check($label, $actual, $expected)
{
    global $pass, $fail;
    if ($actual === $expected) { $pass++; printf("  ok   %s\n", $label); return; }
    $fail++;
    printf("  FAIL %s\n       attendu = %s\n       obtenu  = %s\n", $label, var_export($expected, true), var_export($actual, true));
}

$db = Db::getInstance();
$p  = _DB_PREFIX_;
$ctx = Context::getContext();
$ctx->shop = new Shop(1);
$ctx->currency = new Currency((int) Configuration::get('PS_CURRENCY_DEFAULT'));
$ctx->language = new Language((int) Configuration::get('PS_LANG_DEFAULT'));
$ctx->customer = new Customer();

// Pièces de test réelles (préprod, relevées le 24/12/2026)
$ids = [
    'a' => 96704,   // 40540400 — stock magasin 1 (ajusté en BO), GASGAS #45
    'b' => 120971,  // stock constructeur — remplacé ci-dessous par une pièce de planche #124
    'c' => 103005,  // A44037001000 — date constructeur 08/02/2027, GASGAS #4
    'd' => 100857,  // 7710907122630 — indisponible, KTM #124
    'g' => 106521,  // 00010000292 — extension logicielle commandable par erreur (cat. 815)
    'j' => 129169,  // 93010222S — une déclinaison Couleur, sans référence
];
// b : une pièce en stock constructeur de la planche KTM #124
$ids['b'] = (int) $db->getValue("SELECT h.id_product FROM {$p}ms_microfiche_hotspot h JOIN {$p}product_shop ps ON ps.id_product=h.id_product AND ps.id_shop=1 JOIN {$p}stock_available sa ON sa.id_product=h.id_product AND sa.id_product_attribute=0 WHERE h.id_microfiche=124 AND ps.active=1 AND ps.available_for_order=1 AND (ps.available_date<'2026-12-25') AND sa.quantity=0 AND IFNULL(ps.cache_default_attribute,0)=0 ORDER BY h.id_product");
// h : produit à désactiver dans la transaction (une autre pièce de #124)
$ids['h'] = (int) $db->getValue("SELECT h.id_product FROM {$p}ms_microfiche_hotspot h JOIN {$p}product_shop ps ON ps.id_product=h.id_product AND ps.id_shop=1 WHERE h.id_microfiche=124 AND ps.active=1 AND ps.available_for_order=1 AND h.id_product<>{$ids['b']} ORDER BY h.id_product");
// i : pièce présente sur plusieurs planches et plusieurs fois sur une planche
$ids['i'] = (int) $db->getValue("SELECT id_product FROM {$p}ms_microfiche_hotspot WHERE id_product IS NOT NULL GROUP BY id_microfiche, id_product HAVING COUNT(*)>1 ORDER BY COUNT(*) DESC");

foreach ($ids as $k => $v) { if ($v <= 0) { fwrite(STDERR, "Pièce de test introuvable pour le cas $k : arrêt, rien n'a été écrit.\n"); exit(2); } }

$db->execute('START TRANSACTION');
try {
    // Panier de test (nécessaire aussi au calcul de prix en CLI), annulé avec la transaction.
    $cart = new Cart();
    $cart->id_currency = $ctx->currency->id;
    $cart->id_lang = $ctx->language->id;
    $cart->id_shop = 1;
    $cart->add();
    $ctx->cart = $cart;
    Configuration::set(MsAvailabilityRule::CONFIG_SWITCH, $extended ? 1 : 0); // mémoire seule
    // a : on SIMULE en plus un stock magasin de 2 sur la pièce b' (annulé à la fin)
    $db->execute("UPDATE {$p}product_shop SET active=0 WHERE id_product={$ids['h']}");
    $db->execute("UPDATE {$p}product SET active=0 WHERE id_product={$ids['h']}");
    $idSim = (int) $db->getValue("SELECT h.id_product FROM {$p}ms_microfiche_hotspot h JOIN {$p}product_shop ps ON ps.id_product=h.id_product AND ps.id_shop=1 WHERE h.id_microfiche=355 AND ps.active=1 AND ps.available_for_order=1 AND IFNULL(ps.cache_default_attribute,0)=0 ORDER BY h.id_product");
    if ($idSim <= 0) { throw new RuntimeException('Pièce #355 à simuler introuvable'); }
    $db->execute("UPDATE {$p}stock_available SET quantity=2, physical_quantity=2 WHERE id_product=$idSim AND id_product_attribute=0");

    $t = microtime(true);
    $all = array_merge(array_values($ids), [$idSim, $ids['i'], $ids['i'], 999999999]);
    $r = MsAvailabilityRule::forProducts($all, MsAvailabilityRule::SURFACE_MICROFICHE);
    printf("forProducts : %d produits demandés (doublons et inconnu compris) → %d lignes en %.1f ms\n", count($all), count($r), (microtime(true) - $t) * 1000);
    check('i. un seul calcul par produit (doublons fusionnés), inconnu ignoré (e)', count($r), count(array_unique(array_merge(array_values($ids), [$idSim]))));

    $state = function ($id) use ($r) { return $r[$id]['availability']['state'] ?? 'absent'; };
    $act = function ($id) use ($r) {
        $a = $r[$id]['availability'];
        $price = $a['show_price'] ? (float) Product::getPriceStatic($id, true) : null;

        return MsAvailabilityRule::microficheAction($a, $price, (int) $r[$id]['nb_combinations'], (int) $r[$id]['combination_neutral'] === 1);
    };

    check("a. #$idSim stock magasin simulé = 2 : en stock", $state($idSim), 'immediate');
    check("a. #{$ids['a']} stock magasin réel = 1 : en stock", $state($ids['a']), 'immediate');
    check('a. bouton sur la planche', $act($idSim), 'add');
    check("b. #{$ids['b']} stock constructeur", $state($ids['b']), 'on_order');
    check('b. bouton sur la planche = interrupteur', $act($ids['b']), $extended ? 'add' : 'none');
    check("c. #{$ids['c']} précommande", $state($ids['c']), 'preorder');
    check('c. date + 5 à 7 jours', [$r[$ids['c']]['availability']['date_from'], $r[$ids['c']]['availability']['date_to']], ['2027-02-13', '2027-02-15']);
    check('c. bouton sur la planche = interrupteur', $act($ids['c']), $extended ? 'add' : 'none');
    check("d. #{$ids['d']} indisponible", $state($ids['d']), 'unavailable');
    check('d. pas de bouton, prix masqué', [$act($ids['d']), $r[$ids['d']]['availability']['show_price']], ['none', false]);
    check("g. #{$ids['g']} extension logicielle : non vendue en ligne", $state($ids['g']), 'not_sellable');
    check('g. prix visible, pas de bouton', [$r[$ids['g']]['availability']['show_price'], $act($ids['g'])], [true, 'none']);
    check("h. #{$ids['h']} désactivé : non disponible", $state($ids['h']), 'not_sellable');
    check("j. #{$ids['j']} une déclinaison neutre", [(int) $r[$ids['j']]['nb_combinations'], (int) $r[$ids['j']]['combination_neutral']], [1, 1]);
    check('j. ajout direct (comme un produit simple) si commandable', $act($ids['j']), $extended && $r[$ids['j']]['availability']['orderable'] ? 'add' : 'none');

    // Panier et tunnel : utilise le panier de test créé en début de transaction.
    $add = function ($id, $qty) use ($cart, $r) {
        $attr = (int) ($r[$id]['cache_default_attribute'] ?? 0);
        $res = $cart->updateQty($qty, $id, $attr ?: null);

        return $res === true;
    };
    check('panier a. stock magasin', $add($idSim, 1), true);
    check('panier b. stock constructeur (natif PS)', $add($ids['b'], 2), true);
    check('panier c. précommande (natif PS accepte ; le bouton dépend de l\'interrupteur)', $add($ids['c'], 1), true);
    check('panier d. indisponible : refusé par PrestaShop', $add($ids['d'], 1), false);
    // updateQty (bas niveau) ne contrôle pas l'activation : c'est le contrôleur panier et le tunnel qui bloquent.
    $hAdded = $add($ids['h'], 1);
    check('panier j. déclinaison unique', $add($ids['j'], 1), true);
    check('panier k. quantité 5 > stock magasin 2 (reliquat sur commande)', $add($idSim, 4), true);
    $gAdded = $add($ids['g'], 1);
    printf("  info panier g. extension logicielle ajoutée par URL directe : %s (à corriger en données : available_for_order=0)\n", $gAdded ? 'OUI' : 'non');
    $lines = [];
    foreach ($cart->getProducts(true) as $line) {
        $line['cart_quantity'] = (int) $line['cart_quantity'];
        $lines[(int) $line['id_product']] = MsAvailabilityRule::forPresentedProduct($line);
    }
    check('ligne k. 5 demandés, 2 en magasin : sur commande, dont 2 immédiats', [$lines[$idSim]['state'], $lines[$idSim]['partial_immediate']], ['on_order', 2]);
    check('ligne b. délai 5 à 7 jours', $lines[$ids['b']]['state'], 'on_order');
    check('ligne c. date de précommande dans le panier', [$lines[$ids['c']]['state'], $lines[$ids['c']]['date_from']], ['preorder', '2027-02-13']);
    if ($hAdded) {
        check('tunnel h. produit désactivé dans le panier : passage au paiement bloqué', $cart->checkQuantities(), false);
        $cart->deleteProduct($ids['h']);
    }
    check('tunnel : contrôle des quantités avant paiement (panier mixte magasin + constructeur + précommande)', $cart->checkQuantities(), true);
} finally {
    $db->execute('ROLLBACK');
}
check('annulé : panier de test supprimé', (int) $db->getValue("SELECT COUNT(*) FROM {$p}cart WHERE id_cart=" . (int) $cart->id), 0);
check('annulé : stock simulé revenu à 0', (int) $db->getValue("SELECT quantity FROM {$p}stock_available WHERE id_product=$idSim AND id_product_attribute=0"), 0);
check('annulé : produit h de nouveau actif', (int) $db->getValue("SELECT active FROM {$p}product_shop WHERE id_product={$ids['h']} AND id_shop=1"), 1);

printf("%d/%d OK (interrupteur %s)\n", $pass, $pass + $fail, $extended ? 'activé' : 'coupé');
exit($fail ? 1 : 0);
