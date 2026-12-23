<?php
/**
 * Tests de la règle de disponibilité commune (MsAvailabilityRule::compute,
 * microficheAction, microficheMaxQty) — cas a à l du lot « achat depuis les
 * microfiches ». Classe pure : aucun accès base, aucun PrestaShop.
 *
 * Usage : php modules/megaservice_availability/tests/cli/test_rule.php
 */
require_once __DIR__ . '/../../classes/MsAvailabilityRule.php';

$pass = 0; $fail = 0;
function check($label, $actual, $expected)
{
    global $pass, $fail;
    if ($actual === $expected) { $pass++; return; }
    $fail++;
    printf("  [FAIL] %s\n         attendu = %s\n         obtenu  = %s\n", $label, var_export($expected, true), var_export($actual, true));
}

const TODAY = '2026-12-24';
const MF = MsAvailabilityRule::SURFACE_MICROFICHE;
const CAT = MsAvailabilityRule::SURFACE_CATALOG;

function rule(array $d, $qty = 1, $surface = CAT, $extended = true)
{
    $d += ['active' => 1, 'store_qty' => 0, 'available_for_order' => 1, 'available_date' => '0000-00-00', 'show_price' => 1, 'id_category_default' => 2];

    return MsAvailabilityRule::compute($d, $qty, $surface, $extended, TODAY, [815]);
}

// a. Stock magasin > 0 : disponible immédiatement, prioritaire sur tout.
$a = rule(['store_qty' => 3]);
check('a. état', $a['state'], 'immediate');
check('a. commandable', $a['orderable'], true);
check('a. prioritaire sur une date constructeur future', rule(['store_qty' => 3, 'available_date' => '2027-02-08'])['state'], 'immediate');
check('a. planche, interrupteur coupé : commandable quand même', rule(['store_qty' => 3], 1, MF, false)['orderable'], true);
check('a. planche, interrupteur coupé : quantité bornée au stock', MsAvailabilityRule::microficheMaxQty(rule(['store_qty' => 3], 1, MF, false), false), 3);
check('a. stock magasin mais available_for_order=0 : affiché en stock, pas de bouton (point G8)', [rule(['store_qty' => 2, 'available_for_order' => 0])['state'], rule(['store_qty' => 2, 'available_for_order' => 0])['orderable']], ['immediate', false]);

// b. Stock constructeur, sans date.
$b = rule([]);
check('b. état', $b['state'], 'on_order');
check('b. fiche : commandable (comme avant)', rule([], 1, CAT, false)['orderable'], true);
check('b. planche, interrupteur activé : commandable', rule([], 1, MF, true)['orderable'], true);
check('b. planche, interrupteur coupé : non commandable (comportement d\'avant)', rule([], 1, MF, false)['orderable'], false);
check('b. date passée = sans date', rule(['available_date' => '2026-11-02'])['state'], 'on_order');
check('b. date fantaisiste 1990 = sans date', rule(['available_date' => '1990-10-15'])['state'], 'on_order');
check('b. date du jour = plus une précommande', rule(['available_date' => TODAY])['state'], 'on_order');
check('b. quantité max depuis une planche', MsAvailabilityRule::microficheMaxQty($b, true), 10);

// c. Précommande : date constructeur connue, pas de stock.
$c = rule(['available_date' => '2027-02-08']);
check('c. état', $c['state'], 'preorder');
check('c. date + 5 jours', $c['date_from'], '2027-02-13');
check('c. date + 7 jours', $c['date_to'], '2027-02-15');
check('c. interrupteur activé : commandable (fiche)', $c['orderable'], true);
check('c. interrupteur activé : commandable (planche)', rule(['available_date' => '2027-02-08'], 1, MF, true)['orderable'], true);
check('c. interrupteur coupé : bloquée comme avant (§13)', rule(['available_date' => '2027-02-08'], 1, CAT, false)['orderable'], false);
check('c. passage de mois/année', rule(['available_date' => '2026-12-29'])['date_to'], '2027-01-05');

