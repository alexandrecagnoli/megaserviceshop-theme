<?php
/**
 * Tests de lecture / validation des fichiers de montabilité (méthodes pures).
 *   php modules/megaservice_mountability/tests/cli/test_csv.php
 */
if (!defined('_PS_VERSION_')) {
    define('_PS_VERSION_', '8.2.0');
}
require_once __DIR__ . '/../../classes/MountabilityImporter.php';
require_once __DIR__ . '/../../classes/MsMountabilityCsv.php';

$fail = 0; $total = 0;
function check($label, $actual, $expected)
{
    global $fail, $total; ++$total;
    if ($actual === $expected) { printf("  ✓ %s\n", $label); return; }
    ++$fail;
    printf("  ✗ %s\n      attendu : %s\n      obtenu  : %s\n", $label, var_export($expected, true), var_export($actual, true));
}

echo "\n1. Encodage\n";
check('UTF-8', MsMountabilityCsv::detectEncoding("reference;id_moto\nSMARTPHONEHÜLLE;F1\n"), 'UTF-8');
check('Windows-1252', MsMountabilityCsv::detectEncoding("reference;id_moto\nSMARTPHONEH\xDCLLE;F1\n"), 'Windows-1252');
check('UTF-8 coupé au milieu d\'un caractère', MsMountabilityCsv::detectEncoding("abc\xC3"), 'UTF-8');
check('binaire refusé', MsMountabilityCsv::detectEncoding("PK\x03\x04\0\0"), '');

echo "\n2. Séparateur\n";
check('point-virgule', MsMountabilityCsv::detectDelimiter("reference;id_moto;marque\r\n"), ';');
check('virgule', MsMountabilityCsv::detectDelimiter('reference,id_moto,marque'), ',');
check('tabulation', MsMountabilityCsv::detectDelimiter("reference\tid_moto\tmarque"), "\t");
check('aucun', MsMountabilityCsv::detectDelimiter('reference'), '');
check('BOM ignoré', MsMountabilityCsv::detectDelimiter("\xEF\xBB\xBFreference;id_moto"), ';');

echo "\n3. En-têtes\n";
$h = MsMountabilityCsv::mapHeader(["\xEF\xBB\xBFReference", 'ID_MOTO', 'Marque', 'libelle_moto']);
check('colonnes repérées (BOM, casse, colonne en trop)', $h['map'], ['reference' => 0, 'id_moto' => 1, 'marque' => 2]);
check('pas d\'erreur', $h['error'], '');
$h = MsMountabilityCsv::mapHeader(['id_moto_constructeur', 'reference']);
check('ordre libre, alias id_moto_constructeur, marque absente', $h['map'], ['reference' => 1, 'id_moto' => 0, 'marque' => null]);
$h = MsMountabilityCsv::mapHeader(['ref_produit', 'moto', 'marque']);
check('en-tête faux : erreur explicite', strpos($h['error'], 'reference, id_moto') !== false, true);

echo "\n4. Lignes\n";
$map = ['reference' => 0, 'id_moto' => 1, 'marque' => 2];
$r = MsMountabilityCsv::validateRow(['322100', 'F8401W5', 'KTM'], $map, '');
check('ligne valide', $r['row'], ['reference' => '322100', 'id_moto_constructeur' => 'F8401W5', 'marque' => 'KTM']);
$r = MsMountabilityCsv::validateRow([' 322100 ', ' F8401W5 ', 'husqvarna'], $map, 'HQV');
check('espaces retirés, alias de marque', $r['row'], ['reference' => '322100', 'id_moto_constructeur' => 'F8401W5', 'marque' => 'HQV']);
check('marque différente du formulaire', MsMountabilityCsv::validateRow(['1', 'F1', 'HQV'], $map, 'KTM')['reason'], 'marque_differente');
check('marque hors référentiel', MsMountabilityCsv::validateRow(['1', 'F1', 'SUSPENSIONS WP'], $map, '')['reason'], 'marque_inconnue');
check('marque vide prise dans le formulaire', MsMountabilityCsv::validateRow(['1', 'F1', ''], $map, 'GASGAS')['row']['marque'], 'GASGAS');
check('marque vide sans formulaire', MsMountabilityCsv::validateRow(['1', 'F1', ''], $map, '')['reason'], 'marque_absente');
check('référence vide', MsMountabilityCsv::validateRow(['', 'F1', 'KTM'], $map, '')['reason'], 'reference_vide');
check('serial vide', MsMountabilityCsv::validateRow(['1', '', 'KTM'], $map, '')['reason'], 'serial_vide');
check('colonnes manquantes', MsMountabilityCsv::validateRow(['1'], $map, '')['reason'], 'colonnes');
check('valeur trop longue', MsMountabilityCsv::validateRow([str_repeat('A', 65), 'F1', 'KTM'], $map, '')['reason'], 'trop_long');
check('en-tête répété', MsMountabilityCsv::validateRow(['reference', 'id_moto', 'marque'], $map, '')['reason'], 'entete_repete');
check('UTF-8 invalide', MsMountabilityCsv::validateRow(["SMARTPHONEH\xDCLLE", 'F1', 'KTM'], $map, '', 'UTF-8')['reason'], 'encodage');
$r = MsMountabilityCsv::validateRow(["SMARTPHONEH\xDCLLE", 'F1', 'KTM'], $map, '', 'Windows-1252');
check('Windows-1252 converti en UTF-8', $r['row']['reference'], 'SMARTPHONEHÜLLE');
check('marque_differente bloquante', in_array('marque_differente', MsMountabilityCsv::BLOCKING_REASONS, true), true);

echo "\n5. Version de l'outil\n";
check('_v15', MsMountabilityCsv::toolVersion('montabilite_ktm_v15.csv'), 'v15');
check('espace v13b', MsMountabilityCsv::toolVersion('montabilite ktm v13b.csv'), 'v13b');
check('v1.2', MsMountabilityCsv::toolVersion('export-v1.2.csv'), 'v1.2');
check('absente', MsMountabilityCsv::toolVersion('montabilite_ktm.csv'), '');
check('pas un faux positif', MsMountabilityCsv::toolVersion('kvm_vente.csv'), '');

printf("\n%s  %d/%d assertions OK\n", $fail ? '❌ ÉCHEC' : '✅ SUCCÈS', $total - $fail, $total);
exit($fail ? 1 : 0);
