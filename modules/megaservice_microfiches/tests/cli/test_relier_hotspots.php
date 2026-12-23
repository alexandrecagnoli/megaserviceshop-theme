<?php
/**
 * Test de HotspotProductMatcher::linkOrphans() sur la vraie base, DANS UNE
 * TRANSACTION ANNULÉE à la fin : rien n'est conservé.
 * Usage (racine PrestaShop) : php modules/megaservice_microfiches/tests/cli/test_relier_hotspots.php
 */
if (PHP_SAPI !== 'cli') {
    exit(1);
}
$root = dirname(__DIR__, 4);
chdir($root);
require $root . '/config/config.inc.php';
require_once __DIR__ . '/../../classes/HotspotProductMatcher.php';

$pass = 0; $fail = 0;
function check($label, $actual, $expected)
{
    global $pass, $fail;
    if ($actual === $expected) { $pass++; return; }
    $fail++;
    printf("  [FAIL] %s\n         attendu = %s\n         obtenu  = %s\n", $label, var_export($expected, true), var_export($actual, true));
}

$db = Db::getInstance();
$h  = _DB_PREFIX_ . 'ms_microfiche_hotspot';

// 3 hotspots liés à un produit actif, dans une petite plage d'id
$rows = $db->executeS("SELECT x.id_hotspot, x.id_product FROM `$h` x JOIN `" . _DB_PREFIX_ . "product` p ON p.id_product = x.id_product AND p.active = 1 AND p.reference = x.article_ref ORDER BY x.id_hotspot LIMIT 3");
if (count($rows) < 3) { echo "Pas assez de hotspots liés pour tester\n"; exit(1); }
$ids = array_map('intval', array_column($rows, 'id_hotspot'));
$from = min($ids); $to = max($ids);
$get = fn($id) => $db->getValue("SELECT id_product FROM `$h` WHERE id_hotspot = $id");

$db->execute('START TRANSACTION');
try {
    // Un lien « manuel » vers un autre produit (fictif 999999999) ne doit pas bouger
    // (le hotspot qui suit la plage, qu'on y inclut).
    $manual = (int) $db->getValue("SELECT MIN(id_hotspot) FROM `$h` WHERE id_hotspot > $to");
    $to = $manual;
    $db->execute("UPDATE `$h` SET id_product = 999999999 WHERE id_hotspot = $manual");
    $db->execute("UPDATE `$h` SET id_product = NULL WHERE id_hotspot IN (" . implode(',', $ids) . ')');

    $dry = HotspotProductMatcher::linkOrphans(true, $from, $to);
    check('simulation : 3 orphelins reliables comptés (au moins)', $dry['lignes'] >= 3, true);
    check('simulation : rien écrit', $get($ids[0]), null);

    $res = HotspotProductMatcher::linkOrphans(false, $from, $to, 2); // petites tranches
    check('écriture : même nombre que la simulation', $res['lignes'], $dry['lignes']);
    foreach ($rows as $r) {
        check('hotspot ' . $r['id_hotspot'] . ' relié au même produit', (int) $get((int) $r['id_hotspot']), (int) $r['id_product']);
    }
    check('lien existant non modifié', (int) $get($manual), 999999999);
    check('second passage : 0', HotspotProductMatcher::linkOrphans(false, $from, $to)['lignes'], 0);
} finally {
    $db->execute('ROLLBACK');
}
check('annulé : hotspot de nouveau dans son état d\'origine', (int) $get($ids[0]), (int) $rows[0]['id_product']);

printf("%d/%d OK\n", $pass, $pass + $fail);
exit($fail ? 1 : 0);