// d. Ni stock ni date.
$d = rule(['available_for_order' => 0, 'show_price' => 0]);
check('d. état', $d['state'], 'unavailable');
check('d. non commandable', $d['orderable'], false);
check('d. prix masqué (comme la fiche)', $d['show_price'], false);
check('d. aucun délai', [$d['date_from'], $d['date_to']], [null, null]);
check('d. avec une date future (0 produit aujourd\'hui) : indisponible, date gardée', [rule(['available_for_order' => 0, 'available_date' => '2027-03-01'])['state'], rule(['available_for_order' => 0, 'available_date' => '2027-03-01'])['date']], ['unavailable', '2027-03-01']);

// e. Référence absente du fichier constructeur : pas de produit → géré par la planche
//    (état « Non disponible », pas de prix, pas de bouton) ; rien à calculer ici.
check('e. sans produit : aucune action', MsAvailabilityRule::microficheAction(['orderable' => false], null, 0, false), 'none');

// f. Références remplacées : hors lot (décision du 24/12) — aucune règle ici.

// g. Extension logicielle / non vendue en ligne (catégorie 815).
$g = rule(['id_category_default' => 815]);
check('g. état', $g['state'], 'not_sellable');
check('g. motif', $g['reason'], 'offline');
check('g. non commandable même si l\'import l\'a mise commandable', $g['orderable'], false);
check('g. prix visible (décision du 19/11)', $g['show_price'], true);
check('g. même avec du stock magasin', rule(['id_category_default' => 815, 'store_qty' => 5])['orderable'], false);

// h. Produit désactivé.
$h = rule(['active' => 0, 'store_qty' => 4]);
check('h. état', $h['state'], 'not_sellable');
check('h. motif', $h['reason'], 'inactive');
check('h. ni prix ni bouton', [$h['show_price'], $h['orderable']], [false, false]);

// i. Pièce plusieurs fois sur une planche / sur plusieurs planches : un seul
//    calcul par produit (forProducts dédoublonne) — testé en base (test_rule_db.php).

// j. Déclinaisons.
check('j. produit simple : ajout direct', MsAvailabilityRule::microficheAction($b, 12.5, 0, false), 'add');
check('j. une déclinaison neutre (artefact d\'import) : ajout direct', MsAvailabilityRule::microficheAction($b, 12.5, 1, true), 'add');
check('j. une déclinaison NON neutre : choisir sur la fiche', MsAvailabilityRule::microficheAction($b, 12.5, 1, false), 'choose');
check('j. plusieurs déclinaisons : choisir sur la fiche', MsAvailabilityRule::microficheAction($b, 12.5, 3, false), 'choose');
check('j. plusieurs déclinaisons non commandables : rien', MsAvailabilityRule::microficheAction($d, 12.5, 3, false), 'none');

// k. Quantité demandée supérieure au stock magasin.
$k = rule(['store_qty' => 1], 3);
check('k. reliquat sur commande', $k['state'], 'on_order');
check('k. part immédiate signalée', $k['partial_immediate'], 1);
check('k. commandable', $k['orderable'], true);
$k2 = rule(['store_qty' => 1, 'available_date' => '2027-01-20'], 3);
check('k. reliquat en précommande', [$k2['state'], $k2['date_from']], ['preorder', '2027-01-25']);
$k3 = rule(['store_qty' => 1, 'available_for_order' => 0], 3);
check('k. sans stock constructeur : indisponible au-delà du stock', [$k3['state'], $k3['orderable']], ['unavailable', false]);
check('k. quantité = stock : immédiat', rule(['store_qty' => 3], 3)['state'], 'immediate');

// l. Prix absent ou nul.
check('l. prix nul : pas de bouton', MsAvailabilityRule::microficheAction($b, 0.0, 0, false), 'none');
check('l. prix masqué : pas de bouton', MsAvailabilityRule::microficheAction($b, null, 0, false), 'none');

printf("%d/%d OK\n", $pass, $pass + $fail);
exit($fail ? 1 : 0);
