<?php
/**
 * Rapport d'exécution d'un import motos (1 CSV).
 *
 * Compte les rows lues / insérées / mises à jour / dédupliquées / skippées,
 * collecte les erreurs SQL et les motos tombées en taxonomie 'Autres'
 * (pour correction manuelle en BO — brief §4.2).
 */
class MotosImportReport
{
    /** @var string */
    public $csvPath;
    /** @var string */
    public $marque;

    /** @var int Rows itérées dans le CSV (toutes, header exclu). */
    public $rowsRead = 0;
    /** @var int Rows ignorées car invalides (bruit HTML, MODELNUMBER manquant, etc.). */
    public $rowsSkipped = 0;
    /** @var int Doublons MODELNUMBER après la 1ère occurrence. */
    public $rowsDeduped = 0;
    /** @var int Nouvelles motos insérées. */
    public $rowsInserted = 0;
    /** @var int Motos existantes mises à jour. */
    public $rowsUpdated = 0;

    /** @var int Serials rattachés à leur moto dans ms_moto_serial (dédupliqués inclus). */
    public $serialsLinked = 0;

    /** @var array<int, array{modelnumber: string, error: string}> */
    public $errors = [];

    /** @var array<int, array{modelnumber: string, core_name: string}> Motos en 'Autres'. */
    public $autresFound = [];

    /**
     * Rows dont la colonne `année` contredit le millésime inscrit dans le nom
     * du modèle. Signalées, jamais corrigées : voir MotosImporter::declaredYear().
     *
     * @var array<int, array{modelnumber: string, annee: int, declared: int}>
     */
    public $yearMismatches = [];

    /**
     * MODELNUMBER retenus par cet import, dédupliqués.
     *
     * Permet au mode remplacement de savoir ce que le fichier NE contient pas :
     * un export devenu européen seulement laisse sinon en base les modèles des
     * autres marchés, toujours actifs et toujours proposés au client.
     *
     * @var array<string, true>
     */
    public $modelnumbers = [];

    /**
     * Clés (modelnumber|couleur) retenues par cet import. Le mode remplacement
     * désactive ce que le fichier ne contient plus, couleur comprise : une
     * couleur retirée d'un modèle ne doit pas rester proposée.
     *
     * @var array<string, true>
     */
    public $modelKeys = [];

    /** @var int Lignes historiques (couleur vide) reprises par une couleur — id_moto conservé. */
    public $legacyClaimed = 0;

    /** @var int Lignes historiques restées sans couleur, désactivées car le modèle est désormais par couleur. */
    public $legacyDeactivated = 0;

    /** @var float */
    private $startedAt;
    /** @var float|null */
    private $finishedAt = null;

    public function __construct(string $csvPath, string $marque)
    {
        $this->csvPath   = $csvPath;
        $this->marque    = $marque;
        $this->startedAt = microtime(true);
    }

    public function incRowsRead(): void     { $this->rowsRead++; }
    public function incRowsSkipped(): void  { $this->rowsSkipped++; }
    public function incRowsDeduped(): void  { $this->rowsDeduped++; }
    public function incRowsInserted(): void { $this->rowsInserted++; }
    public function incRowsUpdated(): void  { $this->rowsUpdated++; }
    public function incSerialsLinked(): void { $this->serialsLinked++; }

    public function addError(string $modelnumber, string $error): void
    {
        $this->errors[] = ['modelnumber' => $modelnumber, 'error' => $error];
    }

    public function addAutres(string $modelnumber, string $coreName): void
    {
        $this->autresFound[] = ['modelnumber' => $modelnumber, 'core_name' => $coreName];
    }

    public function addModelKey(string $modelnumber, string $couleur): void
    {
        $this->modelKeys[$modelnumber . '|' . $couleur] = true;
    }

    public function addLegacyClaimed(int $n): void { $this->legacyClaimed += $n; }

    public function addModelnumber(string $modelnumber): void
    {
        $this->modelnumbers[$modelnumber] = true;
    }

    public function addYearMismatch(string $modelnumber, int $annee, int $declared): void
    {
        $this->yearMismatches[] = [
            'modelnumber' => $modelnumber,
            'annee'       => $annee,
            'declared'    => $declared,
        ];
    }

    public function finish(): void
    {
        $this->finishedAt = microtime(true);
    }

    public function durationMs(): int
    {
        $end = $this->finishedAt ?? microtime(true);
        return (int) (($end - $this->startedAt) * 1000);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'csv'         => basename($this->csvPath),
            'marque'      => $this->marque,
            'read'        => $this->rowsRead,
            'inserted'    => $this->rowsInserted,
            'updated'     => $this->rowsUpdated,
            'deduped'     => $this->rowsDeduped,
            'serials'     => $this->serialsLinked,
            'colors'      => count($this->modelKeys),
            'legacy_claimed'     => $this->legacyClaimed,
            'legacy_deactivated' => $this->legacyDeactivated,
            'skipped'     => $this->rowsSkipped,
            'errors'      => count($this->errors),
            'autres'      => count($this->autresFound),
            'year_mismatches' => count($this->yearMismatches),
            'duration_ms' => $this->durationMs(),
        ];
    }
}
