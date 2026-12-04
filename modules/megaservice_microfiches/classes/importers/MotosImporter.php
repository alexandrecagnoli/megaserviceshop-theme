<?php
/**
 * Ingestion d'un CSV motos (KTM / HQV / GASGAS) → table ps_ms_moto.
 *
 * Spec : docs/microfiches/BRIEF.md §4.1, §4.2, §6.1.
 *
 * Pipeline :
 *   CsvReader (encodage/delim/headers normalisés)
 *     → buildRow() : mapping + dérivations via MotosTaxonomy
 *     → dédup par MODELNUMBER (1ère occurrence)
 *     → INSERT ... ON DUPLICATE KEY UPDATE en SQL direct
 *     → chaque serial du CSV (même dédupliqué) rattaché à sa moto dans
 *       ms_moto_serial
 *
 * Idempotence : UNIQUE(modelnumber) + ON DUPLICATE KEY UPDATE → l'id_moto
 * reste stable (les microfiches qui pointent dessus ne cassent pas).
 *
 * Champs NON touchés à l'UPDATE (intentionnel) :
 *   - active : l'admin peut désactiver une moto en BO, un réimport ne doit
 *     pas la réactiver.
 *   - picture_cycle / picture_moteur : alimentés via les microfiches (PR future),
 *     pas depuis le CSV motos.
 *   - date_add : préserver la date d'insertion originelle.
 *
 * Rows invalides : skip silencieux + compteur dans MotosImportReport. Une row
 * est invalide si MODELNUMBER absent / ne commence pas par '$M-', si annee
 * est hors [1990..2099], ou si category_fr / nom_fr sont vides. Cf. les rows
 * "bruit HTML" rencontrées dans les CSV constructeur.
 */
class MotosImporter
{
    /** Année plancher du garde-fou de validation (rows hors range = skip). */
    private const MIN_YEAR = 1990;
    /** Année plafond du garde-fou. */
    private const MAX_YEAR = 2099;

    /** Préfixe MODELNUMBER attendu — sinon row ignorée. */
    private const MODELNUMBER_PREFIX = '$M-';

    /**
     * Suffixes d'article_number (= serial_constructeur) qui identifient une
     * moto cross-badging hors marche europeen (decision client MSS du
     * 2026-06-05). Les motos correspondantes sont skippees a l'import.
     * L'equivalent europeen existe deja en base sous serial = 'F' + base
     * (ex: 7487V2_CFMOTO -> F7487V2 deja present).
     */
    private const BLACKLISTED_SERIAL_SUFFIXES = ['_CFMOTO', '_FTI'];

    /**
     * Importe un CSV motos complet.
     *
     * @param string      $csvPath  Chemin absolu vers le CSV.
     * @param string|null $marque   Si null, déduit depuis le nom de fichier.
     */
    public function importFile(string $csvPath, ?string $marque = null): MotosImportReport
    {
        if ($marque === null) {
            $marque = self::deduceMarque($csvPath);
        }
        if (!in_array($marque, MsMoto::MARQUES, true)) {
            throw new RuntimeException(sprintf(
                "MotosImporter: marque invalide '%s' (attendu : %s)",
                $marque, implode(', ', MsMoto::MARQUES)
            ));
        }

        // Pré-passe : serials de chaque (modèle, couleur). Une moto livrée en plusieurs
        // couleurs donne UNE ligne par couleur ; les serials d'une même couleur
        // (variantes moteur / export) restent regroupés sur cette ligne.
        $groups = self::groupsByModelColor((new CsvReader($csvPath))->rows());

        $reader = new CsvReader($csvPath);
        $report = new MotosImportReport($csvPath, $marque);
        $seen   = [];

        foreach ($reader->rows() as $row) {
            $report->incRowsRead();
            $mnRaw    = trim((string) ($row['modelnumber'] ?? ''));
            $multi    = count($groups[$mnRaw] ?? []) > 1;
            $built = self::buildRow($row, $marque, $multi);
            if ($built === null) {
                $report->incRowsSkipped();
                continue;
            }
            $mn  = $built['modelnumber'];
            $key = $mn . '|' . $built['couleur'];
            if (isset($seen[$key])) {
                // Une ligne par (modèle, couleur) ; les autres serials de la même
                // couleur restent des identifiants valides pour la montabilité.
                $this->registerSerial($built, $report);
                $report->incRowsDeduped();
                continue;
            }
            $seen[$key] = true;
            $report->addModelnumber($mn);
            $report->addModelKey($mn, $built['couleur']);

            if ($built['type'] === MotosTaxonomy::TYPE_AUTRES) {
                $report->addAutres($mn, $built['core_name']);
            }

            // La colonne `année` est recopiée telle quelle du CSV constructeur.
            // Si elle contredit le millésime inscrit dans le nom du modèle, on
            // le signale : la row est importée quand même, mais l'anomalie
            // apparaît dans le rapport au lieu d'atteindre le front en silence.
            $declared = self::declaredYear($row);
            if ($declared !== null && $declared !== $built['annee']) {
                $report->addYearMismatch($mn, $built['annee'], $declared);
            }

            if ($built['couleur'] !== '') {
                $this->claimLegacyRow($built, $groups[$mn][$built['couleur']] ?? [], $report);
            }
            $this->upsert($built, $report);
            $this->registerSerial($built, $report);
        }

        $this->deactivateUnclaimedLegacy($marque, $seen, $report);

        $report->finish();
        return $report;
    }

