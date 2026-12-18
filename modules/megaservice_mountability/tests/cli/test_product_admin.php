<?php
/**
 * Tests purs de l'onglet Montabilité de la fiche produit.
 *   php modules/megaservice_mountability/tests/cli/test_product_admin.php
 */
if (!defined('_PS_VERSION_')) {
    define('_PS_VERSION_', '8.2.0');
}
require_once __DIR__ . '/../../classes/MsMountabilityProductAdmin.php';

$fail = 0; $total = 0;
function check($label, $actual, $expected)
{
    global $fail, $total; ++$total;
    if ($actual === $expected) { printf("  ✓ %s\n", $label); return; }
    ++$fail;
    printf("  ✗ %s\n      attendu : %s\n      obtenu  : %s\n", $label, var_export($expected, true), var_export($actual, true));
}

echo "\nPlages d'années\n";
check('suite continue', MsMountabilityProductAdmin::yearRanges([2019, 2020, 2021]), '2019–2021');
check('trous', MsMountabilityProductAdmin::yearRanges([2024, 2019, 2020, 2021, 2026]), '2019–2021, 2024, 2026');
check('année seule', MsMountabilityProductAdmin::yearRanges([2023]), '2023');
check('doublons et 0 ignorés', MsMountabilityProductAdmin::yearRanges([2020, 2020, 0, 2021]), '2020–2021');
check('vide', MsMountabilityProductAdmin::yearRanges([]), '');

printf("\n%s  %d/%d assertions OK\n", $fail ? '❌ ÉCHEC' : '✅ SUCCÈS', $total - $fail, $total);
exit($fail ? 1 : 0);
