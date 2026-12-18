<?php
/**
 * Tests de la saisie des références universelles (méthode pure, hors PS).
 *   php modules/megaservice_mountability/tests/cli/test_universal.php
 */
if (!defined('_PS_VERSION_')) {
    define('_PS_VERSION_', '8.2.0');
}
if (!class_exists('ObjectModel')) {
    // La classe du module étend ObjectModel : un stub suffit pour la méthode pure.
    abstract class ObjectModel {}
}
require_once __DIR__ . '/../../classes/MsMountability.php';

$fail = 0; $total = 0;
function check($label, $actual, $expected)
{
    global $fail, $total; ++$total;
    if ($actual === $expected) { printf("  ✓ %s\n", $label); return; }
    ++$fail;
    printf("  ✗ %s\n      attendu : %s\n      obtenu  : %s\n", $label, var_export($expected, true), var_export($actual, true));
}

echo "\nparseReferenceList\n";
check('une par ligne', MsMountability::parseReferenceList("A624129910XX\nA626129910XX\nSMARTPHONEHÜLLE"), ['A624129910XX', 'A626129910XX', 'SMARTPHONEHÜLLE']);
check('CRLF, espaces, lignes vides', MsMountability::parseReferenceList("  A624129910XX \r\n\r\n A626129910XX\r\n"), ['A624129910XX', 'A626129910XX']);
check('virgules et points-virgules', MsMountability::parseReferenceList('A1, A2;A3'), ['A1', 'A2', 'A3']);
check('doublons retirés', MsMountability::parseReferenceList("A1\nA1\nA2"), ['A1', 'A2']);
check('vide', MsMountability::parseReferenceList(''), []);
check('null', MsMountability::parseReferenceList(null), []);

printf("\n%d/%d OK\n", $total - $fail, $total);
exit($fail ? 1 : 0);
