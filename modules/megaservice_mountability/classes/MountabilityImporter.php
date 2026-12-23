<?php
/**
 * Megaservice — Import des fichiers de montabilité.
 *
 * Fichier : montabilite_<marque>.csv — séparateur « ; », UTF-8, colonnes
 *   reference ; id_moto ; marque
 * Un fichier par marque, COMPLET par construction (pas de delta).
 * Volumétrie : jusqu'à ~500 000 lignes (KTM).
 *
 * Depuis la v1.1.0, l'écriture passe par MsMountabilityLots (lots, simulation,
 * transaction, sauvegarde). L'ancien import (DELETE de la marque puis INSERT
 * par paquets, sans transaction : une panne laissait la marque vide) est
 * supprimé. Restent ici les normalisations pures, testées en CLI.
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

class MsMountabilityImporter
{
    /**
     * Libellés rencontrés dans les fichiers constructeur → valeur du référentiel
     * `ms_moto.marque` (ENUM KTM / HQV / GASGAS).
     *
     * Sans cette normalisation, les fichiers Husqvarna s'écrivaient en base sous
     * « HUSQVARNA » alors que tout le reste du système dit « HQV ». Conséquences
     * observées en prod : rapport d'import à 0 % (countUnresolved interroge la
     * marque du formulaire), et purge de rechargement inopérante (le DELETE ne
     * percutait aucune ligne). Le front, lui, n'a jamais été touché : il joint
     * sur le serial et ignore la marque.
     */
    const MARQUE_ALIASES = [
        'KTM'       => 'KTM',
        'HQV'       => 'HQV',
        'HUSQVARNA' => 'HQV',
        'HUSKY'     => 'HQV',
        'GASGAS'    => 'GASGAS',
        'GAS GAS'   => 'GASGAS',
        'GAS-GAS'   => 'GASGAS',
        'GG'        => 'GASGAS',
    ];

    /**
     * Ramène un libellé de marque au référentiel, ou '' s'il n'en est pas un.
     *
     * Le '' est ce qui protège la table : l'importer acceptait auparavant
     * n'importe quelle chaîne, si bien que des fichiers au mauvais format (3e
     * colonne = nom de catégorie) ont chargé ~24 900 lignes sous des « marques »
     * telles que « PIÈCES DÉTACHÉES » ou « SUSPENSIONS WP », tronquées à 16
     * caractères par la colonne. Une marque inconnue vaut désormais rejet.
     */
    public static function normalizeMarque($raw)
    {
        $key = strtoupper(trim((string) $raw));
        $key = preg_replace('/\s+/', ' ', $key);

        return isset(self::MARQUE_ALIASES[$key]) ? self::MARQUE_ALIASES[$key] : '';
    }

    /**
     * Valide et normalise une ligne brute (3 colonnes). PURE : aucun accès base,
     * testable en CLI. Retourne null si la ligne est à rejeter.
     *
     * @param array<int,string|null> $raw
     * @return array{reference:string,id_moto_constructeur:string,marque:string}|null
     */
    public static function normalizeRow($raw, $marqueDefault = '')
    {
        if (!is_array($raw) || count($raw) < 2) {
            return null;
        }

        $reference = isset($raw[0]) ? self::stripBom(trim((string) $raw[0])) : '';
        $idMoto    = isset($raw[1]) ? trim((string) $raw[1]) : '';
        // La marque du fichier fait foi si présente, sinon celle du formulaire.
        // Elle est ramenée au référentiel ms_moto : une valeur hors référentiel
        // (nom de catégorie d'un fichier au mauvais format, en-tête résiduel)
        // rend la ligne invalide plutôt que de créer une pseudo-marque en base.
        $marque    = isset($raw[2]) && trim((string) $raw[2]) !== ''
            ? self::normalizeMarque($raw[2])
            : self::normalizeMarque($marqueDefault);

        if ($reference === '' || $idMoto === '' || $marque === '') {
            return null;
        }

        // Garde-fou : une ligne d'en-tête qui aurait échappé au skip (fichier
        // sans BOM standard, casse ou séparateur inattendu) ne doit JAMAIS
        // entrer en base comme donnée. On rejette les valeurs littérales.
        if (strcasecmp($reference, 'reference') === 0
            || strcasecmp($idMoto, 'id_moto') === 0
            || strcasecmp($idMoto, 'id_moto_constructeur') === 0
            || strcasecmp($marque, 'marque') === 0) {
            return null;
        }

        return [
            'reference'            => $reference,
            'id_moto_constructeur' => $idMoto,
            'marque'               => $marque,
        ];
    }

    /**
     * Détecte une ligne d'en-tête `reference;id_moto;marque`, tolérante au BOM
     * UTF-8 et à la casse (compare aux noms de colonnes attendus).
     *
     * @param array<int,string|null> $raw
     */
    private static function looksLikeHeader($raw)
    {
        if (!is_array($raw)) {
            return false;
        }
        $c0 = isset($raw[0]) ? strtolower(self::stripBom(trim((string) $raw[0]))) : '';
        $c1 = isset($raw[1]) ? strtolower(trim((string) $raw[1])) : '';
        $c2 = isset($raw[2]) ? strtolower(trim((string) $raw[2])) : '';

        // La 3e colonne compte aussi : un fichier dont les deux premières
        // colonnes portent des libellés inattendus (« ref;modele;marque ») ne
        // déclenchait aucun des tests ci-dessous et son en-tête entrait en base
        // comme une ligne de données. Constaté en prod : 1 ligne parasite à
        // `marque = 'MARQUE'` parmi 1,95 M — inoffensive, mais elle prouve que
        // reconnaître l'en-tête sur deux colonnes ne suffit pas.
        //
        // On s'en tient à des libellés qu'aucune donnée réelle ne peut porter :
        // élargir à « ref » / « modele » / « moto » ferait rejeter des valeurs
        // légitimes, le gain ne vaut pas ce risque.
        return $c0 === 'reference'
            || $c1 === 'id_moto'
            || $c1 === 'id_moto_constructeur'
            || $c2 === 'marque';
    }

    /** Retire un BOM UTF-8 en tête de chaîne s'il est présent. */
    private static function stripBom($s)
    {
        return strncmp((string) $s, "\xEF\xBB\xBF", 3) === 0 ? substr((string) $s, 3) : (string) $s;
    }
}
