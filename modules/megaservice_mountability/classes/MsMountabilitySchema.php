<?php
/**
 * Megaservice — Schéma de la montabilité (v1.1.0).
 *
 *   ms_mountability          table vivante, lue par le site.
 *                            + `source` (outil_export | manuel_script)
 *                            + `id_lot` (lot d'import qui a posé la ligne)
 *   ms_mountability_lot      historique des lots d'import.
 *   ms_mountability_staging  table de préparation : le fichier y est chargé
 *                            et simulé sans toucher à la table vivante.
 *
 * La clé unique (reference, id_moto_constructeur) de la table vivante est
 * inchangée. Toutes les méthodes sont idempotentes et paramétrées par les noms
 * de tables, pour que les tests tournent sur des tables jetables.
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

class MsMountabilitySchema
{
    const SOURCE_TOOL   = 'outil_export';
    const SOURCE_MANUAL = 'manuel_script';

    /**
     * Noms des tables. $tag permet aux tests d'utiliser des tables jetables
     * (ex. 'mtest' → ps_ms_mtest, ps_ms_mtest_lot, ps_ms_mtest_staging).
     *
     * @return array{live:string,lot:string,staging:string}
     */
    public static function tables($tag = 'mountability')
    {
        $base = _DB_PREFIX_ . 'ms_' . $tag;

        return ['live' => $base, 'lot' => $base . '_lot', 'staging' => $base . '_staging'];
    }

    /** DDL de la table vivante (installation neuve). */
    public static function createLiveSql($table)
    {
        return 'CREATE TABLE IF NOT EXISTS `' . bqSQL($table) . '` (
            `id_ms_mountability`   INT(11) UNSIGNED NOT NULL AUTO_INCREMENT,
            `reference`            VARCHAR(64) NOT NULL,
            `id_moto_constructeur` VARCHAR(64) NOT NULL,
            `marque`               VARCHAR(16) NOT NULL,
            `date_add`             DATETIME NOT NULL,
            `source`               ENUM(\'outil_export\',\'manuel_script\') NOT NULL DEFAULT \'outil_export\',
            `id_lot`               INT(11) UNSIGNED NULL DEFAULT NULL,
            PRIMARY KEY (`id_ms_mountability`),
            UNIQUE KEY `uk_mountability` (`reference`, `id_moto_constructeur`),
            KEY `idx_moto` (`id_moto_constructeur`),
            KEY `idx_marque` (`marque`),
            KEY `idx_marque_source` (`marque`, `source`),
            KEY `idx_lot` (`id_lot`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci';
    }

    /**
     * Crée ce qui manque. Retourne la liste des actions faites (vide = déjà à jour).
     *
     * @param array{live:string,lot:string,staging:string} $t
     * @return string[]
     */
    public static function ensure(Db $db, array $t)
    {
        $done = [];

        if (!self::tableExists($db, $t['live'])) {
            self::exec($db, self::createLiveSql($t['live']));
            $done[] = 'table ' . $t['live'] . ' créée';
        }

        $add = [];
        if (!self::columnExists($db, $t['live'], 'source')) {
            $add[] = 'ADD COLUMN `source` ENUM(\'outil_export\',\'manuel_script\') NOT NULL DEFAULT \'outil_export\'';
        }
        if (!self::columnExists($db, $t['live'], 'id_lot')) {
            $add[] = 'ADD COLUMN `id_lot` INT(11) UNSIGNED NULL DEFAULT NULL';
        }
        if (!self::indexExists($db, $t['live'], 'idx_marque_source')) {
            $add[] = 'ADD KEY `idx_marque_source` (`marque`, `source`)';
        }
        if (!self::indexExists($db, $t['live'], 'idx_lot')) {
            $add[] = 'ADD KEY `idx_lot` (`id_lot`)';
        }
        if ($add) {
            // Ajout de colonnes avec DEFAULT : instantané sous MariaDB 10.3+.
            // Les index se construisent en ligne (lecture et écriture possibles).
            self::exec($db, 'ALTER TABLE `' . bqSQL($t['live']) . '` ' . implode(', ', $add));
            $done[] = 'table ' . $t['live'] . ' : ' . implode(' ; ', $add);
        }

        if (!self::tableExists($db, $t['lot'])) {
            self::exec($db, 'CREATE TABLE `' . bqSQL($t['lot']) . '` (
                `id_lot`         INT(11) UNSIGNED NOT NULL AUTO_INCREMENT,
                `mode`           VARCHAR(16) NOT NULL,
                `marque`         VARCHAR(16) NOT NULL DEFAULT \'\',
                `source`         VARCHAR(16) NOT NULL DEFAULT \'outil_export\',
                `include_manual` TINYINT(1) UNSIGNED NOT NULL DEFAULT 0,
                `filename`       VARCHAR(255) NOT NULL DEFAULT \'\',
                `tool_version`   VARCHAR(32) NOT NULL DEFAULT \'\',
                `file_size`      BIGINT UNSIGNED NOT NULL DEFAULT 0,
                `file_sha1`      CHAR(40) NOT NULL DEFAULT \'\',
                `encoding`       VARCHAR(16) NOT NULL DEFAULT \'\',
                `delimiter`      VARCHAR(4) NOT NULL DEFAULT \'\',
                `file_path`      VARCHAR(255) NOT NULL DEFAULT \'\',
                `file_offset`    BIGINT UNSIGNED NOT NULL DEFAULT 0,
                `status`         VARCHAR(16) NOT NULL,
                `id_employee`    INT(11) UNSIGNED NOT NULL DEFAULT 0,
                `employee_name`  VARCHAR(128) NOT NULL DEFAULT \'\',
                `restore_of`     INT(11) UNSIGNED NULL DEFAULT NULL,
                `stats`          LONGTEXT NULL,
                `backup_file`    VARCHAR(255) NOT NULL DEFAULT \'\',
                `backup_rows`    INT(11) UNSIGNED NOT NULL DEFAULT 0,
                `message`        TEXT NULL,
                `date_add`       DATETIME NOT NULL,
                `date_simulated` DATETIME NULL DEFAULT NULL,
                `date_applied`   DATETIME NULL DEFAULT NULL,
                `date_upd`       DATETIME NOT NULL,
                PRIMARY KEY (`id_lot`),
                KEY `idx_status` (`status`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci');
            $done[] = 'table ' . $t['lot'] . ' créée';
        }

        if (!self::tableExists($db, $t['staging'])) {
            // Même collation que la table vivante : les jointures et la
            // détection de doublons doivent comparer exactement pareil.
            self::exec($db, 'CREATE TABLE `' . bqSQL($t['staging']) . '` (
                `id_lot`               INT(11) UNSIGNED NOT NULL,
                `reference`            VARCHAR(64) NOT NULL,
                `id_moto_constructeur` VARCHAR(64) NOT NULL,
                `marque`               VARCHAR(16) NOT NULL,
                PRIMARY KEY (`id_lot`, `reference`, `id_moto_constructeur`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci');
            $done[] = 'table ' . $t['staging'] . ' créée';
        }

        return $done;
    }

    /** Le schéma 1.1.0 est-il en place ? */
    public static function isReady(Db $db, array $t)
    {
        return self::tableExists($db, $t['lot'])
            && self::tableExists($db, $t['staging'])
            && self::columnExists($db, $t['live'], 'source')
            && self::columnExists($db, $t['live'], 'id_lot');
    }

    /**
     * Reprise de l'existant : chaque groupe (marque, date_add) de lignes sans
     * lot devient un lot « reprise » (statut appliqué) et ses lignes y sont
     * rattachées. La source reste `outil_export` (valeur par défaut de la
     * colonne) : toute la montabilité vient de l'outil d'export (Alex, 18/12).
     *
     * @return array<int,array{marque:string,date_add:string,rows:int,id_lot:int}>
     */
    public static function backfillLegacy(Db $db, array $t, $dryRun = true, $chunk = 100000)
    {
        $groups = $db->executeS(
            'SELECT `marque`, `date_add`, COUNT(*) AS n,
                    MIN(`id_ms_mountability`) AS id_min, MAX(`id_ms_mountability`) AS id_max
             FROM `' . bqSQL($t['live']) . '`
             WHERE `id_lot` IS NULL
             GROUP BY `marque`, `date_add`
             ORDER BY `date_add`, `marque`'
        ) ?: [];

        $out = [];
        foreach ($groups as $g) {
            $idLot = 0;
            if (!$dryRun) {
                $stats = json_encode(['legacy' => ['rows' => (int) $g['n']]]);
                self::exec($db, 'INSERT INTO `' . bqSQL($t['lot']) . '`
                    (`mode`, `marque`, `source`, `filename`, `status`, `employee_name`, `stats`, `message`,
                     `date_add`, `date_simulated`, `date_applied`, `date_upd`)
                    VALUES ("legacy", "' . pSQL($g['marque']) . '", "outil_export",
                     "(fichier de l\'outil, nom non conservé)", "applied", "reprise de l\'existant",
                     "' . pSQL($stats) . '",
                     "Lot reconstitué à la mise en place de l\'historique : lignes chargées par l\'ancien import, avant la v1.1.0.",
                     "' . pSQL($g['date_add']) . '", "' . pSQL($g['date_add']) . '", "' . pSQL($g['date_add']) . '", NOW())');
                $idLot = (int) $db->Insert_ID();

                for ($from = (int) $g['id_min']; $from <= (int) $g['id_max']; $from += $chunk) {
                    self::exec($db, 'UPDATE `' . bqSQL($t['live']) . '` SET `id_lot` = ' . $idLot . '
                        WHERE `id_ms_mountability` BETWEEN ' . $from . ' AND ' . ($from + $chunk - 1) . '
                          AND `id_lot` IS NULL
                          AND `marque` = "' . pSQL($g['marque']) . '"
                          AND `date_add` = "' . pSQL($g['date_add']) . '"');
                }
            }
            $out[] = ['marque' => $g['marque'], 'date_add' => $g['date_add'], 'rows' => (int) $g['n'], 'id_lot' => $idLot];
        }

        return $out;
    }

    public static function tableExists(Db $db, $table)
    {
        return (bool) $db->executeS('SHOW TABLES LIKE "' . pSQL($table) . '"');
    }

    public static function columnExists(Db $db, $table, $column)
    {
        return (bool) $db->executeS('SHOW COLUMNS FROM `' . bqSQL($table) . '` LIKE "' . pSQL($column) . '"');
    }

    public static function indexExists(Db $db, $table, $index)
    {
        return (bool) $db->executeS('SHOW INDEX FROM `' . bqSQL($table) . '` WHERE `Key_name` = "' . pSQL($index) . '"');
    }

    /** Exécute ou lève une exception : jamais d'échec silencieux sur le schéma. */
    public static function exec(Db $db, $sql)
    {
        if (!$db->execute($sql, false)) {
            throw new PrestaShopException('SQL en échec (' . $db->getNumberError() . ') : ' . $db->getMsgError());
        }
    }
}
