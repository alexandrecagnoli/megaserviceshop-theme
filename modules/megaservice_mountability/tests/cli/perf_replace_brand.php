<?php
/**
 * Mesure d'un « Remplacer tout » à pleine taille, sur une COPIE jetable de la
 * table (ps_ms_mperf*), créée puis supprimée. La vraie table n'est que lue.
 *
 *   php modules/megaservice_mountability/tests/cli/perf_replace_brand.php [KTM|HQV|GASGAS]
 */
if (PHP_SAPI !== 'cli') {
    header('HTTP/1.1 403 Forbidden');
    exit;
}
require dirname(__DIR__, 4) . '/config/config.inc.php';
require_once dirname(__DIR__, 2) . '/megaservice_mountability.php';

$brand = isset($argv[1]) ? strtoupper($argv[1]) : 'KTM';
$db    = Db::getInstance();
$real  = MsMountabilitySchema::tables();
$t     = MsMountabilitySchema::tables('mperf');
$dir   = _PS_ROOT_DIR_ . '/var/ms_mountability_perf';
$cols  = '`id_ms_mountability`,`reference`,`id_moto_constructeur`,`marque`,`date_add`,`source`,`id_lot`';
$tm    = static function ($t0) { return sprintf('%.1f s', microtime(true) - $t0); };
$sum   = static function ($where) use ($db, $t) {
    return $db->getValue('SELECT CONCAT(COUNT(*), ":", BIT_XOR(CRC32(CONCAT_WS("|", `reference`, `id_moto_constructeur`, `marque`, `source`)))) FROM `' . $t['live'] . '` WHERE ' . $where);
};

foreach ($t as $x) {
    MsMountabilitySchema::exec($db, 'DROP TABLE IF EXISTS `' . $x . '`');
}
MsMountabilitySchema::ensure($db, $t);
$t0 = microtime(true);
MsMountabilitySchema::exec($db, 'INSERT INTO `' . $t['live'] . '` (' . $cols . ') SELECT ' . $cols . ' FROM `' . $real['live'] . '`');
echo 'copie de la table : ', $db->getValue('SELECT COUNT(*) FROM `' . $t['live'] . '`'), ' lignes en ', $tm($t0), "\n";

$svc = new MsMountabilityLots($db, $t, $dir);
@mkdir($dir, 0750, true);
$file = $dir . '/montabilite_' . strtolower($brand) . '_perf.csv';
$fh = fopen($file, 'wb');
fwrite($fh, "reference;id_moto;marque\n");
$t0 = microtime(true);
$n = $svc->streamRows('m.`marque` = "' . pSQL($brand) . '"', static function ($r) use ($fh) {
    fwrite($fh, $r['reference'] . ';' . $r['id_moto_constructeur'] . ';' . $r['marque'] . "\n");
});
fclose($fh);
printf("export %s : %d lignes, %.1f Mo en %s\n", $brand, $n, filesize($file) / 1048576, $tm($t0));

$other = $sum('`marque` <> "' . pSQL($brand) . '"');
$mine  = $sum('`marque` = "' . pSQL($brand) . '"');

$t0 = microtime(true);
$c = $svc->create($file, basename($file), 'replace_brand', $brand, false, ['id' => 0, 'name' => 'perf CLI'], false);
$calls = 0;
do {
    $r = $svc->loadChunk($c['id_lot']);
    ++$calls;
} while (!$r['done']);
echo 'chargement en préparation : ', $calls, ' appels, ', $tm($t0), "\n";

$t0 = microtime(true);
$sim = $svc->simulate($c['id_lot']);
printf("simulation : %s — ajout %d, suppression %d, inchangées %d\n", $tm($t0), $sim['added_net'], $sim['deleted_net'], $sim['unchanged']);

$a = $svc->apply($c['id_lot']);
printf("application (sauvegarde + transaction) : %s s, ok=%s %s\n", $a['seconds'], $a['ok'] ? 'oui' : 'non', $a['error']);
$lot = $svc->getLot($c['id_lot']);
printf("sauvegarde : %d lignes, %.1f Mo\n", $lot['backup_rows'], is_file($dir . '/backups/' . $lot['backup_file']) ? filesize($dir . '/backups/' . $lot['backup_file']) / 1048576 : 0);
echo 'autres marques inchangées : ', $sum('`marque` <> "' . pSQL($brand) . '"') === $other ? 'oui' : 'NON', "\n";
echo $brand, ' identique (paires, marque, source) : ', $sum('`marque` = "' . pSQL($brand) . '"') === $mine ? 'oui' : 'NON', "\n";

$t0 = microtime(true);
$r = $svc->restore($c['id_lot'], ['id' => 0, 'name' => 'perf CLI']);
echo 'restauration : ', $r['ok'] ? 'ok' : 'échec ' . $r['error'], ' en ', $tm($t0), "\n";

foreach ($t as $x) {
    MsMountabilitySchema::exec($db, 'DROP TABLE IF EXISTS `' . $x . '`');
}
exec('rm -rf ' . escapeshellarg($dir));
echo "tables et fichiers de mesure supprimés\n";
