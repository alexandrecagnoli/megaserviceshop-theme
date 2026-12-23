<?php
/**
 * Migration de la montabilité vers la v1.1.0 (lots d'import, source, historique).
 *
 *   php modules/megaservice_mountability/scripts/migrate_1_1_0.php            # simulation
 *   php modules/megaservice_mountability/scripts/migrate_1_1_0.php --apply    # application
 *
 * 1. Schéma : colonnes `source` (DEFAULT outil_export) et `id_lot` + index sur
 *    ms_mountability ; tables ms_mountability_lot et ms_mountability_staging.
 * 2. Reprise : un lot « reprise de l'existant » par (marque, date_add) des
 *    lignes sans lot ; source outil_export pour tout (Alex, 18/12/2026 :
 *    toute la montabilité vient de l'outil d'export).
 * Idempotent : relancé, il ne refait rien. Faire une sauvegarde de la table avant.
 */
if (PHP_SAPI !== 'cli') {
    header('HTTP/1.1 403 Forbidden');
    exit;
}

require dirname(__DIR__, 3) . '/config/config.inc.php';
require_once dirname(__DIR__) . '/megaservice_mountability.php';

$apply = in_array('--apply', $argv, true);
$db    = Db::getInstance();
$t     = MsMountabilitySchema::tables();

echo $apply ? "== APPLICATION ==\n" : "== SIMULATION (rien n'est écrit ; --apply pour appliquer) ==\n";
echo 'Lignes en base : ', $db->getValue('SELECT COUNT(*) FROM `' . bqSQL($t['live']) . '`'), "\n";
echo 'Schéma 1.1.0 déjà en place : ', MsMountabilitySchema::isReady($db, $t) ? 'oui' : 'non', "\n";

if (!$apply) {
    if (MsMountabilitySchema::columnExists($db, $t['live'], 'id_lot')) {
        foreach (MsMountabilitySchema::backfillLegacy($db, $t, true) as $g) {
            printf("  lot de reprise à créer : %s %s — %d lignes\n", $g['marque'], $g['date_add'], $g['rows']);
        }
    } else {
        foreach ($db->executeS('SELECT `marque`, `date_add`, COUNT(*) AS n FROM `' . bqSQL($t['live']) . '` GROUP BY `marque`, `date_add` ORDER BY `date_add`') ?: [] as $g) {
            printf("  lot de reprise à créer : %s %s — %d lignes (source outil_export)\n", $g['marque'], $g['date_add'], $g['n']);
        }
    }
    exit(0);
}

$t0 = microtime(true);
foreach (MsMountabilitySchema::ensure($db, $t) as $a) {
    echo '  schéma : ', $a, "\n";
}
printf("  schéma en %.1f s\n", microtime(true) - $t0);

$t1 = microtime(true);
foreach (MsMountabilitySchema::backfillLegacy($db, $t, false) as $g) {
    printf("  lot #%d : %s %s — %d lignes\n", $g['id_lot'], $g['marque'], $g['date_add'], $g['rows']);
}
printf("  reprise en %.1f s\n", microtime(true) - $t1);

Module::upgradeModuleVersion('megaservice_mountability', '1.1.0');

foreach ($db->executeS('SELECT `marque`, `source`, COUNT(*) AS n, COUNT(`id_lot`) AS avec_lot FROM `' . bqSQL($t['live']) . '` GROUP BY `marque`, `source`') ?: [] as $r) {
    printf("  contrôle : %s %s — %d lignes, %d rattachées à un lot\n", $r['marque'], $r['source'], $r['n'], $r['avec_lot']);
}
echo "OK\n";
