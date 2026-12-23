<?php
/**
 * Relie les pièces de planches (hotspots) sans lien au produit actif de même
 * référence. NON DESTRUCTIF : aucun lien existant n'est modifié ni supprimé.
 *
 * Lancé chaque nuit par cron, après les imports produits (ba_importer), qui ne
 * déclenchent pas les hooks produit et laissent donc les liens en retard.
 *
 * Usage (CLI uniquement, depuis la racine PrestaShop) :
 *   php modules/megaservice_microfiches/scripts/relier_hotspots.php            simulation (défaut)
 *   php modules/megaservice_microfiches/scripts/relier_hotspots.php --apply    écriture
 *
 * Une seule exécution à la fois (verrou MySQL GET_LOCK). Sortie : une ligne
 * horodatée, faite pour un fichier de log.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}

$root = dirname(__DIR__, 3);
chdir($root);
if (!defined('_PS_ADMIN_DIR_')) {
    define('_PS_ADMIN_DIR_', $root);
}
require $root . '/config/config.inc.php';
require_once __DIR__ . '/../classes/HotspotProductMatcher.php';

$apply = in_array('--apply', $argv, true);
$db    = Db::getInstance();
$t0    = microtime(true);
$stamp = '[' . date('Y-m-d H:i:s') . '] relier_hotspots';

if ((int) $db->getValue("SELECT GET_LOCK('ms_relier_hotspots', 0)") !== 1) {
    fwrite(STDOUT, "$stamp : déjà en cours, abandon\n");
    exit(0);
}

try {
    $res = HotspotProductMatcher::linkOrphans(!$apply);
    $st  = HotspotProductMatcher::stats();
    fwrite(STDOUT, sprintf(
        "%s %s : %d pièces %s (%d réfs) — liées %d / %d — %.1f s\n",
        $stamp,
        $apply ? '' : '(simulation)',
        $res['lignes'],
        $apply ? 'reliées' : 'à relier',
        $res['refs'],
        $st['linked'],
        $st['total'],
        microtime(true) - $t0
    ));
} catch (Throwable $e) {
    fwrite(STDERR, "$stamp ERREUR : " . $e->getMessage() . "\n");
    exit(1);
} finally {
    $db->getValue("SELECT RELEASE_LOCK('ms_relier_hotspots')");
}
