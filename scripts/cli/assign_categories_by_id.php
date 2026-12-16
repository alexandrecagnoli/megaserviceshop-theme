<?php
/**
 * Pose les catégories produit d'après le fichier d'import, UNIQUEMENT par id de catégorie
 * EXISTANTE — aucune création.
 * ==============================================
 *
 * Remplace la gestion des catégories de ba_importer (qui crée des catégories et ajoute Accueil).
 *
 * Entrée (TSV UTF-8, sans en-tête) : <référence produit>\t<Chemin catégorie>\t<Catégories associées>
 *   - référence produit = réf. du produit simple ou du PARENT pour un produit variable ;
 *   - Chemin catégorie (col. 47) → catégorie principale et catégorie par défaut ;
 *   - Catégories associées (col. 48) → chemins séparés par des virgules.
 *
 * Résolution d'un chemin « A/B/C » : niveau par niveau, par NOM sous le parent courant (insensible
 * à la casse, entités HTML décodées). Le 1er niveau est cherché sous Accueil, sinon par nom s'il est
 * unique dans l'arbre (même règle que ba_importer pour « Suspensions WP », « Kits pièces de rechange
 * d'origine »). Chemin introuvable → produit NON modifié et listé dans le rapport.
 *
 * Branche exclue (--exclude=945) : jamais posée ; les associations EXISTANTES vers elle sont
 * conservées (détachement seulement après validation).
 * Accueil (2) : jamais ajouté ni retiré par le mode produit. `--accueil=<fichier>` remplace TOUTES
 * les associations à Accueil par celles du fichier (id_category\tid_product\tposition, relevé du dump
 * d'avant import), positions comprises — c'est ce qui pilote le bloc « produits phares ».
 *
 * --kits=<id> : les chemins de la colonne 48 passant par cette racine sont remplacés par la racine
 *               seule ; ses sous-catégories ne sont jamais posées.
 * --map="chemin=id;…" : correspondance imposée pour la catégorie principale.
 * Options : --refs=a,b (limiter à quelques références) · --apply · --report=<fichier>
 * Sauvegarde des lignes category_product et des catégories par défaut touchées : var/assign_categories/.
 *
 * Usage :
 *   php scripts/cli/assign_categories_by_id.php categories.tsv --exclude=945 [--refs=…] [--apply]
 *   php scripts/cli/assign_categories_by_id.php --accueil=accueil_avant.tsv [--apply]
 */

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "CLI uniquement.\n");
    exit(1);
}
$apply = in_array('--apply', $argv, true);
$opt = static function ($n, $d = null) use ($argv) {
    foreach ($argv as $a) {
        if (strpos($a, "--$n=") === 0) {
            return substr($a, strlen($n) + 3);
        }
    }

    return $d;
};
$args = array_values(array_filter(array_slice($argv, 1), static fn ($a) => strpos($a, '--') !== 0));
$dir = __DIR__;
for ($i = 0; $i < 15 && !is_file($dir . '/config/config.inc.php'); ++$i) {
    $dir = dirname($dir);
}
define('_PS_ADMIN_DIR_', $dir . '/admin');
require_once $dir . '/config/config.inc.php';
$db = Db::getInstance();
$p = _DB_PREFIX_;
$HOME = 2;
$bakDir = _PS_ROOT_DIR_ . '/var/assign_categories';
@mkdir($bakDir, 0700, true);
$stamp = date('Y-m-d_H-i-s');
$sqlRow = static function ($t, array $r) use ($p) {
    return "INSERT IGNORE INTO `{$p}$t` (`" . implode('`,`', array_keys($r)) . '`) VALUES ('
        . implode(',', array_map(static fn ($v) => $v === null ? 'NULL' : "'" . pSQL($v, true) . "'", $r)) . ");\n";
};