    /**
     * Construit la row prête à insérer depuis un row CSV brut, ou null si invalide.
     *
     * Pure : pas de dépendance Presta. Testable.
     *
     * @param array<string, string|null> $csvRow Keys normalisées par CsvReader.
     * @return array<string, mixed>|null
     */
    public static function buildRow(array $csvRow, string $marque, bool $multiColor = false): ?array
    {
        $mn = trim((string) ($csvRow['modelnumber'] ?? ''));
        if (strncmp($mn, self::MODELNUMBER_PREFIX, strlen(self::MODELNUMBER_PREFIX)) !== 0) {
            return null;
        }

        $anneeRaw = trim((string) ($csvRow['annee'] ?? ''));
        if (!ctype_digit($anneeRaw)) {
            return null;
        }
        $annee = (int) $anneeRaw;
        if ($annee < self::MIN_YEAR || $annee > self::MAX_YEAR) {
            return null;
        }

        $categoryFr = trim((string) ($csvRow['category_fr'] ?? ''));
        $nomFr      = trim((string) ($csvRow['model_name_fr'] ?? ''));
        if ($categoryFr === '' || $nomFr === '') {
            return null;
        }

        $couleur = self::normalizeColor((string) ($csvRow['couleurs'] ?? ''));
        if ($multiColor && $couleur !== '') {
            // Deux couleurs partageant un nom (« VITPILEN 401 2024 » noir ET blanc) ne se
            // distingueraient pas dans la liste : on ajoute la couleur si le nom ne la porte pas.
            $categoryFr = self::withColor($categoryFr, $couleur);
            $nomFr      = self::withColor($nomFr, $couleur);
        }

        $serial = trim((string) ($csvRow['article_number'] ?? ''));

        // Filtre cross-badging CFMOTO / FTI : ces motos sont fabriquees pour
        // d'autres marches que l'europeen, le client MSS les considere comme
        // hors perimetre. Une moto europeenne equivalente existe deja en base
        // (serial obtenu en retirant le suffixe et ajoutant 'F' devant) — pas
        // besoin de la creer en plus. Decision actee avec le client le 2026-06-05.
        foreach (self::BLACKLISTED_SERIAL_SUFFIXES as $suffix) {
            if (substr($serial, -strlen($suffix)) === $suffix) {
                return null;
            }
        }

        $coreName  = MotosTaxonomy::coreName($categoryFr);
        if ($coreName === '') {
            $coreName = $categoryFr;
        }
        $type       = MotosTaxonomy::type($coreName);
        $cylindree  = MotosTaxonomy::cylindree($coreName);
        $isElectric = MotosTaxonomy::isElectric($type);
        $picture    = trim((string) ($csvRow['picture'] ?? ''));
        $textFr     = trim((string) ($csvRow['text_fr'] ?? ''));

        // Type, cylindrée et électrique sont déduits du libellé d'origine ci-dessus ;
        // seuls les libellés STOCKÉS (donc affichés) sont normalisés.
        return [
            'modelnumber'         => $mn,
            'serial_constructeur' => $serial !== '' ? $serial : null,
            'marque'              => $marque,
            'couleur'             => $couleur,
            'annee'               => $annee,
            'category_fr'         => self::normalizeLabel($categoryFr),
            'core_name'           => self::normalizeLabel($coreName),
            'type'                => $type,
            'cylindree'           => $cylindree,
            'is_electric'         => $isElectric ? 1 : 0,
            'nom_fr'              => self::normalizeLabel($nomFr),
            'description_fr'      => $textFr !== '' ? $textFr : null,
            'picture_main'        => $picture !== '' ? $picture : null,
        ];
    }

