<?php
/**
 * Configure les facettes (ps_facetedsearch) sur les branches restées sans aucun filtre.
 * ==============================================
 *
 * Après configure_facets_533.php + propagate_facets.php (01/12/2026), 20 catégories
 * n'avaient aucun ancêtre configuré, donc aucun menu de gauche :
 *   - 560 Kits pièces de rechange d'origine et ses 13 kits ;
 *   - 372 Entretien & consommables et ses 6 sous-catégories ;
 *   - 495 Promotion ;
 *   - 382 Pièces détachées WP et 383 Produits WP (intermédiaires, hors propagation).
 *
 * On pose sur 560 et 372 le jeu de base PowerParts (Catégories, Disponibilité,
 * Sélections, Marque, Prix) ; leurs feuilles en héritent ensuite via
 * propagate_facets.php (sans « Catégories », règle du 08/10). Promotion, feuille
 * de niveau 2 sans ancêtre utile, reçoit directement le jeu sans « Catégories ».
 *
 * Idempotent. Dry-run par défaut, --apply ensuite, puis rejouer propagate_facets.php --apply.
 *
 * ⚠️ Un ré-enregistrement d'un modèle de filtres en back-office reconstruit
 * ps_layered_category pour ses catégories : rejouer alors ce script et propagate_facets.php.
 *
 * Usage :
 *   php scripts/cli/configure_facets_kits_entretien.php
 *   php scripts/cli/configure_facets_kits_entretien.php --apply
 */
if (PHP_SAPI !== 'cli') { fwrite(STDERR, "CLI uniquement.\n"); exit(1); }
$apply = in_array('--apply', $argv, true);

$dir = __DIR__; $configPath = null;
for ($i = 0; $i < 15; ++$i) {
    $c = $dir . '/config/config.inc.php';
    if (is_file($c)) { $configPath = $c; break; }
    $p = dirname($dir); if ($p === $dir) { break; } $dir = $p;
}
if (!$configPath) { fwrite(STDERR, "config.inc.php introuvable.\n"); exit(1); }
define('_PS_ADMIN_DIR_', dirname($configPath) . '/admin');
require_once $configPath;
$db = Db::getInstance(); $pref = _DB_PREFIX_;
$idShop = (int) Configuration::get('PS_SHOP_DEFAULT') ?: 1;

$BASE = [['availability', ''], ['extras', ''], ['manufacturer', ''], ['price', '']];
$WITH_CATEGORY = array_merge([['category', '']], $BASE);

$targets = [
    560 => $WITH_CATEGORY, // Kits pièces de rechange d'origine
    372 => $WITH_CATEGORY, // Entretien & consommables
    495 => $BASE,          // Promotion (feuille sans ancêtre configuré)
];

// 382 Pièces détachées WP et 383 Produits WP : intermédiaires (elles ont des enfants),
// donc ignorées par propagate_facets.php. Elles reprennent la configuration complète
// de leur parent 332 Suspensions WP (Catégories compris).
$wpParent = $db->executeS("SELECT type, id_value FROM {$pref}layered_category WHERE id_category=332 ORDER BY position") ?: [];
$wpFilters = array_map(function ($r) { return [$r['type'], $r['id_value'] === null ? '' : (string) $r['id_value']]; }, $wpParent);
if ($wpFilters) {
    $targets[382] = $wpFilters;
    $targets[383] = $wpFilters;
}

echo ($apply ? "=== APPLICATION ===" : "=== DRY-RUN (aucune écriture) ===") . "\n";
$toAdd = 0; $exists = 0;
foreach ($targets as $idCat => $filters) {
    if (!$db->getValue("SELECT 1 FROM {$pref}category WHERE id_category=" . (int) $idCat)) {
        echo "Catégorie $idCat absente — ignorée.\n";
        continue;
    }
    $pos = 1;
    foreach ($filters as [$type, $val]) {
        $has = (bool) $db->getValue("SELECT 1 FROM {$pref}layered_category WHERE id_category=" . (int) $idCat
            . " AND type=\"" . pSQL($type) . "\" AND " . ($val === '' ? "(id_value IS NULL OR id_value='')" : "id_value=\"" . pSQL($val) . "\""));
        if ($has) { $exists++; $pos++; continue; }
        if ($apply) {
            $db->insert('layered_category', [
                'id_shop' => $idShop, 'controller' => 'category', 'id_category' => (int) $idCat,
                'id_value' => ($val === '' ? null : (int) $val), 'type' => $type, 'position' => $pos,
                'filter_type' => 0, 'filter_show_limit' => 0,
            ], false, true, Db::INSERT_IGNORE);
        }
        $toAdd++; $pos++;
    }
    echo "Catégorie $idCat : " . count($filters) . " filtres visés\n";
}
printf("Filtres à ajouter : %d | déjà présents : %d\n", $toAdd, $exists);

if (!$apply) { echo "\nDry-run terminé. --apply après feu vert.\n"; exit(0); }

$db->execute("TRUNCATE TABLE {$pref}layered_filter_block");
Tools::clearSmartyCache();
if (function_exists('exec')) { @exec('rm -rf ' . escapeshellarg(_PS_ROOT_DIR_ . '/var/cache/prod') . '/*'); }
echo "Cache facettes purgé + cache prod vidé. Rejouer maintenant propagate_facets.php --apply.\n";
