<?php
/**
 * Megaservice — Lots d'import de la montabilité.
 *
 * Cycle d'un lot :
 *   create()    fichier reçu, encodage / séparateur / en-tête validés  → loading
 *   loadChunk() chargement par tranches dans la table de préparation    → loading
 *   simulate()  compteurs calculés par SELECT, table vivante intacte     → simulated
 *   apply()     sauvegarde, puis UNE transaction (DELETE + INSERT)       → applied | failed
 *   cancel()                                                            → cancelled
 *   restore()   annule le dernier lot appliqué (une seule étape)        → restored
 *
 * Modes :
 *   add            ajoute les paires absentes, ignore celles déjà en base
 *   replace_ref    remplace les lignes des références présentes dans le fichier
 *   replace_brand  remplace une marque (jamais toute la table)
 * Les remplacements ne suppriment que la source `outil_export`, sauf option
 * explicite « inclure manuel_script ».
 *
 * Une erreur pendant apply() déclenche un ROLLBACK : la table vivante est
 * strictement inchangée. Toutes les tables sont paramétrables (tests).
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

class MsMountabilityLots
{
    const MODE_ADD           = 'add';
    const MODE_REPLACE_REF   = 'replace_ref';
    const MODE_REPLACE_BRAND = 'replace_brand';
    const MODE_RESTORE       = 'restore';
    const MODE_LEGACY        = 'legacy';

    const MODES = [self::MODE_ADD, self::MODE_REPLACE_REF, self::MODE_REPLACE_BRAND];

    const ST_LOADING   = 'loading';
    const ST_SIMULATED = 'simulated';
    const ST_APPLYING  = 'applying';
    const ST_APPLIED   = 'applied';
    const ST_FAILED    = 'failed';
    const ST_CANCELLED = 'cancelled';
    const ST_RESTORED  = 'restored';

    /** Marques du référentiel ms_moto. */
    const BRANDS = ['KTM', 'HQV', 'GASGAS'];

    /** Lignes par INSERT groupé. */
    const INSERT_CHUNK = 2000;
    /** Lignes par lecture paginée (export, sauvegarde). */
    const READ_CHUNK = 50000;
    /** Exemples de lignes rejetées conservés pour l'affichage. */
    const MAX_SAMPLES = 50;
    /** Au-delà de cette part de lignes supprimées, la simulation avertit. */
    const WARN_DELETE_RATIO = 0.30;
    /** Sauvegardes conservées (137 Go libres en préprod au 18/12 : 10). */
    const DEFAULT_KEEP_BACKUPS = 10;

    /** Nom du verrou MySQL : un seul chargement / application à la fois. */
    const LOCK = 'ms_mountability_import';

    /** @var Db */
    private $db;
    /** @var array{live:string,lot:string,staging:string} */
    private $t;
    /** @var string */
    private $dir;
    /** @var string Table des serials (résolution moto). */
    private $serialTable;
    /** @var callable|null Injecté par les tests pour simuler une panne en pleine écriture. */
    public $failAfterDelete;

    public function __construct(Db $db = null, array $tables = null, $dataDir = null)
    {
        $this->db          = $db ?: Db::getInstance();
        $this->t           = $tables ?: MsMountabilitySchema::tables();
        $this->dir         = rtrim($dataDir ?: self::defaultDataDir(), '/');
        $this->serialTable = _DB_PREFIX_ . MsMountability::SERIAL_TABLE;
    }

    /** Hors de la racine web publique (var/ répond 403). */
    public static function defaultDataDir()
    {
        return _PS_ROOT_DIR_ . '/var/ms_mountability';
    }

    public function tables()
    {
        return $this->t;
    }

    // ─────────────────────────────────────────────────────────────────────
    // 1. Création du lot : validation du fichier
    // ─────────────────────────────────────────────────────────────────────

    /**
     * @param string $path       fichier reçu (sera déplacé dans le dossier du module)
     * @param string $filename   nom d'origine
     * @param string $mode       add | replace_ref | replace_brand
     * @param string $marque     '' ou KTM / HQV / GASGAS
     * @param bool   $includeManual remplacer aussi les lignes manuel_script
     * @param array{id:int,name:string} $employee
     * @return array{id_lot:int,error:string}
     */
    public function create($path, $filename, $mode, $marque, $includeManual, array $employee, $moveUploaded = true)
    {
        if (!in_array($mode, self::MODES, true)) {
            return ['id_lot' => 0, 'error' => 'Choisissez un mode d\'import.'];
        }
        $marque = MsMountabilityImporter::normalizeMarque($marque);
        if ($mode === self::MODE_REPLACE_BRAND && $marque === '') {
            return ['id_lot' => 0, 'error' => '« Remplacer tout » exige une marque : le remplacement de toute la table est interdit.'];
        }
        if ($mode === self::MODE_ADD) {
            $includeManual = false; // n'a de sens que pour un remplacement
        }
        if (!is_file($path) || !is_readable($path)) {
            return ['id_lot' => 0, 'error' => 'Fichier illisible.'];
        }
        $size = (int) filesize($path);
        if ($size === 0) {
            return ['id_lot' => 0, 'error' => 'Le fichier est vide.'];
        }
        $ext = strtolower(pathinfo((string) $filename, PATHINFO_EXTENSION));
        if (!in_array($ext, ['csv', 'txt'], true)) {
            return ['id_lot' => 0, 'error' => 'Le fichier doit être un .csv (ou .txt).'];
        }

        $fh = fopen($path, 'rb');
        $sample = (string) fread($fh, 65536);
        fclose($fh);

        $encoding = MsMountabilityCsv::detectEncoding($sample);
        if ($encoding === '') {
            return ['id_lot' => 0, 'error' => 'Le fichier n\'est pas un texte CSV (contenu binaire détecté).'];
        }
        $firstLine = strtok($sample, "\n");
        $delimiter = MsMountabilityCsv::detectDelimiter($firstLine);
        if ($delimiter === '') {
            return ['id_lot' => 0, 'error' => 'Séparateur introuvable sur la première ligne : attendu « ; », « , » ou une tabulation.'];
        }
        $header = str_getcsv(MsMountabilityCsv::stripBom(rtrim((string) $firstLine, "\r")), $delimiter, '"', '');
        $mapped = MsMountabilityCsv::mapHeader($header);
        if ($mapped['error'] !== '') {
            return ['id_lot' => 0, 'error' => $mapped['error']];
        }
        if ($mapped['map']['marque'] === null && $marque === '') {
            return ['id_lot' => 0, 'error' => 'Le fichier n\'a pas de colonne « marque » : choisissez la marque dans le formulaire.'];
        }

        $this->ensureDir($this->dir . '/uploads');
        $stats = [
            'load' => [
                'lines' => 0, 'valid' => 0, 'staged' => 0, 'file_dups' => 0,
                'rejected' => [], 'samples' => [], 'blocking' => 0,
                'map' => $mapped['map'],
            ],
        ];
        $this->db->insert(
            bqSQL(substr($this->t['lot'], strlen(_DB_PREFIX_))),
            [
                'mode'           => pSQL($mode),
                'marque'         => pSQL($marque),
                'source'         => MsMountabilitySchema::SOURCE_TOOL,
                'include_manual' => (int) (bool) $includeManual,
                'filename'       => pSQL(mb_substr(basename((string) $filename), 0, 255)),
                'tool_version'   => pSQL(MsMountabilityCsv::toolVersion($filename)),
                'file_size'      => $size,
                'file_sha1'      => pSQL((string) sha1_file($path)),
                'encoding'       => pSQL($encoding),
                'delimiter'      => pSQL($delimiter),
                'status'         => self::ST_LOADING,
                'id_employee'    => (int) $employee['id'],
                'employee_name'  => pSQL(mb_substr((string) $employee['name'], 0, 128)),
                'stats'          => self::sqlJson($stats),
                'date_add'       => date('Y-m-d H:i:s'),
                'date_upd'       => date('Y-m-d H:i:s'),
            ]
        );
        $idLot = (int) $this->db->Insert_ID();

        $dest = $this->dir . '/uploads/lot_' . $idLot . '_' . bin2hex(random_bytes(8)) . '.csv';
        $moved = $moveUploaded ? move_uploaded_file($path, $dest) : copy($path, $dest);
        if (!$moved) {
            $this->setStatus($idLot, self::ST_CANCELLED, 'Échec de la réception du fichier.');

            return ['id_lot' => 0, 'error' => 'Échec de la réception du fichier.'];
        }
        $this->updateLot($idLot, ['file_path' => pSQL($dest)]);

        return ['id_lot' => $idLot, 'error' => ''];
    }

    // ─────────────────────────────────────────────────────────────────────
    // 2. Chargement par tranches dans la table de préparation
    // ─────────────────────────────────────────────────────────────────────

    /**
     * Charge au plus $maxLines lignes (ou $maxSeconds secondes) à partir de
     * l'offset mémorisé. Ne touche jamais la table vivante.
     *
     * @return array{done:bool,progress:float,lines:int,error:string}
     */
    public function loadChunk($idLot, $maxLines = 100000, $maxSeconds = 20)
    {
        $lot = $this->getLot($idLot);
        if (!$lot || $lot['status'] !== self::ST_LOADING) {
            return ['done' => true, 'progress' => 1.0, 'lines' => 0, 'error' => 'Lot introuvable ou déjà chargé.'];
        }
        if (!$this->lock()) {
            return ['done' => false, 'progress' => 0.0, 'lines' => 0, 'error' => 'Un autre import est en cours. Réessayez dans un instant.'];
        }

        try {
            $stats = $lot['stats'];
            $map   = $stats['load']['map'];
            $fh    = fopen($lot['file_path'], 'rb');
            if ($fh === false) {
                throw new PrestaShopException('Fichier du lot introuvable.');
            }
            $offset = (int) $lot['file_offset'];
            if ($offset === 0) {
                fgets($fh); // en-tête, déjà validé à la création
            } else {
                fseek($fh, $offset);
            }

            $start  = microtime(true);
            $buffer = [];
            $read   = 0;
            $raw    = null;
            $lineNo = (int) $stats['load']['lines'] + 1; // + 1 : l'en-tête est la ligne 1
            while ($read < $maxLines && ($raw = fgets($fh)) !== false) {
                ++$read;
                ++$lineNo;
                $line = rtrim($raw, "\r\n");
                if (trim($line) === '') {
                    continue; // ligne vide : ni comptée ni rejetée
                }
                ++$stats['load']['lines'];
                $cols = str_getcsv($line, $lot['delimiter'], '"', '');
                $res  = MsMountabilityCsv::validateRow($cols, $map, $lot['marque'], $lot['encoding']);
                if (!$res['ok']) {
                    $r = $res['reason'];
                    $stats['load']['rejected'][$r] = ($stats['load']['rejected'][$r] ?? 0) + 1;
                    if (in_array($r, MsMountabilityCsv::BLOCKING_REASONS, true)) {
                        ++$stats['load']['blocking'];
                    }
                    if (count($stats['load']['samples']) < self::MAX_SAMPLES) {
                        $stats['load']['samples'][] = [
                            'line'   => $lineNo,
                            'reason' => $r,
                            'raw'    => mb_substr(mb_convert_encoding($line, 'UTF-8', $lot['encoding'] === MsMountabilityCsv::ENC_CP1252 ? MsMountabilityCsv::ENC_CP1252 : 'UTF-8'), 0, 160),
                        ];
                    }
                    continue;
                }
                ++$stats['load']['valid'];
                $row = $res['row'];
                $buffer[] = '(' . (int) $idLot . ',"' . pSQL($row['reference']) . '","'
                    . pSQL($row['id_moto_constructeur']) . '","' . pSQL($row['marque']) . '")';
                if (count($buffer) >= self::INSERT_CHUNK) {
                    $stats['load']['staged'] += $this->flushStaging($buffer);
                    $buffer = [];
                }
                if (($read % 5000) === 0 && microtime(true) - $start > $maxSeconds) {
                    break;
                }
            }
            if ($buffer) {
                $stats['load']['staged'] += $this->flushStaging($buffer);
            }
            $eof    = feof($fh) || $raw === false;
            $offset = (int) ftell($fh);
            fclose($fh);

            $stats['load']['file_dups'] = max(0, $stats['load']['valid'] - $stats['load']['staged']);
            $this->updateLot($idLot, [
                'file_offset' => $offset,
                'stats'       => self::sqlJson($stats),
            ]);

            $size = max(1, (int) $lot['file_size']);

            return [
                'done'     => $eof,
                'progress' => $eof ? 1.0 : min(0.99, $offset / $size),
                'lines'    => (int) $stats['load']['lines'],
                'error'    => '',
            ];
        } catch (Exception $e) {
            $this->setStatus($idLot, self::ST_FAILED, 'Chargement interrompu : ' . $e->getMessage());

            return ['done' => true, 'progress' => 1.0, 'lines' => 0, 'error' => $e->getMessage()];
        } finally {
            $this->unlock();
        }
    }

    /** @return int lignes réellement insérées (les doublons internes au fichier sont ignorés) */
    private function flushStaging(array $buffer)
    {
        MsMountabilitySchema::exec(
            $this->db,
            'INSERT IGNORE INTO `' . bqSQL($this->t['staging']) . '`
                (`id_lot`, `reference`, `id_moto_constructeur`, `marque`)
             VALUES ' . implode(',', $buffer)
        );

        return (int) $this->db->Affected_Rows();
    }

    // ─────────────────────────────────────────────────────────────────────
    // 3. Simulation : SELECT seulement
    // ─────────────────────────────────────────────────────────────────────

    /**
     * Condition SQL (alias `m` = table vivante) du périmètre que le lot supprime.
     * '' pour « Ajouter » (rien n'est supprimé).
     */
    private function scopeSql(array $lot)
    {
        $src = $lot['include_manual'] ? '' : ' AND m.`source` = "' . MsMountabilitySchema::SOURCE_TOOL . '"';
        switch ($lot['mode']) {
            case self::MODE_REPLACE_BRAND:
                return 'm.`marque` = "' . pSQL($lot['marque']) . '"' . $src;
            case self::MODE_REPLACE_REF:
                return 'EXISTS (SELECT 1 FROM `' . bqSQL($this->t['staging']) . '` sr
                                WHERE sr.`id_lot` = ' . (int) $lot['id_lot'] . ' AND sr.`reference` = m.`reference`)' . $src;
            default:
                return '';
        }
    }

    /**
     * @return array<string,mixed> compteurs de simulation (aussi enregistrés
     *         sur le lot), ou ['error' => …]. Une erreur SQL passe le lot en
     *         échec au lieu de le laisser « en chargement ».
     */
    public function simulate($idLot)
    {
        try {
            return $this->doSimulate($idLot);
        } catch (Exception $e) {
            $this->setStatus($idLot, self::ST_FAILED, 'Simulation interrompue : ' . $e->getMessage());

            return ['error' => $e->getMessage()];
        }
    }

    private function doSimulate($idLot)
    {
        $lot = $this->getLot($idLot);
        if (!$lot || !in_array($lot['status'], [self::ST_LOADING, self::ST_SIMULATED, self::ST_FAILED], true)) {
            return ['error' => 'Lot introuvable ou non simulable.'];
        }
        if ($lot['status'] === self::ST_LOADING && (int) $lot['file_offset'] < (int) $lot['file_size']
            && $lot['file_path'] !== '' && is_file($lot['file_path'])) {
            // Chargement inachevé : on vérifie qu'il ne reste vraiment rien à lire.
            $fh = fopen($lot['file_path'], 'rb');
            fseek($fh, (int) $lot['file_offset']);
            $rest = trim((string) fread($fh, 4096));
            fclose($fh);
            if ($rest !== '') {
                return ['error' => 'Le chargement du fichier n\'est pas terminé.'];
            }
        }

        $db    = $this->db;
        $L     = bqSQL($this->t['live']);
        $S     = bqSQL($this->t['staging']);
        $id    = (int) $idLot;
        $scope = $this->scopeSql($lot);
        $inScope = $scope === '' ? '0' : '(' . $scope . ')';
        $join  = 'm.`reference` = s.`reference` AND m.`id_moto_constructeur` = s.`id_moto_constructeur`';

        $sim = [];
        $sim['before']     = $this->countsByBrand();
        $sim['staged']     = (int) $db->getValue('SELECT COUNT(*) FROM `' . $S . '` WHERE `id_lot` = ' . $id);
        $sim['scope_rows'] = $scope === '' ? 0 : (int) $db->getValue('SELECT COUNT(*) FROM `' . $L . '` m WHERE ' . $scope);

        // Paires du fichier déjà en base : dans le périmètre (supprimées puis
        // remises : « inchangées ») ou hors périmètre (conservées : doublons ignorés).
        $row = $db->getRow(
            'SELECT COALESCE(SUM(' . $inScope . '), 0) AS unchanged,
                    COALESCE(SUM(NOT ' . $inScope . '), 0) AS kept
             FROM `' . $S . '` s
             INNER JOIN `' . $L . '` m ON ' . $join . '
             WHERE s.`id_lot` = ' . $id
        ) ?: ['unchanged' => 0, 'kept' => 0];
        $sim['unchanged']      = (int) $row['unchanged'];
        $sim['dups_in_base']   = (int) $row['kept'];
        $sim['dups_in_file']   = (int) $lot['stats']['load']['file_dups'];
        $sim['inserted_gross'] = $sim['staged'] - $sim['dups_in_base'];
        $sim['added_net']      = $sim['inserted_gross'] - $sim['unchanged'];
        $sim['deleted_net']    = $sim['scope_rows'] - $sim['unchanged'];

        // Lignes manuel_script de la marque, conservées par un « Remplacer tout ».
        $sim['manual_kept'] = ($lot['mode'] === self::MODE_REPLACE_BRAND && !$lot['include_manual'])
            ? (int) $db->getValue('SELECT COUNT(*) FROM `' . $L . '` WHERE `marque` = "' . pSQL($lot['marque']) . '"
                                   AND `source` = "' . MsMountabilitySchema::SOURCE_MANUAL . '"')
            : 0;

        // Projection par marque : avant − supprimé + inséré.
        $after = $sim['before'];
        if ($scope !== '') {
            foreach ($db->executeS('SELECT m.`marque`, m.`source`, COUNT(*) AS n FROM `' . $L . '` m WHERE ' . $scope
                . ' GROUP BY m.`marque`, m.`source`') ?: [] as $r) {
                $after['by'][$r['marque']][$r['source']] = ($after['by'][$r['marque']][$r['source']] ?? 0) - (int) $r['n'];
                $after['total'] -= (int) $r['n'];
            }
        }
        foreach ($db->executeS(
            'SELECT s.`marque`, COUNT(*) AS n FROM `' . $S . '` s
             LEFT JOIN `' . $L . '` m ON ' . $join . ' AND NOT ' . $inScope . '
             WHERE s.`id_lot` = ' . $id . ' AND m.`id_ms_mountability` IS NULL
             GROUP BY s.`marque`'
        ) ?: [] as $r) {
            $after['by'][$r['marque']][MsMountabilitySchema::SOURCE_TOOL] =
                ($after['by'][$r['marque']][MsMountabilitySchema::SOURCE_TOOL] ?? 0) + (int) $r['n'];
            $after['total'] += (int) $r['n'];
        }
        $sim['after_expected'] = $after;

        // Motos inconnues (serials absents du référentiel) et références hors catalogue.
        $sim['serials_total']   = (int) $db->getValue('SELECT COUNT(DISTINCT `id_moto_constructeur`) FROM `' . $S . '` WHERE `id_lot` = ' . $id);
        $sim['serials_unknown'] = (int) $db->getValue(
            'SELECT COUNT(DISTINCT s.`id_moto_constructeur`) FROM `' . $S . '` s
             LEFT JOIN `' . bqSQL($this->serialTable) . '` ms ON ms.`serial` = s.`id_moto_constructeur`
             WHERE s.`id_lot` = ' . $id . ' AND ms.`serial` IS NULL'
        );
        $sim['serials_unknown_top'] = $db->executeS(
            'SELECT s.`id_moto_constructeur` AS serial, COUNT(*) AS n FROM `' . $S . '` s
             LEFT JOIN `' . bqSQL($this->serialTable) . '` ms ON ms.`serial` = s.`id_moto_constructeur`
             WHERE s.`id_lot` = ' . $id . ' AND ms.`serial` IS NULL
             GROUP BY s.`id_moto_constructeur` ORDER BY n DESC LIMIT 200'
        ) ?: [];
        $sim['refs_total']   = (int) $db->getValue('SELECT COUNT(DISTINCT `reference`) FROM `' . $S . '` WHERE `id_lot` = ' . $id);
        $absent = 'FROM (SELECT DISTINCT `reference` FROM `' . $S . '` WHERE `id_lot` = ' . $id . ') s
             LEFT JOIN `' . _DB_PREFIX_ . 'product` p ON p.`reference` = s.`reference`
             LEFT JOIN `' . _DB_PREFIX_ . 'product_attribute` pa ON pa.`reference` = s.`reference`
             WHERE p.`id_product` IS NULL AND pa.`id_product_attribute` IS NULL';
        $sim['refs_absent']        = (int) $db->getValue('SELECT COUNT(*) ' . $absent);
        $sim['refs_absent_sample'] = array_column($db->executeS('SELECT s.`reference` ' . $absent . ' ORDER BY s.`reference` LIMIT 200') ?: [], 'reference');

        // Références universelles présentes dans le fichier (information).
        $univ = MsMountability::universalReferences();
        $sim['universal_in_file'] = $univ ? array_column($db->executeS(
            'SELECT DISTINCT `reference` FROM `' . $S . '` WHERE `id_lot` = ' . $id . ' AND `reference` IN ('
            . implode(',', array_map(static function ($r) { return '"' . pSQL($r) . '"'; }, $univ)) . ')'
        ) ?: [], 'reference') : [];

        // Garde-fous.
        $sim['warnings'] = [];
        $sim['blocking'] = [];
        if ($lot['stats']['load']['blocking'] > 0) {
            $sim['blocking'][] = sprintf(
                '%d ligne(s) ont une marque différente de %s ou absente : un fichier d\'une autre marque ne peut pas être appliqué.',
                $lot['stats']['load']['blocking'], $lot['marque'] !== '' ? $lot['marque'] : 'celle attendue'
            );
        }
        if ($sim['staged'] === 0) {
            $sim['blocking'][] = 'Aucune ligne valide dans le fichier.';
        }
        $rejected = array_sum($lot['stats']['load']['rejected']);
        if ($rejected > 0) {
            $sim['warnings'][] = sprintf('%d ligne(s) rejetée(s) : elles ne seront pas importées.', $rejected);
        }
        if ($sim['scope_rows'] > 0 && $sim['deleted_net'] / $sim['scope_rows'] > self::WARN_DELETE_RATIO) {
            $sim['warnings'][] = sprintf(
                'Le remplacement supprime %s %% des lignes du périmètre (%d sur %d) : vérifiez que le fichier est complet.',
                number_format(100 * $sim['deleted_net'] / $sim['scope_rows'], 1, ',', ' '), $sim['deleted_net'], $sim['scope_rows']
            );
        }
        if ($lot['encoding'] === MsMountabilityCsv::ENC_CP1252) {
            $sim['warnings'][] = 'Fichier en Windows-1252 (pas en UTF-8) : converti en UTF-8. Vérifiez les références accentuées.';
        }
        if ($lot['include_manual']) {
            $sim['warnings'][] = 'Option « inclure les lignes manuel_script » cochée : elles seront aussi supprimées du périmètre.';
        }

        $sim['signature'] = $this->appliedSignature($idLot);

        $stats = $lot['stats'];
        $stats['sim'] = $sim;
        $this->updateLot($idLot, [
            'status'         => self::ST_SIMULATED,
            'stats'          => self::sqlJson($stats),
            'date_simulated' => date('Y-m-d H:i:s'),
            'message'        => '',
        ]);

        return $sim;
    }

    // ─────────────────────────────────────────────────────────────────────
    // 4. Application : sauvegarde + transaction unique
    // ─────────────────────────────────────────────────────────────────────

    /** @return array{ok:bool,error:string,seconds:float} */
    public function apply($idLot)
    {
        $lot = $this->getLot($idLot);
        if (!$lot || $lot['status'] !== self::ST_SIMULATED) {
            return ['ok' => false, 'error' => 'Le lot doit être simulé avant d\'être appliqué.', 'seconds' => 0];
        }
        if (!empty($lot['stats']['sim']['blocking'])) {
            return ['ok' => false, 'error' => 'La simulation a relevé un blocage : lot non applicable.', 'seconds' => 0];
        }
        // La simulation doit refléter l'état actuel : aucun autre lot appliqué depuis.
        if (!isset($lot['stats']['sim']['signature'])
            || $lot['stats']['sim']['signature'] !== $this->appliedSignature($idLot)) {
            return ['ok' => false, 'error' => 'Un autre lot a été appliqué depuis la simulation : relancez la simulation.', 'seconds' => 0];
        }
        if (!$this->lock()) {
            return ['ok' => false, 'error' => 'Un autre import est en cours.', 'seconds' => 0];
        }

        $t0 = microtime(true);
        $this->setStatus($idLot, self::ST_APPLYING, '');
        $inTx   = false;
        $backup = ['file' => '', 'rows' => 0];
        try {
            $scope = $this->scopeSql($lot);
            if ($scope !== '') {
                $backup = $this->backupRows($idLot, $scope);
            }

            $L = bqSQL($this->t['live']);
            MsMountabilitySchema::exec($this->db, 'START TRANSACTION');
            $inTx = true;
            if ($scope !== '') {
                MsMountabilitySchema::exec($this->db, 'DELETE m FROM `' . $L . '` m WHERE ' . $scope);
            }
            if ($this->failAfterDelete) {
                call_user_func($this->failAfterDelete);
            }
            MsMountabilitySchema::exec(
                $this->db,
                'INSERT IGNORE INTO `' . $L . '`
                    (`reference`, `id_moto_constructeur`, `marque`, `date_add`, `source`, `id_lot`)
                 SELECT s.`reference`, s.`id_moto_constructeur`, s.`marque`, NOW(), "'
                    . MsMountabilitySchema::SOURCE_TOOL . '", ' . (int) $idLot . '
                 FROM `' . bqSQL($this->t['staging']) . '` s
                 WHERE s.`id_lot` = ' . (int) $idLot
            );
            MsMountabilitySchema::exec($this->db, 'COMMIT');
            $inTx = false;

            $stats = $lot['stats'];
            $stats['after'] = $this->countsByBrand();
            $stats['apply'] = [
                'seconds'  => round(microtime(true) - $t0, 1),
                'inserted' => (int) $this->db->getValue('SELECT COUNT(*) FROM `' . $L . '` WHERE `id_lot` = ' . (int) $idLot),
            ];
            $this->updateLot($idLot, [
                'status'       => self::ST_APPLIED,
                'stats'        => self::sqlJson($stats),
                'backup_file'  => pSQL($backup['file']),
                'backup_rows'  => (int) $backup['rows'],
                'date_applied' => date('Y-m-d H:i:s'),
                'message'      => '',
            ]);
            $this->cleanupLotFiles($idLot);
            $this->pruneBackups();
            self::clearCaches();

            return ['ok' => true, 'error' => '', 'seconds' => round(microtime(true) - $t0, 1)];
        } catch (Exception $e) {
            if ($inTx) {
                $this->db->execute('ROLLBACK', false);
            }
            if (!empty($backup['file']) && is_file($this->dir . '/backups/' . $backup['file'])) {
                @unlink($this->dir . '/backups/' . $backup['file']); // rien n'a changé : sauvegarde inutile
            }
            $this->setStatus($idLot, self::ST_FAILED, 'Application annulée, aucune ligne modifiée : ' . $e->getMessage());

            return ['ok' => false, 'error' => $e->getMessage(), 'seconds' => round(microtime(true) - $t0, 1)];
        } finally {
            $this->unlock();
        }
    }

    public function cancel($idLot)
    {
        $lot = $this->getLot($idLot);
        if (!$lot || in_array($lot['status'], [self::ST_APPLIED, self::ST_APPLYING, self::ST_RESTORED], true)) {
            return false;
        }
        $this->cleanupLotFiles($idLot);
        $this->setStatus($idLot, self::ST_CANCELLED, $lot['status'] === self::ST_FAILED ? $lot['message'] : 'Annulé.');

        return true;
    }

    // ─────────────────────────────────────────────────────────────────────
    // 5. Sauvegarde et restauration
    // ─────────────────────────────────────────────────────────────────────

    /**
     * Écrit les lignes du périmètre dans un CSV gzip (hors racine web).
     *
     * @return array{file:string,rows:int}
     */
    private function backupRows($idLot, $whereOnM)
    {
        $this->ensureDir($this->dir . '/backups');
        $file = 'lot_' . (int) $idLot . '_' . date('Ymd_His') . '_' . bin2hex(random_bytes(6)) . '.csv.gz';
        $gz   = gzopen($this->dir . '/backups/' . $file, 'wb6');
        if ($gz === false) {
            throw new PrestaShopException('Impossible d\'écrire la sauvegarde.');
        }
        gzwrite($gz, "reference;id_moto;marque;source;id_lot\n");
        $rows = $this->streamRows($whereOnM, static function (array $r) use ($gz) {
            gzwrite($gz, self::csvLine([$r['reference'], $r['id_moto_constructeur'], $r['marque'], $r['source'], $r['id_lot']]));
        });
        gzclose($gz);

        return ['file' => $file, 'rows' => $rows];
    }

    /**
     * Parcourt la table vivante par pages d'id (jamais 2 M lignes en mémoire).
     *
     * @return int lignes parcourues
     */
    public function streamRows($whereOnM, callable $fn)
    {
        $L    = bqSQL($this->t['live']);
        $last = 0;
        $n    = 0;
        do {
            $rows = $this->db->executeS(
                'SELECT m.`id_ms_mountability`, m.`reference`, m.`id_moto_constructeur`, m.`marque`, m.`source`, m.`id_lot`
                 FROM `' . $L . '` m
                 WHERE m.`id_ms_mountability` > ' . (int) $last . ($whereOnM !== '' ? ' AND (' . $whereOnM . ')' : '') . '
                 ORDER BY m.`id_ms_mountability`
                 LIMIT ' . self::READ_CHUNK,
                true,
                false
            ) ?: [];
            foreach ($rows as $r) {
                $fn($r);
                $last = (int) $r['id_ms_mountability'];
                ++$n;
            }
        } while (count($rows) === self::READ_CHUNK);

        return $n;
    }

    /**
     * Seul le dernier lot appliqué (hors reprise et hors restauration) est
     * restaurable : annuler un lot plus ancien écraserait les suivants.
     *
     * @return array{ok:bool,reason:string,delete:int,reinsert:int}
     */
    public function canRestore($idLot)
    {
        $lot = $this->getLot($idLot);
        $no  = static function ($why) { return ['ok' => false, 'reason' => $why, 'delete' => 0, 'reinsert' => 0]; };
        if (!$lot || $lot['status'] !== self::ST_APPLIED) {
            return $no('Seul un lot appliqué peut être restauré.');
        }
        if (in_array($lot['mode'], [self::MODE_LEGACY, self::MODE_RESTORE], true)) {
            return $no('Ce lot n\'est pas restaurable (reprise de l\'existant ou restauration).');
        }
        $last = (int) $this->db->getValue(
            'SELECT `id_lot` FROM `' . bqSQL($this->t['lot']) . '`
             WHERE `status` IN ("' . self::ST_APPLIED . '", "' . self::ST_RESTORED . '") AND `date_applied` IS NOT NULL
             ORDER BY `date_applied` DESC, `id_lot` DESC'
        );
        if ($last !== (int) $idLot) {
            return $no('Seul le dernier lot appliqué peut être restauré.');
        }
        if ($lot['mode'] !== self::MODE_ADD && ($lot['backup_file'] === '' || !is_file($this->dir . '/backups/' . $lot['backup_file']))) {
            return $no('Sauvegarde absente (supprimée par la rotation).');
        }

        return [
            'ok'       => true,
            'reason'   => '',
            'delete'   => (int) $this->db->getValue('SELECT COUNT(*) FROM `' . bqSQL($this->t['live']) . '` WHERE `id_lot` = ' . (int) $idLot),
            'reinsert' => (int) $lot['backup_rows'],
        ];
    }

    /**
     * Remet la table dans l'état d'avant le lot : supprime ses lignes, réinsère
     * la sauvegarde (sources et lots d'origine conservés). Une transaction.
     *
     * @return array{ok:bool,error:string,id_lot:int}
     */
    public function restore($idLot, array $employee)
    {
        $check = $this->canRestore($idLot);
        if (!$check['ok']) {
            return ['ok' => false, 'error' => $check['reason'], 'id_lot' => 0];
        }
        if (!$this->lock()) {
            return ['ok' => false, 'error' => 'Un autre import est en cours.', 'id_lot' => 0];
        }
        $lot = $this->getLot($idLot);
        $L   = bqSQL($this->t['live']);
        $now = date('Y-m-d H:i:s');

        $this->db->insert(bqSQL(substr($this->t['lot'], strlen(_DB_PREFIX_))), [
            'mode'          => self::MODE_RESTORE,
            'marque'        => pSQL($lot['marque']),
            'filename'      => pSQL($lot['backup_file'] !== '' ? $lot['backup_file'] : '(annulation d\'un ajout)'),
            'status'        => self::ST_APPLYING,
            'restore_of'    => (int) $idLot,
            'id_employee'   => (int) $employee['id'],
            'employee_name' => pSQL(mb_substr((string) $employee['name'], 0, 128)),
            'stats'         => self::sqlJson(['before' => $this->countsByBrand()]),
            'date_add'      => $now,
            'date_upd'      => $now,
        ]);
        $idRestore = (int) $this->db->Insert_ID();

        $inTx = false;
        try {
            // Les lignes du lot restauré sont elles-mêmes sauvegardées : rien ne se perd.
            $backup = $this->backupRows($idRestore, 'm.`id_lot` = ' . (int) $idLot);

            MsMountabilitySchema::exec($this->db, 'START TRANSACTION');
            $inTx = true;
            MsMountabilitySchema::exec($this->db, 'DELETE FROM `' . $L . '` WHERE `id_lot` = ' . (int) $idLot);
            if ($this->failAfterDelete) {
                call_user_func($this->failAfterDelete);
            }
            $reinserted = 0;
            if ($lot['backup_file'] !== '') {
                $gz = gzopen($this->dir . '/backups/' . $lot['backup_file'], 'rb');
                gzgets($gz); // en-tête
                $buffer = [];
                while (($line = gzgets($gz)) !== false) {
                    $c = str_getcsv(rtrim($line, "\r\n"), ';', '"', '');
                    if (count($c) < 5) {
                        continue;
                    }
                    $buffer[] = '("' . pSQL($c[0]) . '","' . pSQL($c[1]) . '","' . pSQL($c[2]) . '","' . $now . '","'
                        . ($c[3] === MsMountabilitySchema::SOURCE_MANUAL ? MsMountabilitySchema::SOURCE_MANUAL : MsMountabilitySchema::SOURCE_TOOL)
                        . '",' . ($c[4] === '' ? 'NULL' : (int) $c[4]) . ')';
                    if (count($buffer) >= self::INSERT_CHUNK) {
                        $reinserted += $this->flushLive($buffer);
                        $buffer = [];
                    }
                }
                gzclose($gz);
                if ($buffer) {
                    $reinserted += $this->flushLive($buffer);
                }
            }
            MsMountabilitySchema::exec($this->db, 'COMMIT');
            $inTx = false;

            $stats = json_decode((string) $this->db->getValue('SELECT `stats` FROM `' . bqSQL($this->t['lot']) . '` WHERE `id_lot` = ' . $idRestore), true) ?: [];
            $stats['after']   = $this->countsByBrand();
            $stats['restore'] = ['deleted' => $check['delete'], 'reinserted' => $reinserted];
            $this->updateLot($idRestore, [
                'status'       => self::ST_APPLIED,
                'stats'        => self::sqlJson($stats),
                'backup_file'  => pSQL($backup['file']),
                'backup_rows'  => (int) $backup['rows'],
                'date_applied' => date('Y-m-d H:i:s'),
            ]);
            $this->setStatus($idLot, self::ST_RESTORED, 'Restauré par le lot #' . $idRestore . '.');
            $this->pruneBackups();
            self::clearCaches();

            return ['ok' => true, 'error' => '', 'id_lot' => $idRestore];
        } catch (Exception $e) {
            if ($inTx) {
                $this->db->execute('ROLLBACK', false);
            }
            $this->setStatus($idRestore, self::ST_FAILED, 'Restauration annulée, aucune ligne modifiée : ' . $e->getMessage());

            return ['ok' => false, 'error' => $e->getMessage(), 'id_lot' => $idRestore];
        } finally {
            $this->unlock();
        }
    }

    private function flushLive(array $buffer)
    {
        MsMountabilitySchema::exec(
            $this->db,
            'INSERT IGNORE INTO `' . bqSQL($this->t['live']) . '`
                (`reference`, `id_moto_constructeur`, `marque`, `date_add`, `source`, `id_lot`)
             VALUES ' . implode(',', $buffer)
        );

        return (int) $this->db->Affected_Rows();
    }

    /** Chemin absolu d'une sauvegarde (nom contrôlé : pas de traversée). */
    public function backupPath($file)
    {
        $file = basename((string) $file);
        if (!preg_match('/^lot_\d+_[0-9_]+_[0-9a-f]+\.csv\.gz$/', $file)) {
            return '';
        }
        $path = $this->dir . '/backups/' . $file;

        return is_file($path) ? $path : '';
    }

    /** Ne garde que les N sauvegardes les plus récentes. */
    public function pruneBackups($keep = null)
    {
        $keep = $keep ?: (int) (Configuration::get('MS_MOUNTABILITY_KEEP_BACKUPS') ?: self::DEFAULT_KEEP_BACKUPS);
        $rows = $this->db->executeS(
            'SELECT `id_lot`, `backup_file` FROM `' . bqSQL($this->t['lot']) . '`
             WHERE `backup_file` <> "" ORDER BY `id_lot` DESC'
        ) ?: [];
        foreach (array_slice($rows, $keep) as $r) {
            $path = $this->backupPath($r['backup_file']);
            if ($path !== '') {
                @unlink($path);
            }
            $this->updateLot((int) $r['id_lot'], ['backup_file' => '']);
        }
    }

    // ─────────────────────────────────────────────────────────────────────
    // Outils
    // ─────────────────────────────────────────────────────────────────────

    /** Empreinte des lots appliqués (hors celui-ci) : change dès qu'un autre lot écrit. */
    private function appliedSignature($exceptId)
    {
        return (string) $this->db->getValue(
            'SELECT CONCAT(COUNT(*), "-", COALESCE(MAX(`id_lot`), 0), "-", COALESCE(SUM(`id_lot`), 0))
             FROM `' . bqSQL($this->t['lot']) . '`
             WHERE `date_applied` IS NOT NULL AND `id_lot` <> ' . (int) $exceptId,
            false
        );
    }

    /** @return array{total:int,by:array<string,array<string,int>>} */
    public function countsByBrand()
    {
        $out = ['total' => 0, 'by' => []];
        foreach ($this->db->executeS(
            'SELECT `marque`, `source`, COUNT(*) AS n FROM `' . bqSQL($this->t['live']) . '` GROUP BY `marque`, `source`',
            true,
            false
        ) ?: [] as $r) {
            $out['by'][$r['marque']][$r['source']] = (int) $r['n'];
            $out['total'] += (int) $r['n'];
        }
        ksort($out['by']);

        return $out;
    }

    /** @return array<string,mixed>|null lot avec `stats` décodé */
    public function getLot($idLot)
    {
        $row = $this->db->getRow(
            'SELECT * FROM `' . bqSQL($this->t['lot']) . '` WHERE `id_lot` = ' . (int) $idLot,
            false
        );
        if (!$row) {
            return null;
        }
        $row['stats'] = json_decode((string) $row['stats'], true) ?: [];

        return $row;
    }

    /** @return array<int,array<string,mixed>> derniers lots, plus récents d'abord */
    public function history($limit = 30)
    {
        $rows = $this->db->executeS(
            'SELECT * FROM `' . bqSQL($this->t['lot']) . '` ORDER BY `id_lot` DESC LIMIT ' . (int) $limit,
            true,
            false
        ) ?: [];
        foreach ($rows as &$r) {
            $r['stats'] = json_decode((string) $r['stats'], true) ?: [];
        }

        return $rows;
    }

    /** Lots inachevés de plus de 2 jours : on libère la table de préparation et le disque. */
    public function purgeStale()
    {
        foreach ($this->db->executeS(
            'SELECT `id_lot` FROM `' . bqSQL($this->t['lot']) . '`
             WHERE `status` IN ("' . self::ST_LOADING . '", "' . self::ST_SIMULATED . '", "' . self::ST_FAILED . '")
               AND `date_upd` < DATE_SUB(NOW(), INTERVAL 2 DAY)'
        ) ?: [] as $r) {
            $this->cancel((int) $r['id_lot']);
        }
    }

    private function cleanupLotFiles($idLot)
    {
        $lot = $this->getLot($idLot);
        if ($lot && $lot['file_path'] !== '' && strpos($lot['file_path'], $this->dir . '/uploads/') === 0 && is_file($lot['file_path'])) {
            @unlink($lot['file_path']);
        }
        $this->db->execute('DELETE FROM `' . bqSQL($this->t['staging']) . '` WHERE `id_lot` = ' . (int) $idLot);
        $this->updateLot($idLot, ['file_path' => '']);
    }

    private function setStatus($idLot, $status, $message)
    {
        $this->updateLot($idLot, ['status' => pSQL($status), 'message' => pSQL((string) $message)]);
    }

    private function updateLot($idLot, array $data)
    {
        $data['date_upd'] = date('Y-m-d H:i:s');
        $this->db->update(bqSQL(substr($this->t['lot'], strlen(_DB_PREFIX_))), $data, '`id_lot` = ' . (int) $idLot);
    }

    private function lock()
    {
        return (int) $this->db->getValue('SELECT GET_LOCK("' . self::LOCK . '", 0)', false) === 1;
    }

    private function unlock()
    {
        $this->db->getValue('SELECT RELEASE_LOCK("' . self::LOCK . '")', false);
    }

    private function ensureDir($dir)
    {
        if (!is_dir($dir)) {
            if (!@mkdir($dir, 0750, true) && !is_dir($dir)) {
                throw new PrestaShopException('Dossier non inscriptible : ' . $dir);
            }
        }
        // Ceinture et bretelles : var/ est déjà refusé par le serveur web.
        if (!is_file($dir . '/.htaccess')) {
            @file_put_contents($dir . '/.htaccess', "Require all denied\nDeny from all\n");
        }
        if (!is_file($dir . '/index.php')) {
            @file_put_contents($dir . '/index.php', "<?php\nheader('HTTP/1.1 403 Forbidden');\nexit;\n");
        }
    }

    /** JSON prêt pour SQL : pSQL en mode HTML autorisé, sinon il retirerait balises et retours ligne. */
    private static function sqlJson($data)
    {
        return pSQL((string) json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE), true);
    }

    /** Ligne CSV `;` (les valeurs ne contiennent ni `;` ni guillemet dans ce format). */
    public static function csvLine(array $vals)
    {
        return implode(';', array_map(static function ($v) {
            $v = (string) $v;

            return (strpbrk($v, ";\"\n\r") !== false) ? '"' . str_replace('"', '""', $v) . '"' : $v;
        }, $vals)) . "\n";
    }

    /**
     * Après écriture : le site lit la table en direct, il n'y a donc pas de
     * cache de montabilité. On purge tout de même le cache de blocs de
     * ps_facetedsearch (pages sans moto) et le cache Smarty, par précaution.
     */
    public static function clearCaches()
    {
        $faceted = Module::getInstanceByName('ps_facetedsearch');
        if ($faceted && method_exists($faceted, 'invalidateLayeredFilterBlockCache')) {
            $faceted->invalidateLayeredFilterBlockCache();
        } else {
            Db::getInstance()->execute('DELETE FROM `' . _DB_PREFIX_ . 'layered_filter_block`');
        }
        Tools::clearSmartyCache();
    }
}
