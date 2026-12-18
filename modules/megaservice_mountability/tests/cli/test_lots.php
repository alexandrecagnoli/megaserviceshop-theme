<?php
/**
 * Tests d'intégration des lots d'import, sur des TABLES JETABLES
 * (ps_ms_mtest, ps_ms_mtest_lot, ps_ms_mtest_staging), créées puis supprimées.
 * La vraie table ps_ms_mountability n'est jamais lue ni écrite.
 *
 *   php modules/megaservice_mountability/tests/cli/test_lots.php
 */
if (PHP_SAPI !== 'cli') {
    header('HTTP/1.1 403 Forbidden');
    exit;
}
require dirname(__DIR__, 4) . '/config/config.inc.php';
require_once dirname(__DIR__, 2) . '/megaservice_mountability.php';

$fail = 0; $total = 0;
function check($label, $actual, $expected)
{
    global $fail, $total; ++$total;
    if ($actual === $expected) { printf("  ✓ %s\n", $label); return; }
    ++$fail;
    printf("  ✗ %s\n      attendu : %s\n      obtenu  : %s\n", $label, var_export($expected, true), var_export($actual, true));
}

$db  = Db::getInstance();
$t   = MsMountabilitySchema::tables('mtest');
$dir = _PS_ROOT_DIR_ . '/var/ms_mountability_test';
$emp = ['id' => 0, 'name' => 'test CLI'];

// Garde-fou : jamais sur la vraie table.
if (strpos($t['live'], 'mtest') === false) {
    exit("Refus : table de test attendue.\n");
}