    /**
     * Libellé moto tel qu'affiché : majuscules, sans virgule.
     *
     * Le CSV KTM porte la couleur après une virgule et en minuscules
     * (« 1390 Super Duke R, black 2026 »), ce qui sortait tel quel dans le fil
     * d'ariane, le titre et le bandeau « Catalogue filtré sur ». On ramène tout
     * au style des autres libellés : « 1390 SUPER DUKE R BLACK 2026 ».
     *
     * Pure : pas de dépendance Presta. Testable.
     */
    public static function normalizeLabel(string $label): string
    {
        $label = str_replace(',', ' ', $label);
        $label = preg_replace('/\s+/u', ' ', $label) ?? $label;

        return mb_strtoupper(trim($label), 'UTF-8');
    }

    /**
     * Millésime inscrit dans le libellé du modèle, ou null s'il n'y en a pas.
     *
     * Le CSV constructeur porte l'année deux fois : dans sa propre colonne, et
     * dans le libellé de catégorie / le nom du modèle (« 1390 Super Duke R 2025 »,
     * « 2025 KTM 1390 SUPER DUKE R »). Les deux doivent concorder. Quand elles
     * divergent, l'une des deux est fausse — et on ne peut pas deviner laquelle :
     *
     *   $M-20251390SUPERDUKER  annee=2017, libellé 2025 → l'ANNÉE est fausse
     *   $M-950SUPERDUKER2014   annee=2014, libellé 2004 → le LIBELLÉ est faux
     *
     * D'où un simple signalement, jamais une correction automatique : trancher
     * en faveur du libellé réparerait la première ligne et casserait la seconde.
     *
     * On retient le DERNIER nombre de 4 chiffres en 19xx/20xx : les cylindrées
     * (125, 1390, 950) ne peuvent pas être confondues avec un millésime, et le
     * millésime est en fin de libellé de catégorie. Mesuré sur les 7 466 motos
     * des trois CSV constructeur : 10 divergences, aucun faux positif.
     *
     * @param array<string, string|null> $csvRow Keys normalisées par CsvReader.
     */
    public static function declaredYear(array $csvRow): ?int
    {
        foreach (['category_fr', 'model_name_fr'] as $field) {
            $value = trim((string) ($csvRow[$field] ?? ''));
            if ($value === '') {
                continue;
            }
            if (preg_match_all('/(?<!\d)(19|20)\d{2}(?!\d)/', $value, $m) >= 1) {
                $year = (int) end($m[0]);
                if ($year >= self::MIN_YEAR && $year <= self::MAX_YEAR) {
                    return $year;
                }
            }
        }

        return null;
    }

    /**
     * Déduit la marque depuis le nom de fichier (KTM_..., HQV_..., GASGAS_...).
     */
    public static function deduceMarque(string $csvPath): string
    {
        $name = strtoupper(basename($csvPath));
        foreach (MsMoto::MARQUES as $m) {
            if (strpos($name, $m) !== false) {
                return $m;
            }
        }
        throw new RuntimeException(sprintf(
            "MotosImporter: marque indéterminable depuis le nom de fichier '%s' (attendu : KTM_*, HQV_* ou GASGAS_*)",
            basename($csvPath)
        ));
    }

