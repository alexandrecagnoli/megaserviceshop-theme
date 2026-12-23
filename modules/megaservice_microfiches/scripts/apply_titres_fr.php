<?php
/**
 * Applique la table de traduction des titres de planches (data/titres_fr/) aux
 * planches existantes : ps_ms_microfiche.nom_fr.
 *
 * Usage (CLI uniquement, depuis la racine PrestaShop) :
 *   php modules/megaservice_microfiches/scripts/apply_titres_fr.php                 simulation (défaut)
 *   php modules/megaservice_microfiches/scripts/apply_titres_fr.php --csv=avant_apres.csv
 *   php modules/megaservice_microfiches/scripts/apply_titres_fr.php --apply --expect=64570
 *   php modules/megaservice_microfiches/scripts/apply_titres_fr.php --list-backups
 *   php modules/megaservice_microfiches/scripts/apply_titres_fr.php --rollback=<suffixe> [--apply]
 *
 * Règles :
 *   - seuls les titres de statut « client » et ceux tranchés dans choix_jerome.csv
 *     sont appliqués ; « attente_jerome », « provisoire » et les titres absents de
 *     la table (dont &nbsp;) ne sont jamais touchés ;
 *   - idempotent : une planche déjà au bon titre n'est pas réécrite (2e passage = 0) ;
 *   - --expect : abandon si le nombre de planches à modifier diffère ;
 *   - sauvegarde datée (table ps_ms_microfiche_titres_bak_<date> + CSV gzip dans
 *     var/microfiches/) AVANT toute écriture ; tout se fait dans une transaction,
 *     avec contrôle du nombre de lignes touchées par titre ;
 *   - date_titre = NOW() sur les planches renommées (lastmod du sitemap) ; date_upd
 *     (date d'import affichée en BO) n'est pas modifiée ;
 *   - ajoute la colonne date_titre si elle manque (migration 008).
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
require_once __DIR__ . '/../classes/MsMicroficheTitles.php';

$opts = getopt('', ['apply', 'expect:', 'csv:', 'rollback:', 'list-backups']);
$apply  = isset($opts['apply']);
$db     = Db::getInstance();
$p      = _DB_PREFIX_;
$table  = $p . 'ms_microfiche';
$bakPfx = $p . 'ms_microfiche_titres_bak_';

function out($s = '') { fwrite(STDOUT, $s . "\n"); }
function fail($s) { fwrite(STDERR, "ERREUR : $s\n"); exit(1); }
function q($db, $sql) { if (!$db->execute($sql)) { throw new RuntimeException($db->getMsgError()); } return (int) $db->Affected_Rows(); }

// ── Sauvegardes ────────────────────────────────────────────────────────────
if (isset($opts['list-backups'])) {
    foreach ($db->executeS("SHOW TABLES LIKE '" . pSQL(str_replace('_', '\\_', $bakPfx)) . "%'") ?: [] as $r) {
        $t = reset($r);
        out(sprintf('%s  %d planches', substr($t, strlen($bakPfx)), (int) $db->getValue("SELECT COUNT(*) FROM `$t`")));
    }
    exit(0);
}

// ── Retour arrière ─────────────────────────────────────────────────────────
if (isset($opts['rollback'])) {
    $suffix = preg_replace('/[^0-9_]/', '', (string) $opts['rollback']);
    $bak    = $bakPfx . $suffix;
    if ($suffix === '' || !$db->executeS("SHOW TABLES LIKE '" . pSQL($bak) . "'")) {
        fail('sauvegarde introuvable (voir --list-backups)');
    }
    $n    = (int) $db->getValue("SELECT COUNT(*) FROM `$bak`");
    $diff = (int) $db->getValue(
        "SELECT COUNT(*) FROM `$table` m JOIN `$bak` b ON b.`id_microfiche` = m.`id_microfiche`
         WHERE NOT (m.`nom_fr` <=> b.`nom_fr`) OR NOT (m.`date_titre` <=> b.`date_titre`)"
    );
    out("Retour arrière depuis $suffix : $n planches sauvegardées, $diff à restaurer.");
    if (!$apply) {
        out('Simulation : ajouter --apply pour restaurer.');
        exit(0);
    }
    $db->execute('START TRANSACTION');
    try {
        $done = q($db, "UPDATE `$table` m JOIN `$bak` b ON b.`id_microfiche` = m.`id_microfiche`
                        SET m.`nom_fr` = b.`nom_fr`, m.`date_titre` = b.`date_titre`
                        WHERE NOT (m.`nom_fr` <=> b.`nom_fr`) OR NOT (m.`date_titre` <=> b.`date_titre`)");
        if ($done !== $diff) {
            throw new RuntimeException("$done lignes restaurées pour $diff attendues");
        }
        $db->execute('COMMIT');
    } catch (Exception $e) {
        $db->execute('ROLLBACK');
        fail('retour arrière annulé, rien modifié : ' . $e->getMessage());
    }
    Tools::clearSmartyCache();
    out("Restauré : $done planches. Caches vidés.");
    exit(0);
}

// ── Plan ───────────────────────────────────────────────────────────────────
$titles = MsMicroficheTitles::instance();
$hasDateTitre = (bool) $db->executeS("SHOW COLUMNS FROM `$table` LIKE 'date_titre'");
$plan = [];
$total = 0;
foreach ($db->executeS("SELECT `nom_constructeur` AS en, COUNT(*) AS n FROM `$table` GROUP BY BINARY `nom_constructeur`") ?: [] as $r) {
    $target = $titles->toApply((string) $r['en']);
    if ($target === null) {
        continue;
    }
    $where = "BINARY `nom_constructeur` = '" . pSQL($r['en']) . "' AND NOT (BINARY IFNULL(`nom_fr`, '') = BINARY '" . pSQL($target) . "')";
    $rows  = $db->executeS("SELECT IFNULL(`nom_fr`, '') AS avant, COUNT(*) AS n FROM `$table` WHERE $where GROUP BY BINARY IFNULL(`nom_fr`, '')") ?: [];
    $n = array_sum(array_column($rows, 'n'));
    if ($n === 0) {
        continue;
    }
    $plan[] = ['en' => $r['en'], 'cible' => $target, 'avant' => implode(' | ', array_column($rows, 'avant')), 'n' => (int) $n, 'where' => $where];
    $total += $n;
}
usort($plan, function ($a, $b) { return $b['n'] - $a['n']; });

out(sprintf('%s — %d titres, %d planches à modifier (sur %d).', $apply ? 'APPLICATION' : 'SIMULATION',
    count($plan), $total, (int) $db->getValue("SELECT COUNT(*) FROM `$table`")));
foreach ($plan as $x) {
    out(sprintf('  %6d  %s : « %s » → « %s »', $x['n'], $x['en'], $x['avant'], $x['cible']));
}
if (isset($opts['csv'])) {
    $fh = fopen((string) $opts['csv'], 'wb');
    fwrite($fh, "\xEF\xBB\xBF");
    fputcsv($fh, ['titre_en', 'planches', 'nom_fr_avant', 'nom_fr_apres', 'slug_avant', 'slug_apres'], ';');
    foreach ($plan as $x) {
        fputcsv($fh, [$x['en'], $x['n'], $x['avant'], $x['cible'], Tools::str2url($x['avant']), Tools::str2url($x['cible'])], ';');
    }
    fclose($fh);
    out('Avant/après écrit : ' . $opts['csv']);
}
if (isset($opts['expect']) && (int) $opts['expect'] !== $total) {
    fail(sprintf('%d planches à modifier, %d attendues (--expect) : rien n\'est fait.', $total, (int) $opts['expect']));
}
if (!$apply || $total === 0) {
    out($total === 0 ? 'Rien à faire.' : 'Simulation : ajouter --apply (et --expect=N) pour appliquer.');
    exit(0);
}

// ── Schéma (migration 008) ────────────────────────────────────────────────
if (!$hasDateTitre) {
    q($db, "ALTER TABLE `$table` ADD COLUMN `date_titre` DATETIME NULL DEFAULT NULL AFTER `date_upd`");
    out('Colonne date_titre ajoutée (migration 008).');
}

// ── Sauvegarde datée ──────────────────────────────────────────────────────
$suffix = date('Ymd_His');
$bak    = $bakPfx . $suffix;
$scope  = implode(' OR ', array_map(function ($x) { return '(' . $x['where'] . ')'; }, $plan));
q($db, "CREATE TABLE `$bak` (PRIMARY KEY (`id_microfiche`)) ENGINE=InnoDB
        SELECT `id_microfiche`, `nom_constructeur`, `nom_fr`, `date_titre` FROM `$table` WHERE $scope");
$saved = (int) $db->getValue("SELECT COUNT(*) FROM `$bak`");
if ($saved !== $total) {
    fail("sauvegarde incomplète ($saved / $total) : rien n'est fait. Table $bak à supprimer.");
}
$dir = _PS_ROOT_DIR_ . '/var/microfiches';
if (!is_dir($dir)) {
    mkdir($dir, 0750, true);
}
$gz = $dir . "/titres_fr_avant_$suffix.csv.gz";
$fh = gzopen($gz, 'wb9');
gzwrite($fh, "id_microfiche;nom_constructeur;nom_fr;date_titre\n");
foreach ($db->executeS("SELECT * FROM `$bak` ORDER BY `id_microfiche`") ?: [] as $r) {
    gzwrite($fh, implode(';', array_map(function ($v) { return '"' . str_replace('"', '""', (string) $v) . '"'; }, $r)) . "\n");
}
gzclose($fh);
out("Sauvegarde : table $bak ($saved planches) + var/microfiches/" . basename($gz));

// ── Application, une transaction, contrôle par titre ──────────────────────
$db->execute('START TRANSACTION');
try {
    $done = 0;
    foreach ($plan as $x) {
        $n = q($db, "UPDATE `$table` SET `nom_fr` = '" . pSQL($x['cible']) . "', `date_titre` = NOW() WHERE " . $x['where']);
        if ($n !== $x['n']) {
            throw new RuntimeException(sprintf('%s : %d planches touchées pour %d prévues', $x['en'], $n, $x['n']));
        }
        $done += $n;
    }
    if ($done !== $total) {
        throw new RuntimeException("$done planches touchées pour $total prévues");
    }
    $db->execute('COMMIT');
} catch (Exception $e) {
    $db->execute('ROLLBACK');
    fail('transaction annulée, rien modifié : ' . $e->getMessage() . " (sauvegarde $suffix inutilisée)");
}
Tools::clearSmartyCache();
out("Appliqué : $done planches. Caches vidés.");
out("Retour arrière : php modules/megaservice_microfiches/scripts/apply_titres_fr.php --rollback=$suffix --apply");
