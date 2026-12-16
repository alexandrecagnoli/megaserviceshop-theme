<?php
/**
 * Désactive des produits simples devenus déclinaisons d'un parent variable, avec
 * redirection 301 native vers ce parent.
 * ==============================================
 *
 * « Désactiver » = active = 0 + redirect_type = '301-product' + id_type_redirected = id du
 * parent, sur ps_product ET ps_product_shop. Rien n'est supprimé.
 *
 * Fichier d'entrée (TSV, sans en-tête) : <id_product>\t<référence attendue>\t<référence du parent>
 * Le parent est retrouvé PAR SA RÉFÉRENCE au moment de l'exécution (utile pour les parents
 * créés par un import). Refus ligne par ligne si :
 *   - le produit n'a pas la référence attendue (id faux ou réaffecté) ;
 *   - le parent est introuvable, inactif, ou n'a pas de déclinaison portant la référence du
 *     produit désactivé (on ne redirige que vers un parent qui la vend vraiment).
 *
 * Simulation par défaut ; `--apply` écrit.
 *
 * Usage (SSH) :
 *   php scripts/cli/deactivate_with_301.php liste.tsv
 *   php scripts/cli/deactivate_with_301.php liste.tsv --apply
 */

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "CLI uniquement.\n");
    exit(1);
}
$apply = in_array('--apply', $argv, true);
$file = $argv[1] ?? '';
if (!is_file($file)) {
    fwrite(STDERR, "Fichier introuvable : $file\n");
    exit(1);
}
$dir = __DIR__;
$configPath = null;
for ($i = 0; $i < 15; ++$i) {
    if (is_file($dir . '/config/config.inc.php')) {
        $configPath = $dir . '/config/config.inc.php';
        break;
    }
    $parent = dirname($dir);
    if ($parent === $dir) {
        break;
    }
    $dir = $parent;
}
define('_PS_ADMIN_DIR_', dirname($configPath) . '/admin');
require_once $configPath;
$db = Db::getInstance();
$p = _DB_PREFIX_;

$todo = [];
$errors = 0;
foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
    [$id, $ref, $parentRef] = array_map('trim', explode("\t", $line));
    $id = (int) $id;
    $cur = $db->getRow("SELECT p.reference, ps.active, ps.redirect_type, ps.id_type_redirected
        FROM {$p}product p JOIN {$p}product_shop ps ON ps.id_product = p.id_product AND ps.id_shop = 1
        WHERE p.id_product = $id");
    if (!$cur || $cur['reference'] !== $ref) {
        echo "✗ #$id : référence attendue $ref, trouvée " . ($cur['reference'] ?? 'aucune') . "\n";
        ++$errors;
        continue;
    }
    $par = $db->getRow("SELECT p.id_product, ps.active FROM {$p}product p
        JOIN {$p}product_shop ps ON ps.id_product = p.id_product AND ps.id_shop = 1
        WHERE p.reference = '" . pSQL($parentRef) . "'");
    if (!$par || !(int) $par['active']) {
        echo "✗ #$id $ref : parent $parentRef introuvable ou inactif\n";
        ++$errors;
        continue;
    }
    $sells = (int) $db->getValue("SELECT COUNT(*) FROM {$p}product_attribute
        WHERE id_product = " . (int) $par['id_product'] . " AND reference = '" . pSQL($ref) . "'");
    if (!$sells) {
        echo "✗ #$id $ref : le parent $parentRef #{$par['id_product']} n'a pas de déclinaison $ref\n";
        ++$errors;
        continue;
    }
    $todo[] = [$id, $ref, (int) $par['id_product'], $parentRef, $cur];
}

printf("Mode : %s · à traiter : %d · refusés : %d\n", $apply ? 'APPLICATION' : 'simulation', count($todo), $errors);
foreach ($todo as [$id, $ref, $pid, $pref, $cur]) {
    printf("  #%-6d %-14s actif %s → 0 · redirection %s/%s → 301-product/%d (%s)\n",
        $id, $ref, $cur['active'], $cur['redirect_type'], $cur['id_type_redirected'], $pid, $pref);
}
if ($errors) {
    echo "Des lignes sont refusées : rien n'est écrit tant que la liste n'est pas propre.\n";
    exit(2);
}
if (!$apply) {
    echo "Simulation terminée. --apply pour écrire.\n";
    exit(0);
}
foreach ($todo as [$id, , $pid]) {
    foreach (['product', 'product_shop'] as $t) {
        $db->update($t, ['active' => 0, 'redirect_type' => '301-product', 'id_type_redirected' => $pid],
            "id_product = $id" . ($t === 'product_shop' ? ' AND id_shop = 1' : ''));
    }
}
echo count($todo) . " produit(s) désactivé(s) avec 301.\n";
