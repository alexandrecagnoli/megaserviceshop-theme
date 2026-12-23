<?php
/**
 * Tests de MsMicroficheTitles (table de traduction des titres de planches).
 * Pas d'accès DB. Usage : php modules/megaservice_microfiches/tests/cli/test_titres_fr.php
 */
require_once __DIR__ . '/../../classes/MsMicroficheTitles.php';

$pass = 0; $fail = 0;
function check($label, $actual, $expected)
{
    global $pass, $fail;
    if ($actual === $expected) { $pass++; return; }
    $fail++;
    printf("  [FAIL] %s\n         attendu = %s\n         obtenu  = %s\n", $label, var_export($expected, true), var_export($actual, true));
}

$t = new MsMicroficheTitles();
$all = $t->all();
$byStatus = array_count_values(array_column($all, 'statut'));

// Table versionnée : 82 titres (83 en base moins &nbsp;)
check('82 titres dans la table', count($all), 82);
check('68 titres client', $byStatus['client'] ?? 0, 68);
check('4 titres en attente de Jérôme', $byStatus['attente_jerome'] ?? 0, 4);
check('10 titres provisoires', $byStatus['provisoire'] ?? 0, 10);

// Application aux planches existantes : client uniquement
check('TANK, SEAT appliqué', $t->toApply('TANK, SEAT'), 'Réservoir, selle');
check('clé tolérante (casse, espaces)', $t->toApply('  tank,   seat '), 'Réservoir, selle');
check('doublon stylistique MASK, FENDERS', $t->toApply('MASK, FENDERS'), 'Tête de fourche, garde boue avant');
check('traduction client non corrigée (détaillé)', $t->toApply('FRONT FORK DISASSEMBLED'), 'Fourche, détaillé');
check('exclu FUEL PUMP non appliqué', $t->toApply('FUEL PUMP'), null);
check('exclu INSTRUMENTS / LOCK SYSTEM non appliqué', $t->toApply('INSTRUMENTS / LOCK SYSTEM'), null);
check('provisoire ABS non appliqué', $t->toApply('ABS'), null);
check('&nbsp; non appliqué', $t->toApply('&nbsp;'), null);
check('titre inconnu', $t->toApply('FLUX CAPACITOR'), null);

// Nouvelles planches : tout statut sauf inconnu
check('nouvelle planche FRONT WHEEL', $t->forNewPlate('FRONT WHEEL'), 'Roue avant');
check('nouvelle planche FUEL PUMP (titre actuel conservé)', $t->forNewPlate('FUEL PUMP'), 'Pompe à carburant');
check('nouvelle planche ABS (provisoire)', $t->forNewPlate('ABS'), 'ABS');
check('nouvelle planche &nbsp;', $t->forNewPlate('&nbsp;'), null);

// choix_jerome.csv rempli : l'emporte et devient applicable
$tmp = tempnam(sys_get_temp_dir(), 'choix');
file_put_contents($tmp, "\xEF\xBB\xBFtitre_en;ids_fichier_jerome;propositions_du_fichier;choix\nFUEL PUMP;73, 227;x | y;Pompe à essence\nTHROTTLE BODY;120, 278;x | y;\n");
$t2 = new MsMicroficheTitles(null, $tmp);
check('choix rempli → appliqué', $t2->toApply('FUEL PUMP'), 'Pompe à essence');
check('choix rempli → nouvelles planches', $t2->forNewPlate('FUEL PUMP'), 'Pompe à essence');
check('choix vide → toujours exclu', $t2->toApply('THROTTLE BODY'), null);
check('autres titres inchangés', $t2->toApply('TANK, SEAT'), 'Réservoir, selle');
unlink($tmp);

// choix_jerome.csv versionné : vide (8 points)
$lines = array_filter(file(__DIR__ . '/../../data/titres_fr/choix_jerome.csv', FILE_IGNORE_NEW_LINES));
check('choix_jerome.csv : 8 points', count($lines) - 1, 8);
check('choix_jerome.csv : aucun choix rempli', count(array_filter($lines, function ($l) { return substr($l, -1) !== ';'; })), 1);

printf("\n%s  %d/%d\n", $fail ? 'ÉCHEC' : 'OK', $pass, $pass + $fail);
exit($fail ? 1 : 0);
