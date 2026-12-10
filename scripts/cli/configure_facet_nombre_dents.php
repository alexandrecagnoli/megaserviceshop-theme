<?php
/**
 * Ajoute la facette « Nombre de dents » (caractéristique 56) au menu de gauche
 * de « Chaînes et couronnes » (793) et de ses sous-catégories.
 * ==============================================
 *
 * Demande du 10/12/2026 (/793-chaines-et-couronnes). La caractéristique existe
 * déjà et couvre 107 des 111 couronnes (794) ; elle n'était simplement posée
 * dans ps_layered_category d'aucune catégorie.
 *
 * Placée juste après « Prix » (avant Motorisation / Matière / Type de pièce) :
 * les filtres suivants sont décalés d'un cran. Sur une sous-catégorie sans
 * aucune valeur (ex. 868 Chaînes), ps_facetedsearch masque d'office le bloc.
 *
 * Idempotent : une catégorie qui a déjà la facette n'est pas modifiée.
 * propagate_facets.php n'écrit que dans les catégories SANS configuration : il ne
 * retire pas ces lignes. En revanche, ré-enregistrer un modèle de filtres en
 * back-office reconstruit ps_layered_category : rejouer alors ce script.
 *
 * Usage (en SSH) :
 *   php scripts/cli/configure_facet_nombre_dents.php            # simulation
 *   php scripts/cli/configure_facet_nombre_dents.php --apply    # applique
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

const ID_FEATURE_DENTS = 56;
const ROOT_CATEGORY    = 793;

$name = $db->getValue("SELECT name FROM {$pref}feature_lang WHERE id_feature=" . ID_FEATURE_DENTS
    . ' AND id_lang=' . (int) Configuration::get('PS_LANG_DEFAULT'));
if ($name === false) { fwrite(STDERR, 'Caractéristique ' . ID_FEATURE_DENTS . " absente.\n"); exit(1); }

$root = $db->getRow("SELECT nleft, nright FROM {$pref}category WHERE id_category=" . ROOT_CATEGORY);
if (!$root) { fwrite(STDERR, 'Catégorie ' . ROOT_CATEGORY . " absente.\n"); exit(1); }
$cats = array_map('intval', array_column($db->executeS(
    "SELECT id_category FROM {$pref}category WHERE nleft >= " . (int) $root['nleft']
    . ' AND nright <= ' . (int) $root['nright'] . ' ORDER BY nleft'
) ?: [], 'id_category'));

echo ($apply ? '=== APPLICATION ===' : '=== DRY-RUN (aucune écriture) ===') . "\n";
echo "Facette : « $name » (id_feature " . ID_FEATURE_DENTS . ")\n";

$changed = 0;
foreach ($cats as $idCat) {
    $rows = $db->executeS("SELECT type, id_value, position FROM {$pref}layered_category
        WHERE id_category=$idCat AND id_shop=$idShop AND controller='category' ORDER BY position") ?: [];
    if (!$rows) { echo "  $idCat : aucune facette configurée — ignorée.\n"; continue; }

    $already = array_filter($rows, function ($r) {
        return $r['type'] === 'id_feature' && (int) $r['id_value'] === ID_FEATURE_DENTS;
    });
    if ($already) { echo "  $idCat : déjà présente — rien à faire.\n"; continue; }

    // Juste après « Prix » ; à défaut, en dernier.
    $pos = (int) max(array_column($rows, 'position')) + 1;
    foreach ($rows as $r) {
        if ($r['type'] === 'price') { $pos = (int) $r['position'] + 1; }
    }
    echo "  $idCat : ajout en position $pos (" . count($rows) . " facettes existantes)\n";
    $changed++;

    if ($apply) {
        $db->execute("UPDATE {$pref}layered_category SET position = position + 1
            WHERE id_category=$idCat AND id_shop=$idShop AND controller='category' AND position >= $pos");
        $db->insert('layered_category', [
            'id_shop' => $idShop, 'controller' => 'category', 'id_category' => $idCat,
            'id_value' => ID_FEATURE_DENTS, 'type' => 'id_feature', 'position' => $pos,
            'filter_type' => 0, 'filter_show_limit' => 0,
        ]);
    }
}
printf("Catégories modifiées : %d / %d\n", $changed, count($cats));

if (!$apply) { echo "\nDry-run terminé. --apply après feu vert.\n"; exit(0); }

$db->execute("TRUNCATE TABLE {$pref}layered_filter_block");
Tools::clearSmartyCache();
if (function_exists('exec')) { @exec('rm -rf ' . escapeshellarg(_PS_ROOT_DIR_ . '/var/cache/prod') . '/*'); }
echo "Cache facettes purgé + cache prod vidé.\n";
