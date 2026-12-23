<?php
/**
 * Megaservice — Lecture et validation d'un fichier de montabilité.
 *
 * Fonctions PURES (aucun accès base ni PrestaShop) : testables en CLI.
 * Le fichier vient TOUJOURS de l'outil d'export (XML constructeur converti en
 * CSV) : `reference;id_moto;marque`, en-tête obligatoire.
 *
 * Ce qui est contrôlé ici :
 *   - encodage : UTF-8 strict, sinon Windows-1252 (converti, avec avertissement),
 *     sinon refus (fichier binaire) ;
 *   - séparateur : `;`, `,` ou tabulation, détecté sur l'en-tête ;
 *   - en-têtes : `reference` et `id_moto` obligatoires, `marque` facultative ;
 *   - chaque ligne : valeurs non vides, ≤ 64 caractères, marque du référentiel,
 *     marque identique à celle du formulaire quand une marque est choisie.
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

class MsMountabilityCsv
{
    const ENC_UTF8   = 'UTF-8';
    const ENC_CP1252 = 'Windows-1252';

    /** Taille max d'une valeur (colonnes VARCHAR(64) de la table). */
    const MAX_FIELD = 64;

    /** En-têtes reconnus → nom canonique. */
    const HEADER_ALIASES = [
        'reference'            => 'reference',
        'ref'                  => 'reference',
        'id_moto'              => 'id_moto',
        'id_moto_constructeur' => 'id_moto',
        'serial'               => 'id_moto',
        'marque'               => 'marque',
        'brand'                => 'marque',
    ];

    /** Motifs de rejet d'une ligne → libellé affiché. */
    const REASONS = [
        'colonnes'          => 'Nombre de colonnes insuffisant',
        'reference_vide'    => 'Référence vide',
        'serial_vide'       => 'Identifiant moto vide',
        'trop_long'         => 'Valeur de plus de 64 caractères',
        'encodage'          => 'Encodage invalide (ni UTF-8 ni Windows-1252)',
        'marque_inconnue'   => 'Marque hors référentiel (KTM, HQV, GASGAS)',
        'marque_absente'    => 'Marque absente (ni dans le fichier, ni dans le formulaire)',
        'marque_differente' => 'Marque différente de celle du formulaire',
        'entete_repete'     => 'En-tête répété au milieu du fichier',
    ];

    /** Motifs qui interdisent d'appliquer le lot (les autres sont ignorés et signalés). */
    const BLOCKING_REASONS = ['marque_differente', 'marque_absente'];

    /**
     * Encodage d'un échantillon : UTF-8 strict, Windows-1252 par défaut pour un
     * texte non UTF-8, '' si l'échantillon ressemble à du binaire (octet NUL).
     */
    public static function detectEncoding($sample)
    {
        $sample = (string) $sample;
        if (strpos($sample, "\0") !== false) {
            return '';
        }
        // Un échantillon coupé au milieu d'un caractère multi-octets n'est pas
        // une preuve de Latin-1 : on retire jusqu'à 3 octets de fin incomplets.
        for ($cut = 0; $cut <= 3 && strlen($sample) > $cut; ++$cut) {
            if (mb_check_encoding(substr($sample, 0, strlen($sample) - $cut), 'UTF-8')) {
                return self::ENC_UTF8;
            }
        }

        return self::ENC_CP1252;
    }

    /** Retire un BOM UTF-8 en tête de chaîne. */
    public static function stripBom($s)
    {
        $s = (string) $s;

        return strncmp($s, "\xEF\xBB\xBF", 3) === 0 ? substr($s, 3) : $s;
    }

    /**
     * Séparateur de la ligne d'en-tête : celui qui découpe en au moins 2 colonnes,
     * le plus fréquent l'emporte. '' si aucun.
     */
    public static function detectDelimiter($headerLine)
    {
        $line = self::stripBom(rtrim((string) $headerLine, "\r\n"));
        $best = '';
        $max  = 0;
        foreach ([';', ',', "\t"] as $d) {
            $n = substr_count($line, $d);
            if ($n > $max) {
                $max  = $n;
                $best = $d;
            }
        }

        return $best;
    }

    public static function delimiterLabel($d)
    {
        return $d === "\t" ? 'tabulation' : ($d === '' ? '?' : $d);
    }

    /**
     * Repère les colonnes utiles dans l'en-tête.
     *
     * @param array<int,string|null> $cols
     * @return array{map:array{reference:int|null,id_moto:int|null,marque:int|null},error:string}
     */
    public static function mapHeader(array $cols)
    {
        $map = ['reference' => null, 'id_moto' => null, 'marque' => null];
        foreach ($cols as $i => $c) {
            $key = strtolower(trim(self::stripBom((string) $c)));
            $key = preg_replace('/[^a-z0-9_]+/', '_', $key);
            $key = trim($key, '_');
            if (isset(self::HEADER_ALIASES[$key])) {
                $canon = self::HEADER_ALIASES[$key];
                if ($map[$canon] === null) {
                    $map[$canon] = (int) $i;
                }
            }
        }

        $missing = [];
        if ($map['reference'] === null) {
            $missing[] = 'reference';
        }
        if ($map['id_moto'] === null) {
            $missing[] = 'id_moto';
        }
        $error = $missing
            ? 'En-tête invalide : colonne(s) manquante(s) ' . implode(', ', $missing)
              . '. Attendu en première ligne : reference;id_moto;marque (lu : « '
              . implode(' | ', array_map('strval', $cols)) . ' »).'
            : '';

        return ['map' => $map, 'error' => $error];
    }

    /**
     * Version de l'outil d'export, si le nom de fichier la porte (« …_v15.csv »,
     * « montabilite_ktm v13b.csv »). '' sinon : l'outil n'écrit pas sa version
     * dans le contenu du fichier.
     */
    public static function toolVersion($filename)
    {
        $base = pathinfo((string) $filename, PATHINFO_FILENAME);
        if (preg_match('/(?:^|[^a-z0-9])v(\d+(?:[._]\d+)*[a-z]?)(?![a-z0-9])/i', $base, $m)) {
            return 'v' . strtolower($m[1]);
        }

        return '';
    }

    /**
     * Valide et normalise une ligne découpée.
     *
     * @param array<int,string|null> $cols        valeurs brutes (encodage source)
     * @param array                  $map         résultat de mapHeader()['map']
     * @param string                 $formMarque  marque du formulaire ('' = aucune)
     * @param string                 $encoding    encodage source détecté
     * @return array{ok:bool,reason:string,row:array{reference:string,id_moto_constructeur:string,marque:string}|null}
     */
    public static function validateRow(array $cols, array $map, $formMarque, $encoding = self::ENC_UTF8)
    {
        $need = max((int) $map['reference'], (int) $map['id_moto']);
        if (count($cols) <= $need) {
            return self::reject('colonnes');
        }

        $vals = [];
        foreach (['reference', 'id_moto', 'marque'] as $k) {
            $i = $map[$k];
            $v = ($i !== null && isset($cols[$i])) ? (string) $cols[$i] : '';
            if ($encoding === self::ENC_CP1252) {
                $v = mb_convert_encoding($v, 'UTF-8', self::ENC_CP1252);
            } elseif (!mb_check_encoding($v, 'UTF-8')) {
                return self::reject('encodage');
            }
            $vals[$k] = trim(self::stripBom($v));
        }

        if ($vals['reference'] === '') {
            return self::reject('reference_vide');
        }
        if ($vals['id_moto'] === '') {
            return self::reject('serial_vide');
        }
        if (strcasecmp($vals['reference'], 'reference') === 0
            || in_array(strtolower($vals['id_moto']), ['id_moto', 'id_moto_constructeur'], true)) {
            return self::reject('entete_repete');
        }
        if (mb_strlen($vals['reference']) > self::MAX_FIELD || mb_strlen($vals['id_moto']) > self::MAX_FIELD) {
            return self::reject('trop_long');
        }

        $form = MsMountabilityImporter::normalizeMarque($formMarque);
        if ($vals['marque'] !== '') {
            $marque = MsMountabilityImporter::normalizeMarque($vals['marque']);
            if ($marque === '') {
                return self::reject(strcasecmp($vals['marque'], 'marque') === 0 ? 'entete_repete' : 'marque_inconnue');
            }
            if ($form !== '' && $marque !== $form) {
                return self::reject('marque_differente');
            }
        } else {
            $marque = $form;
            if ($marque === '') {
                return self::reject('marque_absente');
            }
        }

        return [
            'ok'     => true,
            'reason' => '',
            'row'    => [
                'reference'            => $vals['reference'],
                'id_moto_constructeur' => $vals['id_moto'],
                'marque'               => $marque,
            ],
        ];
    }

    private static function reject($reason)
    {
        return ['ok' => false, 'reason' => $reason, 'row' => null];
    }
}