function q($sql) { global $db; MsMountabilitySchema::exec($db, $sql); }
function cnt($where = '1') { global $db, $t; return (int) $db->getValue('SELECT COUNT(*) FROM `' . $t['live'] . '` WHERE ' . $where); }
/** Somme de contrôle des lignes (hors date_add et id technique). */
function sum($where = '1')
{
    global $db, $t;
    return $db->getValue('SELECT CONCAT(COUNT(*), ":", COALESCE(BIT_XOR(CRC32(CONCAT_WS("|", `reference`, `id_moto_constructeur`, `marque`, `source`, IFNULL(`id_lot`, 0)))), 0))
                          FROM `' . $t['live'] . '` WHERE ' . $where);
}
function csv($name, $content)
{
    global $dir;
    @mkdir($dir . '/in', 0750, true);
    file_put_contents($dir . '/in/' . $name, $content);
    return $dir . '/in/' . $name;
}
/** Crée, charge et simule un lot. @return array{id:int,sim:array,error:string} */
function lot(MsMountabilityLots $svc, $file, $mode, $marque = '', $manual = false)
{
    global $emp;
    $c = $svc->create($file, basename($file), $mode, $marque, $manual, $emp, false);
    if ($c['error'] !== '') {
        return ['id' => 0, 'sim' => [], 'error' => $c['error']];
    }
    do {
        $r = $svc->loadChunk($c['id_lot'], 3); // tranches de 3 lignes : teste la reprise à l'offset
    } while (!$r['done']);
    return ['id' => $c['id_lot'], 'sim' => $svc->simulate($c['id_lot']), 'error' => $r['error']];
}

// ── Mise en place ───────────────────────────────────────────────────────────
foreach ($t as $tbl) {
    q('DROP TABLE IF EXISTS `' . $tbl . '`');
}
MsMountabilitySchema::ensure($db, $t);
$svc = new MsMountabilityLots($db, $t, $dir);

// Serials réels (un par marque) pour vérifier le comptage des motos inconnues.
$real = [];
foreach (['KTM', 'HQV', 'GASGAS'] as $b) {
    $real[$b] = (string) $db->getValue('SELECT s.`serial` FROM `' . _DB_PREFIX_ . 'ms_moto_serial` s
        JOIN `' . _DB_PREFIX_ . 'ms_moto` m ON m.`id_moto` = s.`id_moto` WHERE m.`marque` = "' . $b . '" ORDER BY s.`serial`');
}
$K = $real['KTM'];
$seed = [];
foreach (['R1', 'R2', 'R3'] as $r) {
    foreach ([$K, 'S2', 'S3'] as $s) {
        $seed[] = "('$r','$s','KTM','2026-10-22 15:49:31','outil_export',NULL)";
    }
}
$seed[] = "('M1','$K','KTM','2026-10-22 15:49:31','manuel_script',NULL)";
$seed[] = "('M1','S2','KTM','2026-10-22 15:49:31','manuel_script',NULL)";
foreach (['H1', 'H2'] as $r) {
    foreach ([$real['HQV'], 'T2'] as $s) {
        $seed[] = "('$r','$s','HQV','2026-10-22 15:51:44','outil_export',NULL)";
    }
}
$seed[] = "('G1','" . $real['GASGAS'] . "','GASGAS','2026-10-22 15:52:05','outil_export',NULL)";
$seed[] = "('322100','$K','KTM','2026-10-22 15:49:31','outil_export',NULL)";
q('INSERT INTO `' . $t['live'] . '` (`reference`,`id_moto_constructeur`,`marque`,`date_add`,`source`,`id_lot`) VALUES ' . implode(',', $seed));

echo "\n0. Reprise de l'existant\n";
$legacy = MsMountabilitySchema::backfillLegacy($db, $t, false, 4);
check('3 lots de reprise (un par marque et date)', count($legacy), 3);
check('toutes les lignes rattachées à un lot', cnt('`id_lot` IS NULL'), 0);
check('source conservée (2 manuel_script)', cnt('`source` = "manuel_script"'), 2);
$total0 = cnt();
check('17 lignes de départ', $total0, 17);

$univBefore = Configuration::get(MsMountability::CONFIG_UNIVERSAL_REFS);
$univIds    = MsMountability::universalProductIds();

echo "\n1. Ajouter, puis relancer le même fichier\n";
$f = csv('ajout.csv', "reference;id_moto;marque\nR1;$K;KTM\nR9;S9;KTM\nR9;S9;KTM\n");
$l = lot($svc, $f, 'add');
check('simulation : 1 ligne à ajouter', $l['sim']['added_net'], 1);
check('simulation : 1 doublon déjà en base', $l['sim']['dups_in_base'], 1);
check('simulation : 1 doublon dans le fichier', $l['sim']['dups_in_file'], 1);
check('simulation : rien à supprimer', $l['sim']['deleted_net'], 0);
check('simulation : la table n\'a pas bougé', cnt(), $total0);
$a = $svc->apply($l['id']);
check('application OK', $a['ok'], true);
check('+1 ligne', cnt(), $total0 + 1);
check('la paire déjà en base garde sa source et son lot', (int) $db->getValue('SELECT `id_lot` FROM `' . $t['live'] . '` WHERE `reference`="R1" AND `id_moto_constructeur`="' . pSQL($K) . '"') !== $l['id'], true);
$l2 = lot($svc, $f, 'add');
check('relance : 0 nouvelle ligne prévue', $l2['sim']['added_net'], 0);
$svc->apply($l2['id']);
check('relance : 0 nouvelle ligne en base', cnt(), $total0 + 1);
$lot = $svc->getLot($l2['id']);
check('historique : total après = total réel', $lot['stats']['after']['total'], cnt());
check('historique : total prévu = total réel', $lot['stats']['sim']['after_expected']['total'], cnt());

echo "\n2. Remplacer par référence\n";
$othersBefore = sum('`reference` <> "R1"');
$f = csv('ref.csv', "reference;id_moto;marque\nR1;$K;KTM\nR1;S7;KTM\n");
$l = lot($svc, $f, 'replace_ref');
check('simulation : 2 supprimées (S2, S3)', $l['sim']['deleted_net'], 2);
check('simulation : 1 ajoutée (S7)', $l['sim']['added_net'], 1);
check('simulation : 1 inchangée', $l['sim']['unchanged'], 1);
$svc->apply($l['id']);
check('R1 a exactement 2 lignes', cnt('`reference` = "R1"'), 2);
check('les autres références sont inchangées', sum('`reference` <> "R1"'), $othersBefore);
check('sauvegarde des 3 lignes supprimées', (int) $svc->getLot($l['id'])['backup_rows'], 3);

echo "\n2b. Remplacer par référence : lignes manuel_script conservées\n";
$f = csv('ref_manuel.csv', "reference;id_moto;marque\nM1;S5;KTM\n");
$l = lot($svc, $f, 'replace_ref');
check('simulation : 0 supprimée (M1 est manuel_script)', $l['sim']['deleted_net'], 0);
$svc->apply($l['id']);
check('M1 : 2 manuelles + 1 nouvelle', cnt('`reference` = "M1"'), 3);

echo "\n3. Remplacer tout KTM\n";
$beforeKtm   = sum();
$otherBrands = sum('`marque` <> "KTM"');
$manual      = sum('`source` = "manuel_script"');
$f = csv('ktm.csv', "reference;id_moto;marque\nR1;$K;KTM\nR2;S2;KTM\nM1;S2;KTM\n");
$l = lot($svc, $f, 'replace_brand', 'KTM');
check('simulation : manuel_script KTM conservées', $l['sim']['manual_kept'], 2);
check('simulation : M1/S2 (manuelle) = doublon ignoré', $l['sim']['dups_in_base'], 1);
$svc->apply($l['id']);
check('HQV et GASGAS inchangées', sum('`marque` <> "KTM"'), $otherBrands);
check('manuel_script inchangées', sum('`source` = "manuel_script"'), $manual);
check('KTM outil_export = 2 lignes du fichier', cnt('`marque` = "KTM" AND `source` = "outil_export"'), 2);
$afterKtm = sum();

echo "\n4. Restauration du dernier lot\n";
$c = $svc->canRestore($l['id']);
check('restaurable', $c['ok'], true);
check('un lot plus ancien ne l\'est pas', $svc->canRestore($l['id'] - 1)['ok'], false);
$r = $svc->restore($l['id'], $emp);
check('restauration OK', $r['ok'], true);
check('table identique à l\'état d\'avant le lot', sum(), $beforeKtm);
check('lot marqué restauré', $svc->getLot($l['id'])['status'], 'restored');

echo "\n5. Remplacer tout KTM, lignes manuel_script incluses\n";
$l = lot($svc, $f, 'replace_brand', 'KTM', true);
$svc->apply($l['id']);
check('il ne reste que les 3 lignes du fichier en KTM', cnt('`marque` = "KTM"'), 3);
check('plus aucune manuel_script', cnt('`source` = "manuel_script"'), 0);
check('HQV et GASGAS toujours inchangées', sum('`marque` <> "KTM"'), $otherBrands);
$svc->restore($l['id'], $emp);

echo "\n6. Panne en pleine écriture\n";
$before = sum();
$f = csv('panne.csv', "reference;id_moto;marque\nZ1;Z1;KTM\n");
$l = lot($svc, $f, 'replace_brand', 'KTM');
$svc->failAfterDelete = static function () { throw new Exception('panne simulée'); };
$a = $svc->apply($l['id']);
$svc->failAfterDelete = null;
check('application refusée', $a['ok'], false);
check('aucune ligne modifiée', sum(), $before);
check('lot en échec', $svc->getLot($l['id'])['status'], 'failed');
check('sauvegarde inutile supprimée', count(glob($dir . '/backups/lot_' . $l['id'] . '_*') ?: []), 0);
$svc->cancel($l['id']);

echo "\n7. Validation du fichier\n";
$l = lot($svc, csv('mauvaise_marque.csv', "reference;id_moto;marque\nR1;$K;KTM\nH9;T9;HQV\n"), 'replace_brand', 'KTM');
check('ligne d\'une autre marque : blocage', count($l['sim']['blocking']), 1);
check('application refusée', $svc->apply($l['id'])['ok'], false);
$svc->cancel($l['id']);
check('« Remplacer tout » sans marque refusé', strpos(lot($svc, csv('x.csv', "reference;id_moto;marque\nA;B;KTM\n"), 'replace_brand')['error'], 'exige une marque') !== false, true);
check('mode absent refusé', lot($svc, csv('x.csv', "reference;id_moto;marque\nA;B;KTM\n"), '')['error'] !== '', true);
check('en-tête faux refusé', strpos(lot($svc, csv('h.csv', "ref_produit;moto;marque\nA;B;KTM\n"), 'add')['error'], 'En-tête invalide') === 0, true);
check('fichier vide refusé', lot($svc, csv('vide.csv', ''), 'add')['error'], 'Le fichier est vide.');
check('sans colonne marque ni marque choisie : refusé', strpos(lot($svc, csv('nm.csv', "reference;id_moto\nA;B\n"), 'add')['error'], 'colonne « marque »') !== false, true);
$l = lot($svc, csv('latin1.csv', "reference,id_moto,marque\r\nSMARTPHONEH\xDCLLE,S8,KTM\r\n"), 'add');
check('Windows-1252 + virgule + CRLF : 1 ligne', $l['sim']['added_net'], 1);
check('avertissement d\'encodage', count(array_filter($l['sim']['warnings'], static function ($w) { return strpos($w, 'Windows-1252') !== false; })), 1);
$svc->apply($l['id']);
check('référence stockée en UTF-8', cnt('`reference` = "SMARTPHONEHÜLLE"'), 1);
check('universel présent dans le fichier signalé', $l['sim']['universal_in_file'], ['SMARTPHONEHÜLLE']);
$svc->restore($l['id'], $emp);
check('motos inconnues comptées (S8 n\'existe pas)', $l['sim']['serials_unknown'], 1);

echo "\n8. Référence de déclinaison et produits universels\n";
check('322100 (déclinaison) résolue vers le parent 32210X',
    (int) $db->getValue('SELECT pa.`id_product` FROM `' . $t['live'] . '` c JOIN `' . _DB_PREFIX_ . 'product_attribute` pa ON pa.`reference` = c.`reference` WHERE c.`reference` = "322100"'),
    (int) $db->getValue('SELECT `id_product` FROM `' . _DB_PREFIX_ . 'product` WHERE `reference` = "32210X"'));
check('liste universelle inchangée', Configuration::get(MsMountability::CONFIG_UNIVERSAL_REFS), $univBefore);
check('produits universels inchangés', MsMountability::universalProductIds(), $univIds);

echo "\n9. Historique\n";
$h = $svc->history(100);
check('chaque lot a un utilisateur et une date', count(array_filter($h, static function ($x) { return $x['employee_name'] === '' || $x['date_add'] === ''; })), 0);
check('aucun lot resté « en cours »', (int) $db->getValue('SELECT COUNT(*) FROM `' . $t['lot'] . '` WHERE `status` = "applying"'), 0);
check('table de préparation vidée', (int) $db->getValue('SELECT COUNT(*) FROM `' . $t['staging'] . '` s JOIN `' . $t['lot'] . '` l ON l.`id_lot` = s.`id_lot` WHERE l.`status` IN ("applied","cancelled","restored")'), 0);

// ── Nettoyage ───────────────────────────────────────────────────────────────
foreach ($t as $tbl) {
    q('DROP TABLE IF EXISTS `' . $tbl . '`');
}
exec('rm -rf ' . escapeshellarg($dir));

printf("\n%s  %d/%d assertions OK\n", $fail ? '❌ ÉCHEC' : '✅ SUCCÈS', $total - $fail, $total);
exit($fail ? 1 : 0);