    /**
     * Rattache le serial d'une row à sa moto dans ms_moto_serial.
     *
     * L'id_moto se lit par (modelnumber, couleur) : l'upsert de la 1ère occurrence
     * a déjà eu lieu, donc la ligne existe pour les occurrences dédupliquées aussi.
     * Si l'upsert a échoué, le SELECT ne ramène rien et rien n'est inséré.
     */
    private function registerSerial(array $data, MotosImportReport $report): void
    {
        if ($data['serial_constructeur'] === null) {
            return;
        }

        $db = Db::getInstance();
        $ok = $db->execute(
            'INSERT INTO `' . _DB_PREFIX_ . 'ms_moto_serial` (`serial`, `id_moto`, `marque`, `date_add`)
             SELECT "' . pSQL($data['serial_constructeur']) . '", `id_moto`, `marque`, NOW()
             FROM `' . _DB_PREFIX_ . 'ms_moto`
             WHERE `modelnumber` = "' . pSQL($data['modelnumber']) . '"
               AND `couleur` = "' . pSQL($data['couleur']) . '"
             ON DUPLICATE KEY UPDATE `id_moto` = VALUES(`id_moto`), `marque` = VALUES(`marque`)'
        );
        if (!$ok) {
            $report->addError($data['modelnumber'], $db->getMsgError());
            return;
        }
        $report->incSerialsLinked();
    }

    /**
     * Serials de chaque (modelnumber, couleur) du fichier.
     *
     * @param iterable<array<string, string|null>> $rows rows normalisées par CsvReader
     * @return array<string, array<string, string[]>> modelnumber => couleur => serials
     */
    public static function groupsByModelColor(iterable $rows): array
    {
        $out = [];
        foreach ($rows as $row) {
            $mn = trim((string) ($row['modelnumber'] ?? ''));
            if ($mn === '') {
                continue;
            }
            $c = self::normalizeColor((string) ($row['couleurs'] ?? ''));
            $s = trim((string) ($row['article_number'] ?? ''));
            if (!isset($out[$mn][$c])) {
                $out[$mn][$c] = [];
            }
            if ($s !== '') {
                $out[$mn][$c][$s] = $s;
            }
        }
        foreach ($out as $mn => $byColor) {
            foreach ($byColor as $c => $serials) {
                $out[$mn][$c] = array_values($serials);
            }
        }

        return $out;
    }

    /** Couleur du fichier ramenée à la clé stockée : majuscules, espaces compactés, 32 car. max. */
    public static function normalizeColor(string $raw): string
    {
        $c = preg_replace('/\s+/u', ' ', trim($raw)) ?? '';

        return mb_substr(mb_strtoupper($c, 'UTF-8'), 0, 32, 'UTF-8');
    }

    /**
     * Fait porter la couleur à un libellé qui ne la nomme pas : « VITPILEN 401 2024 » →
     * « VITPILEN 401 WHITE 2024 » (avant le millésime final s'il y en a un).
     */
    public static function withColor(string $label, string $color): string
    {
        $color = trim($color);
        if ($color === '' || $label === '') {
            return $label;
        }
        if (preg_match('/\b' . preg_quote($color, '/') . '\b/iu', $label) === 1) {
            return $label;
        }
        if (preg_match('/^(.*?)\s+((?:19|20)\d{2})$/u', $label, $m) === 1) {
            return trim($m[1]) . ' ' . $color . ' ' . $m[2];
        }

        return trim($label) . ' ' . $color;
    }

    /**
     * Reprend la ligne HISTORIQUE (couleur vide) d'un modèle pour la couleur dont
     * elle porte le serial : l'id_moto est conservé (microfiches, garage, URL).
     * Sans ça, la migration 007 aurait créé un doublon de chaque moto.
     *
     * @param string[] $groupSerials serials du fichier pour ce (modèle, couleur)
     */
    private function claimLegacyRow(array $data, array $groupSerials, MotosImportReport $report): void
    {
        if ($groupSerials === []) {
            return;
        }
        $db = Db::getInstance();

        // La ligne par couleur existe déjà (ex. ORANGE reprise lors d'un import précédent,
        // puis une ligne historique recréée par un import sans couleurs) : on ne renomme
        // PAS, ce serait une violation de uk_modelnumber_couleur qui interrompt tout
        // l'import. Le serial est ensuite rattaché à la ligne colorée (registerSerial) et
        // la ligne historique restante est désactivée (deactivateUnclaimedLegacy).
        $exists = (int) $db->getValue(
            'SELECT COUNT(*) FROM `' . _DB_PREFIX_ . 'ms_moto`
              WHERE `modelnumber` = "' . pSQL($data['modelnumber']) . '"
                AND `couleur` = "' . pSQL($data['couleur']) . '"'
        );
        if ($exists > 0) {
            return;
        }

        $in = '"' . implode('","', array_map('pSQL', $groupSerials)) . '"';
        $ok = $db->execute(
            'UPDATE `' . _DB_PREFIX_ . 'ms_moto`
                SET `couleur` = "' . pSQL($data['couleur']) . '"
              WHERE `modelnumber` = "' . pSQL($data['modelnumber']) . '"
                AND `marque` = "' . pSQL($data['marque']) . '"
                AND `couleur` = ""
                AND `serial_constructeur` IN (' . $in . ')'
        );
        if ($ok) {
            $report->addLegacyClaimed((int) $db->Affected_Rows());
        } else {
            $report->addError($data['modelnumber'], $db->getMsgError());
        }
    }