// ───────────────────────────── mode Accueil : remise à l'état d'avant import
if ($opt('accueil')) {
    $want = [];
    foreach (file($opt('accueil'), FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $l) {
        [$c, $pid, $pos] = array_map('intval', explode("\t", $l));
        if ($c === $HOME) {
            $want[$pid] = $pos;
        }
    }
    $exists = array_flip(array_map('intval', array_column($db->executeS("SELECT id_product FROM {$p}product_shop WHERE id_shop = 1") ?: [], 'id_product')));
    $keep = array_intersect_key($want, $exists);
    $cur = $db->executeS("SELECT * FROM {$p}category_product WHERE id_category = $HOME") ?: [];
    printf("Accueil : %d associations actuelles → %d attendues (fichier : %d, produits disparus : %d) · %s\n",
        count($cur), count($keep), count($want), count($want) - count($keep), $apply ? 'APPLICATION' : 'simulation');
    $bak = $bakDir . "/accueil_$stamp.sql";
    file_put_contents($bak, implode('', array_map(static fn ($r) => $sqlRow('category_product', $r), $cur)));
    echo "Sauvegarde des associations actuelles : $bak\n";
    if ($apply) {
        $db->delete('category_product', "id_category = $HOME");
        foreach (array_chunk($keep, 1000, true) as $chunk) {
            $vals = [];
            foreach ($chunk as $pid => $pos) {
                $vals[] = "($HOME, $pid, $pos)";
            }
            $db->execute("INSERT INTO {$p}category_product (id_category, id_product, position) VALUES " . implode(',', $vals));
        }
        echo 'Fait : ' . $db->getValue("SELECT COUNT(*) FROM {$p}category_product WHERE id_category = $HOME") . " associations à Accueil.\n";
    }
    exit(0);
}

// ───────────────────────────── mode produits
$file = $args[0] ?? '';
if (!is_file($file)) {
    fwrite(STDERR, "Fichier TSV introuvable.\n");
    exit(1);
}
$exclude = array_filter(array_map('intval', explode(',', (string) $opt('exclude', ''))));
$excluded = [];
foreach ($exclude as $root) {
    $b = $db->getRow("SELECT nleft, nright FROM {$p}category WHERE id_category = $root");
    if ($b) {
        foreach ($db->executeS("SELECT id_category FROM {$p}category WHERE nleft >= {$b['nleft']} AND nright <= {$b['nright']}") as $r) {
            $excluded[(int) $r['id_category']] = true;
        }
    }
}
$norm = static fn ($s) => mb_strtolower(trim(html_entity_decode(html_entity_decode((string) $s, ENT_QUOTES, 'UTF-8'), ENT_QUOTES, 'UTF-8')));
// --kits=945 (décision COPROJ 03/09) : tout chemin de la colonne « Catégories associées » qui passe
// par la racine Kits (« …/Kits de pièces d'origine/<famille> ») est remplacé par la racine seule.
// Les autres chemins de la colonne sont posés normalement, par id existant (jamais de création).
// Les sous-catégories de la racine Kits ne sont jamais posées.
$kitsId = (int) $opt('kits', 0);
$kitsName = $kitsId ? $norm($db->getValue("SELECT name FROM {$p}category_lang WHERE id_category = $kitsId AND id_lang = 1")) : '';
if ($kitsId) {
    $b = $db->getRow("SELECT nleft, nright FROM {$p}category WHERE id_category = $kitsId");
    foreach ($db->executeS("SELECT id_category FROM {$p}category WHERE nleft > {$b['nleft']} AND nright < {$b['nright']}") as $r) {
        $excluded[(int) $r['id_category']] = true;
    }
}
// --map="chemin=id;chemin=id" : correspondances imposées pour la catégorie principale
// (ex. « Outils spéciaux KTM/Panels & Accessories=975 »).
$map = [];
foreach (array_filter(explode(';', (string) $opt('map', ''))) as $pair) {
    [$k, $v] = array_pad(explode('=', $pair, 2), 2, '');
    $map[$norm($k)] = (int) $v;
}
$children = [];
$byName = [];
foreach ($db->executeS("SELECT c.id_category, c.id_parent, cl.name FROM {$p}category c
    JOIN {$p}category_lang cl ON cl.id_category = c.id_category AND cl.id_lang = 1 AND cl.id_shop = 1") as $r) {
    $id = (int) $r['id_category'];
    if (isset($excluded[$id])) {
        continue;
    }
    $children[(int) $r['id_parent']][$norm($r['name'])] = $id;
    $byName[$norm($r['name'])][] = $id;
}
$resolve = static function ($path) use ($children, $byName, $norm, $HOME) {
    $segs = array_values(array_filter(array_map('trim', explode('/', (string) $path)), 'strlen'));
    if (!$segs) {
        return null;
    }
    $cur = $children[$HOME][$norm($segs[0])] ?? null;
    if ($cur === null && count($byName[$norm($segs[0])] ?? []) === 1) {
        $cur = $byName[$norm($segs[0])][0];
    }
    for ($i = 1; $cur !== null && $i < count($segs); ++$i) {
        $cur = $children[$cur][$norm($segs[$i])] ?? null;
    }

    return $cur;
};
$only = array_filter(explode(',', (string) $opt('refs', '')));
$plan = [];
$unresAssoc = [];
$unresolved = [];
$missing = [];
foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $l) {
    [$ref, $main, $assoc] = array_pad(explode("\t", $l), 3, '');
    if ($only && !in_array($ref, $only, true)) {
        continue;
    }
    $pid = (int) $db->getValue("SELECT p.id_product FROM {$p}product p JOIN {$p}product_shop s ON s.id_product = p.id_product AND s.id_shop = 1 WHERE p.reference = '" . pSQL($ref) . "'");
    if (!$pid) {
        $missing[] = $ref;
        continue;
    }
    $mainId = $map[$norm($main)] ?? $resolve($main);
    if (!$mainId) {
        $unresolved[] = [$ref, $main];
        continue;
    }
    $target = [$mainId => true];
    foreach (array_filter(array_map('trim', explode(',', $assoc))) as $a) {
        if ($kitsId && strpos($norm($a), $kitsName) !== false) {
            $target[$kitsId] = true; // « …/Kits de pièces d'origine/<famille> » → racine Kits seule
            continue;
        }
        $aid = $resolve($a);
        if ($aid) {
            $target[$aid] = true;
        } else {
            $unresAssoc[$a] = ($unresAssoc[$a] ?? 0) + 1; // jamais créée : listée dans le rapport
        }
    }
    $cur = array_map('intval', array_column($db->executeS("SELECT id_category FROM {$p}category_product WHERE id_product = $pid") ?: [], 'id_category'));
    $del = array_values(array_filter($cur, static fn ($c) => $c !== $HOME && !isset($excluded[$c]) && !isset($target[$c])));
    $add = array_values(array_diff(array_keys($target), $cur));
    $def = (int) $db->getValue("SELECT id_category_default FROM {$p}product_shop WHERE id_product = $pid AND id_shop = 1");
    if ($del || $add || $def !== $mainId) {
        $plan[] = compact('ref', 'pid', 'mainId', 'def', 'del', 'add');
    }
}
printf("Mode : %s · produits à modifier : %d · chemin principal introuvable : %d · référence absente : %d\n",
    $apply ? 'APPLICATION' : 'simulation', count($plan), count($unresolved), count($missing));
$sumDel = [];
$sumAdd = [];
foreach ($plan as $x) {
    foreach ($x['del'] as $c) {
        $sumDel[$c] = ($sumDel[$c] ?? 0) + 1;
    }
    foreach ($x['add'] as $c) {
        $sumAdd[$c] = ($sumAdd[$c] ?? 0) + 1;
    }
}
arsort($sumDel);
arsort($sumAdd);
$lbl = static fn ($c) => "#$c " . $db->getValue("SELECT name FROM {$p}category_lang WHERE id_category = $c AND id_lang = 1");
echo 'Liens retirés par catégorie : ' . implode(' · ', array_map(static fn ($c, $n) => $lbl($c) . " ($n)", array_keys($sumDel), $sumDel)) . "\n";
echo 'Liens ajoutés par catégorie : ' . implode(' · ', array_map(static fn ($c, $n) => $lbl($c) . " ($n)", array_keys($sumAdd), $sumAdd)) . "\n";
echo 'Catégorie par défaut modifiée : ' . count(array_filter($plan, static fn ($x) => $x['def'] !== $x['mainId'])) . " produit(s)\n";
foreach (array_slice($plan, 0, 15) as $x) {
    printf("  %-16s #%-6d défaut %d→%d · retirer [%s] · ajouter [%s]\n", $x['ref'], $x['pid'], $x['def'], $x['mainId'], implode(',', $x['del']), implode(',', $x['add']));
}
$report = $opt('report', $bakDir . "/rapport_$stamp.tsv");
file_put_contents($report, "type\tréférence\tchemin\n"
    . implode('', array_map(static fn ($u) => "chemin introuvable\t{$u[0]}\t{$u[1]}\n", $unresolved))
    . implode('', array_map(static fn ($r) => "référence absente\t$r\t\n", $missing))
    . implode('', array_map(static fn ($k, $n) => "catégorie associée introuvable ($n produits)\t\t$k\n", array_keys($unresAssoc), $unresAssoc)));
echo 'Catégories associées introuvables (non créées) : ' . count($unresAssoc) . ' chemin(s), ' . array_sum($unresAssoc) . " lien(s)\n";
echo "Rapport : $report\n";
if (!$apply || !$plan) {
    echo $apply ? "Rien à écrire.\n" : "Simulation. --apply pour écrire.\n";
    exit(0);
}
$bak = '';
foreach ($plan as $x) {
    foreach ($db->executeS("SELECT * FROM {$p}category_product WHERE id_product = {$x['pid']}") ?: [] as $r) {
        $bak .= $sqlRow('category_product', $r);
    }
    $bak .= "UPDATE `{$p}product_shop` SET id_category_default = {$x['def']} WHERE id_product = {$x['pid']} AND id_shop = 1;\n"
        . "UPDATE `{$p}product` SET id_category_default = {$x['def']} WHERE id_product = {$x['pid']};\n";
}
file_put_contents($bakDir . "/produits_$stamp.sql", $bak);
foreach ($plan as $x) {
    if ($x['del']) {
        $db->delete('category_product', "id_product = {$x['pid']} AND id_category IN (" . implode(',', $x['del']) . ')');
    }
    foreach ($x['add'] as $c) {
        $pos = (int) $db->getValue("SELECT IFNULL(MAX(position), 0) + 1 FROM {$p}category_product WHERE id_category = $c");
        $db->execute("INSERT IGNORE INTO {$p}category_product (id_category, id_product, position) VALUES ($c, {$x['pid']}, $pos)");
    }
    $db->execute("UPDATE {$p}product_shop SET id_category_default = {$x['mainId']} WHERE id_product = {$x['pid']} AND id_shop = 1");
    $db->execute("UPDATE {$p}product SET id_category_default = {$x['mainId']} WHERE id_product = {$x['pid']}");
}
echo 'Fait : ' . count($plan) . " produit(s). Sauvegarde : $bakDir/produits_$stamp.sql\n";
