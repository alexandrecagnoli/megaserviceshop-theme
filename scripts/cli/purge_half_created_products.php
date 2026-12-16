<?php
/**
 * Suppression CIBLÉE des produits « à moitié créés » par le défaut ba_importer (Insert_ID du
 * journal, cf. TECH_DEBT) et de leurs lignes écrites sous un faux id.
 * ==============================================
 *
 * Périmètre strict, passé en arguments (jamais déduit) :
 *   --ids=143467-143533      produits ps_product SANS ligne product_shop (vérifié ligne à ligne)
 *   --fake-min=2000000       seuil : un faux id est un id_product absent de ps_product ET >= seuil
 *                            (les ids du journal sont ~2,4–2,9 M ; les vrais produits < 200 000).
 *
 * Les orphelins plus anciens (id < seuil, ex. feature_product #128982, accessory) ne sont PAS touchés.
 * Avant toute suppression, TOUTES les lignes visées sont exportées en INSERT SQL rejouables dans
 * var/purge_half_created/<horodatage>.sql. Simulation par défaut ; `--apply` écrit.
 */

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "CLI uniquement.\n");
    exit(1);
}
$apply = in_array('--apply', $argv, true);
$opt = static function ($n, $d = null) use ($argv) {
    foreach ($argv as $a) {
        if (strpos($a, "--$n=") === 0) {
            return substr($a, strlen($n) + 3);
        }
    }

    return $d;
};
[$from, $to] = array_map('intval', explode('-', (string) $opt('ids', '0-0')));
$fakeMin = (int) $opt('fake-min', 2000000);
if ($from <= 0 || $to < $from || $fakeMin < 1000000) {
    fwrite(STDERR, "Usage : --ids=DEBUT-FIN --fake-min=N (N >= 1000000) [--apply]\n");
    exit(1);
}
$dir = __DIR__;
for ($i = 0; $i < 15 && !is_file($dir . '/config/config.inc.php'); ++$i) {
    $dir = dirname($dir);
}
define('_PS_ADMIN_DIR_', $dir . '/admin');
require_once $dir . '/config/config.inc.php';
$db = Db::getInstance();
$p = _DB_PREFIX_;

// 1. Produits visés : dans l'intervalle ET sans product_shop (sinon refus).
$ids = array_map('intval', array_column($db->executeS("SELECT id_product FROM {$p}product WHERE id_product BETWEEN $from AND $to") ?: [], 'id_product'));
$withShop = array_map('intval', array_column($db->executeS("SELECT DISTINCT id_product FROM {$p}product_shop WHERE id_product BETWEEN $from AND $to") ?: [], 'id_product'));
if ($withShop) {
    fwrite(STDERR, '✗ Refus : produits de l\'intervalle AVEC product_shop (valides) : ' . implode(',', $withShop) . "\n");
    exit(2);
}
// 2. Faux ids : id_product absent de ps_product et >= seuil, relevés dans product_shop.
$fake = array_map('intval', array_column($db->executeS("SELECT DISTINCT x.id_product FROM {$p}product_shop x LEFT JOIN {$p}product q ON q.id_product = x.id_product WHERE q.id_product IS NULL AND x.id_product >= $fakeMin") ?: [], 'id_product'));
$fakePa = $fake ? array_map('intval', array_column($db->executeS("SELECT id_product_attribute FROM {$p}product_attribute WHERE id_product IN (" . implode(',', $fake) . ')') ?: [], 'id_product_attribute')) : [];

$in = static fn (array $a) => $a ? implode(',', $a) : '0';
$targets = [
    ['product', 'id_product', $ids],
    ['product_shop', 'id_product', $fake],
    ['product_lang', 'id_product', $fake],
    ['category_product', 'id_product', $fake],
    ['stock_available', 'id_product', $fake],
    ['feature_product', 'id_product', $fake],
    ['product_attribute_combination', 'id_product_attribute', $fakePa],
    ['product_attribute_shop', 'id_product_attribute', $fakePa],
    ['product_attribute', 'id_product_attribute', $fakePa],
];
printf("Mode : %s · produits à moitié créés : %d (%d–%d) · faux ids : %d (%s) · déclinaisons sous faux id : %d\n",
    $apply ? 'APPLICATION' : 'simulation', count($ids), $from, $to, count($fake),
    $fake ? min($fake) . '–' . max($fake) : '-', count($fakePa));
$dumpDir = _PS_ROOT_DIR_ . '/var/purge_half_created';
@mkdir($dumpDir, 0700, true);
$dumpFile = $dumpDir . '/' . date('Y-m-d_H-i-s') . '.sql';
$sql = "-- Sauvegarde avant purge ciblée (produits $from-$to, faux ids >= $fakeMin)\n";
$total = 0;
foreach ($targets as [$t, $col, $list]) {
    $rows = $list ? ($db->executeS("SELECT * FROM {$p}$t WHERE $col IN (" . $in($list) . ')') ?: []) : [];
    printf("  %-32s %5d ligne(s)\n", $t, count($rows));
    $total += count($rows);
    foreach ($rows as $r) {
        $sql .= "INSERT INTO `{$p}$t` (`" . implode('`,`', array_keys($r)) . '`) VALUES ('
            . implode(',', array_map(static fn ($v) => $v === null ? 'NULL' : "'" . pSQL($v, true) . "'", $r)) . ");\n";
    }
}
file_put_contents($dumpFile, $sql);
echo "Sauvegarde : $dumpFile ($total lignes)\n";
if (!$apply) {
    echo "Simulation terminée. --apply pour supprimer.\n";
    exit(0);
}
foreach ($targets as [$t, $col, $list]) {
    if ($list) {
        $db->delete($t, "$col IN (" . $in($list) . ')');
    }
}
echo "Supprimé : $total lignes.\n";