    /**
     * Désactive les lignes historiques (couleur vide) qu'aucune couleur n'a reprises,
     * pour les modèles désormais découpés par couleur : sans ça, elles resteraient
     * actives à côté des lignes par couleur, en doublon dans le sélecteur.
     * On désactive sans supprimer : microfiches et montabilité pointent sur id_moto.
     *
     * @param array<string, true> $seen clés « modelnumber|couleur » du fichier
     */
    private function deactivateUnclaimedLegacy(string $marque, array $seen, MotosImportReport $report): void
    {
        $withColor = [];
        $blankSeen = [];
        foreach (array_keys($seen) as $key) {
            [$mn, $c] = explode('|', $key, 2);
            if ($c === '') {
                $blankSeen[$mn] = true;
            } else {
                $withColor[$mn] = true;
            }
        }
        $models = array_keys(array_diff_key($withColor, $blankSeen));
        if ($models === []) {
            return;
        }
        $in = '"' . implode('","', array_map('pSQL', $models)) . '"';
        $db = Db::getInstance();
        $db->execute(
            'UPDATE `' . _DB_PREFIX_ . 'ms_moto`
                SET `active` = 0, `date_upd` = NOW()
              WHERE `marque` = "' . pSQL($marque) . '" AND `couleur` = "" AND `active` = 1
                AND `modelnumber` IN (' . $in . ')'
        );
        $report->legacyDeactivated = (int) $db->Affected_Rows();
    }

    /**
     * INSERT ... ON DUPLICATE KEY UPDATE sur ps_ms_moto.
     *
     * UPDATE n'inclut pas : modelnumber et couleur (clé), id_moto, date_add, active,
     * picture_cycle, picture_moteur.
     */
    private function upsert(array $data, MotosImportReport $report): void
    {
        $db    = Db::getInstance();
        $table = _DB_PREFIX_ . 'ms_moto';

        $cols   = array_keys($data);
        $values = [];
        foreach ($cols as $c) {
            $v = $data[$c];
            if ($v === null) {
                $values[] = 'NULL';
            } elseif (is_int($v)) {
                $values[] = (string) $v;
            } else {
                $values[] = "'" . pSQL((string) $v, true) . "'";
            }
        }
        $colList = '`' . implode('`, `', $cols) . '`';
        $valList = implode(', ', $values);

        // Colonnes à mettre à jour sur conflit (toutes sauf modelnumber).
        $updates = [];
        foreach ($cols as $c) {
            if ($c === 'modelnumber' || $c === 'couleur') {
                continue;
            }
            $updates[] = "`$c` = VALUES(`$c`)";
        }
        $updates[] = '`date_upd` = NOW()';
        $updatesSql = implode(', ', $updates);

        $sql = "INSERT INTO `$table` ($colList, `date_add`, `date_upd`) "
             . "VALUES ($valList, NOW(), NOW()) "
             . "ON DUPLICATE KEY UPDATE $updatesSql";

        if (!$db->execute($sql)) {
            $report->addError($data['modelnumber'], $db->getMsgError());
            return;
        }
        // MySQL : Affected_Rows = 1 pour INSERT, 2 pour UPDATE qui change, 0 pour UPDATE no-op.
        $affected = (int) $db->Affected_Rows();
        if ($affected === 1) {
            $report->incRowsInserted();
        } else {
            $report->incRowsUpdated();
        }
    }
}
