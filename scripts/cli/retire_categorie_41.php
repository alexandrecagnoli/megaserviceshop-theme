<?php
/**
 * Retire l'ancienne branche « Accessoires powerparts » (catégorie 41) au profit de
 * « Accessoires moto » (533).
 * ==============================================
 *
 * La reconstruction du 20/11 a basculé PowerParts de la 41 vers la 533 ; la 41 est restée
 * inactive, avec 59 sous-catégories vides et 7 produits désactivés depuis le 04/09. Ces 7
 * produits seraient réactivés par un import `ba_importer` qui garde la 41 dans sa liste de
 * catégories (le module force active = 1 sur tout produit mis à jour, cf. TECH_DEBT).
 *
 * Ce script :
 *   1. rattache chaque produit de l'arborescence 41 à la 533 (catégorie principale comprise),
 *      SANS les réactiver ;
 *   2. retire leurs liens vers l'arborescence 41 (les autres liens, ex. 495 Promotion, restent) ;
 *   3. supprime la catégorie 41 : Category::delete() emporte les sous-catégories, nettoie
 *      groupes, associations, règles de panier et facettes, puis reconstruit l'arbre.
 *
 * SIMULATION par défaut : aucune écriture. `--apply` exige une sauvegarde de moins de 30 min
 * dans backups_db/ (lancer ~/backup_db.sh juste avant) et refuse de continuer si un produit
 * ACTIF est rattaché à l'arborescence (on ne masque jamais un produit en ligne).
 *
 * Usage (SSH) :
 *   /opt/plesk/php/8.2/bin/php scripts/cli/retire_categorie_41.php            # simulation
 *   /opt/plesk/php/8.2/bin/php scripts/cli/retire_categorie_41.php --apply
 */

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "Ce script s'exécute en ligne de commande uniquement.\n");
    exit(1);
}

const OLD_ROOT = 41;
const NEW_ROOT = 533;
const MAX_BACKUP_AGE = 1800;

$apply = in_array('--apply', $argv, true);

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
if (!$configPath) {
    fwrite(STDERR, "config/config.inc.php introuvable\n");
    exit(1);
}
define('_PS_ADMIN_DIR_', dirname($configPath) . '/admin');
require_once $configPath;

$db = Db::getInstance();
$p  = _DB_PREFIX_;

$old = new Category(OLD_ROOT);
$new = new Category(NEW_ROOT);
if (!Validate::isLoadedObject($old)) {
    echo "La catégorie " . OLD_ROOT . " n'existe plus : rien à faire.\n";
    exit(0);
}
if (!Validate::isLoadedObject($new) || !(int) $new->active) {
    fwrite(STDERR, "✗ La catégorie cible " . NEW_ROOT . " est absente ou inactive : abandon.\n");
    exit(1);
}

// Arborescence à retirer (nested set) — la cible n'en fait JAMAIS partie.
$sub = array_map('intval', array_column($db->executeS(
    "SELECT c.id_category FROM {$p}category c
       JOIN {$p}category r ON r.id_category = " . OLD_ROOT . "
      WHERE c.nleft >= r.nleft AND c.nright <= r.nright"
), 'id_category'));
if (in_array(NEW_ROOT, $sub, true)) {
    fwrite(STDERR, "✗ " . NEW_ROOT . " est dans l'arborescence de " . OLD_ROOT . " : abandon.\n");
    exit(1);
}
$in = implode(',', $sub);

$products = $db->executeS(
    "SELECT DISTINCT p.id_product, p.reference, p.active, p.id_category_default
       FROM {$p}product p
      WHERE p.id_category_default IN ($in)
         OR p.id_product IN (SELECT id_product FROM {$p}category_product WHERE id_category IN ($in))
      ORDER BY p.id_product"
);

printf("Catégories à supprimer : %d (racine %d « %s » et ses descendants)\n", count($sub), OLD_ROOT, $old->name[(int) Configuration::get('PS_LANG_DEFAULT')] ?? '');
printf("Produits rattachés : %d\n\n", count($products));

$active = array_filter($products, function ($r) { return (int) $r['active'] === 1; });
if ($active) {
    fwrite(STDERR, "✗ REFUS : produit(s) ACTIF(S) rattaché(s) à l'arborescence — on ne les masque pas :\n");
    foreach ($active as $r) {
        fwrite(STDERR, sprintf("   #%d %s\n", $r['id_product'], $r['reference']));
    }
    exit(1);
}

