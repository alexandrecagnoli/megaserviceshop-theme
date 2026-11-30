<?php
/**
 * Appel horaire du répartiteur de ba_importer (cron).
 * ==============================================
 *
 * Le module planifie en heure de Paris et exige un appel toutes les heures : à l'heure d'un job,
 * il lance ce job ; sinon il ne fait rien (cf. TECH_DEBT.md). Ce script remplace une ligne
 * `curl …&batoken=<jeton>` : le jeton est calculé ICI, à l'exécution, par le module lui-même
 * (cookiekeymodule) — il n'est donc écrit dans aucun fichier ni dans le crontab.
 *
 * Aucun identifiant HTTP non plus : l'appel part du serveur, dont l'adresse est déjà autorisée
 * par le .htaccess du site (c'est ce qui permet l'auto-appel du module, cf. TECH_DEBT.md).
 * Si cette autorisation disparaît, l'appel reçoit 401 : le script le dit et sort en erreur.
 *
 * Usage (SSH, ou cron) :
 *   /opt/plesk/php/8.2/bin/php scripts/cli/import_dispatch.php
 *
 * Sortie : une ligne datée « code HTTP + durée ». Code de sortie 0 si HTTP 200, sinon 1.
 */

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "Ce script s'exécute en ligne de commande uniquement.\n");
    exit(1);
}

$dir = __DIR__;
$configPath = null;
for ($i = 0; $i < 15; ++$i) {
    if (is_file($dir . '/config/config.inc.php')) {
        $configPath = $dir . '/config/config.inc.php';
        break;
    }
    $parent = dirname($dir);
    if ($parent === $dir) {
        break;
    }
    $dir = $parent;
}
if (!$configPath) {
    fwrite(STDERR, "config/config.inc.php introuvable\n");
    exit(1);
}
define('_PS_ADMIN_DIR_', dirname($configPath) . '/admin');
require_once $configPath;

$module = Module::getInstanceByName('ba_importer');
if (!$module || !method_exists($module, 'cookiekeymodule')) {
    fwrite(STDERR, '[' . date('Y-m-d H:i:s') . "] ✗ module ba_importer introuvable ou inactif\n");
    exit(1);
}

$url = Context::getContext()->shop->getBaseURL(true)
    . 'index.php?controller=autoimport&fc=module&module=ba_importer&batoken=' . $module->cookiekeymodule();

$t = microtime(true);
$ch = curl_init($url);
curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_FOLLOWLOCATION => true,
    CURLOPT_TIMEOUT => 3300, // la réponse du module dure le temps d'un lot, jamais celui d'un import entier
]);
curl_exec($ch);
$code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
$err = curl_error($ch);
curl_close($ch);

echo '[' . date('Y-m-d H:i:s') . '] répartiteur ba_importer : HTTP ' . $code . ' en ' . round(microtime(true) - $t, 1) . ' s'
    . ($err ? ' — erreur curl : ' . $err : '') . ($code === 401 ? ' — 401 : adresse du serveur non autorisée par le .htaccess' : '') . "\n";
exit($code === 200 ? 0 : 1);
