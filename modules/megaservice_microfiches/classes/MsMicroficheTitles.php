<?php
/**
 * Table de traduction des titres de planches (nom_constructeur anglais → nom_fr).
 *
 * Source versionnée : data/titres_fr/traduction_titres.csv (fichier client de
 * Jérôme, COPROJ du 17/12/2026) + data/titres_fr/choix_jerome.csv (arbitrages
 * en attente). Utilisée par :
 *   - scripts/apply_titres_fr.php : mise à jour des planches existantes ;
 *   - MicrofichesImporter : titre français posé à la création d'une planche.
 *
 * Rapprochement sur le texte anglais (la colonne Id du fichier client ne
 * correspond à rien en base) : espaces regroupés, bords retirés, majuscules.
 *
 * Statuts de traduction_titres.csv :
 *   - client          : traduction du fichier client, appliquée en base ;
 *   - attente_jerome  : traduction ambiguë, la planche garde son titre actuel
 *                       tant que choix_jerome.csv n'est pas rempli ;
 *   - provisoire      : titre absent du fichier client, titre Alfred conservé.
 * Une ligne de choix_jerome.csv dont la colonne « choix » est remplie l'emporte
 * sur tout le reste, et rend le titre applicable en base.
 *
 * Classe pure (aucune dépendance PrestaShop) : testable en CLI.
 */
class MsMicroficheTitles
{
    const ST_CLIENT   = 'client';
    const ST_PENDING  = 'attente_jerome';
    const ST_PROVISIONAL = 'provisoire';

    /** @var array<string, array{titre_en:string, nom_fr:string, statut:string, applicable:bool, source:string}> */
    private $entries = [];

    /** @var self|null */
    private static $instance;

    public function __construct(?string $tablePath = null, ?string $choicesPath = null)
    {
        $dir         = __DIR__ . '/../data/titres_fr/';
        $tablePath   = $tablePath ?? $dir . 'traduction_titres.csv';
        $choicesPath = $choicesPath ?? $dir . 'choix_jerome.csv';

        foreach (self::readCsv($tablePath) as $r) {
            $en = (string) ($r['titre_en'] ?? '');
            $fr = trim((string) ($r['nom_fr'] ?? ''));
            $st = trim((string) ($r['statut'] ?? ''));
            if (self::key($en) === '' || $fr === '') {
                continue;
            }
            $this->entries[self::key($en)] = [
                'titre_en'   => $en,
                'nom_fr'     => $fr,
                'statut'     => $st,
                'applicable' => $st === self::ST_CLIENT,
                'source'     => $st,
            ];
        }

        if (is_file($choicesPath)) {
            foreach (self::readCsv($choicesPath) as $r) {
                $en     = (string) ($r['titre_en'] ?? '');
                $choice = trim((string) ($r['choix'] ?? ''));
                if (self::key($en) === '' || $choice === '') {
                    continue;
                }
                $this->entries[self::key($en)] = [
                    'titre_en'   => $en,
                    'nom_fr'     => $choice,
                    'statut'     => self::ST_CLIENT,
                    'applicable' => true,
                    'source'     => 'choix_jerome',
                ];
            }
        }
    }

    public static function instance(): self
    {
        return self::$instance ?? (self::$instance = new self());
    }

    /** Clé de rapprochement : espaces regroupés, bords retirés, majuscules. */
    public static function key(string $en): string
    {
        $en = preg_replace('/\s+/u', ' ', $en);
        return mb_strtoupper(trim((string) $en), 'UTF-8');
    }

    /**
     * Titre français pour une NOUVELLE planche (tout statut : mieux vaut le titre
     * provisoire ou en attente que l'anglais). null si le titre est inconnu.
     */
    public function forNewPlate(string $en): ?string
    {
        $e = $this->entries[self::key($en)] ?? null;
        return $e ? $e['nom_fr'] : null;
    }

    /**
     * Titre français à APPLIQUER aux planches existantes : seulement le fichier
     * client et les choix de Jérôme. null = ne pas toucher.
     */
    public function toApply(string $en): ?string
    {
        $e = $this->entries[self::key($en)] ?? null;
        return ($e && $e['applicable']) ? $e['nom_fr'] : null;
    }

    /** @return array<string, array{titre_en:string, nom_fr:string, statut:string, applicable:bool, source:string}> */
    public function all(): array
    {
        return $this->entries;
    }

    /** @return array<int, array<string,string>> lignes indexées par l'en-tête */
    private static function readCsv(string $path): array
    {
        if (!is_file($path) || ($fh = fopen($path, 'rb')) === false) {
            throw new RuntimeException('Table de traduction introuvable : ' . basename($path));
        }
        $rows   = [];
        $header = null;
        while (($line = fgetcsv($fh, 0, ';', '"', '\\')) !== false) {
            if ($header === null) {
                $line[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string) $line[0]);
                $header  = array_map('trim', $line);
                continue;
            }
            if ($line === [null] || count($line) < 2) {
                continue;
            }
            $rows[] = array_combine($header, array_pad(array_slice($line, 0, count($header)), count($header), ''));
        }
        fclose($fh);
        return $rows;
    }
}
