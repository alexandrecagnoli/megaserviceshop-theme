<?php
/**
 * v1.1.0 : lots d'import, colonnes source / id_lot, historique.
 * Même code que scripts/migrate_1_1_0.php (à préférer sur une grosse table :
 * la reprise met à jour toutes les lignes par tranches de 100 000).
 */
if (!defined('_PS_VERSION_')) {
    exit;
}

function upgrade_module_1_1_0($module)
{
    $db = Db::getInstance();
    $t  = MsMountabilitySchema::tables();
    MsMountabilitySchema::ensure($db, $t);
    MsMountabilitySchema::backfillLegacy($db, $t, false);

    return true;
}