$nextPos = (int) $db->getValue("SELECT COALESCE(MAX(position), 0) FROM {$p}category_product WHERE id_category = " . NEW_ROOT);
foreach ($products as $r) {
    $id    = (int) $r['id_product'];
    $links = array_column($db->executeS("SELECT id_category FROM {$p}category_product WHERE id_product = $id"), 'id_category');
    $drop  = array_values(array_intersect(array_map('intval', $links), $sub));
    $keep  = array_values(array_diff(array_map('intval', $links), $sub));
    printf("  #%-7d %-14s inactif | principale %d -> %d | retire des catégories [%s] | garde [%s]%s\n",
        $id, $r['reference'], $r['id_category_default'], NEW_ROOT, implode(',', $drop), implode(',', $keep),
        in_array(NEW_ROOT, array_map('intval', $links), true) ? ' | déjà dans ' . NEW_ROOT : ' | + lien ' . NEW_ROOT);
}

if (!$apply) {
    echo "\nSIMULATION — aucune écriture. Relancer avec --apply après une sauvegarde de moins de 30 minutes.\n";
    exit(0);
}

// ---- garde-fou : sauvegarde récente obligatoire
$backups = glob(dirname(_PS_ROOT_DIR_) . '/backups_db/*.sql.gz') ?: [];
$latest  = $backups ? max(array_map('filemtime', $backups)) : 0;
if (!$latest || time() - $latest > MAX_BACKUP_AGE) {
    fwrite(STDERR, "\n✗ REFUS : aucune sauvegarde de moins de 30 minutes dans backups_db/. Lancer ~/backup_db.sh d'abord.\n");
    exit(1);
}
printf("\nSauvegarde de référence : %s (%d min)\n", basename(array_search($latest, array_combine($backups, array_map('filemtime', $backups)))), (int) ((time() - $latest) / 60));

// ---- 1) rattachement à la cible, sans toucher à `active`
$db->execute('START TRANSACTION');
try {
    foreach ($products as $r) {
        $id = (int) $r['id_product'];
        $has = (int) $db->getValue("SELECT COUNT(*) FROM {$p}category_product WHERE id_product = $id AND id_category = " . NEW_ROOT);
        if (!$has) {
            $db->execute("INSERT INTO {$p}category_product (id_category, id_product, position) VALUES (" . NEW_ROOT . ", $id, " . (++$nextPos) . ")");
        }
        $db->execute("UPDATE {$p}product SET id_category_default = " . NEW_ROOT . " WHERE id_product = $id");
        $db->execute("UPDATE {$p}product_shop SET id_category_default = " . NEW_ROOT . " WHERE id_product = $id");
        $db->execute("DELETE FROM {$p}category_product WHERE id_product = $id AND id_category IN ($in)");
    }
    $db->execute('COMMIT');
} catch (Throwable $e) {
    $db->execute('ROLLBACK');
    fwrite(STDERR, "✗ Erreur, rattachement annulé : " . $e->getMessage() . "\n");
    exit(1);
}
echo "✓ " . count($products) . " produit(s) rattaché(s) à " . NEW_ROOT . " (toujours inactifs)\n";

// ---- 2) suppression de la 41 et de ses descendants
$ok = $old->delete();
Tools::clearSmartyCache();
Cache::clean('*');
echo $ok ? "✓ Category::delete() terminé\n" : "✗ Category::delete() a échoué\n";

// ---- 3) vérification
$left = (int) $db->getValue("SELECT COUNT(*) FROM {$p}category WHERE id_category IN ($in)");
$still = (int) $db->getValue("SELECT COUNT(*) FROM {$p}product WHERE active = 1 AND id_product IN (" . implode(',', array_map(function ($r) { return (int) $r['id_product']; }, $products)) . ")");
$lnk  = (int) $db->getValue("SELECT COUNT(*) FROM {$p}category_product WHERE id_category IN ($in)");
printf("Vérification : catégories restantes = %d | liens restants vers l'ancienne arborescence = %d | produits réactivés = %d\n", $left, $lnk, $still);
exit($left === 0 && $lnk === 0 && $still === 0 && $ok ? 0 : 1);
