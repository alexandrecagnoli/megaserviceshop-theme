<?php
/**
 * Garde autour des imports automatiques ba_importer (profils 11 / 14 / 15).
 * ==============================================
 *
 * Pourquoi : ba_importer v1.1.33 écrit des valeurs par défaut sur les champs NON mappés de
 * chaque produit mis à jour (cf. TECH_DEBT.md) :
 *   - `active = 1`            → réactive un produit que nous avons désactivé ;
 *   - `visibility = 'both'`   → annule la visibilité « recherche seule » des archives.
 * Et une ligne mal formée dans le fichier constructeur (ex. HQV ligne 57 800) fige l'import
 * sans aucune trace dans les journaux du module.
 * Choix du 30/11 : ne pas patcher le module (peur des mises à jour). Ce script agit AUTOUR,
 * sans rien modifier dans modules/ba_importer.
 *
 * Trois commandes :
 *
 *   snapshot   Photographie `active` et `visibility` (tables product ET product_shop) dans
 *              var/import_guard/snapshot.tsv. À lancer AVANT les jobs. Refuse si un import
 *              est en cours (on photographierait les écrasements du module).
 *
 *   restore    Compare l'état actuel à la photographie et annule ce que le module a écrasé :
 *                · un flag `active` repassé de 0 à 1       → remis à 0 ;
 *                · une visibilité repassée en « both »     → remise à sa valeur d'avant.
 *              Ne touche QUE ces deux transitions (valeurs par défaut du module) et seulement
 *              pour les produits modifiés depuis la photographie. Une action manuelle qui met
 *              une AUTRE valeur n'est jamais écrasée. Simulation par défaut ; `--apply` écrit.
 *              Frein : refuse si plus de --max produits seraient touchés (défaut 2000).
 *
 *   watch      Détecte un import figé (job en cours dont le compteur ne bouge plus depuis
 *              --stall-min minutes, défaut 15) → code de sortie 2.
 *              `--repair` retire de la table de travail les lignes mal formées (colonnes
 *              décalées : colonne 6 non numérique ou colonne 24 vide — propre au format du
 *              fichier constructeur) ; `--resume` relance ensuite le module (variable
 *              d'environnement MSS_BASIC_AUTH="utilisateur:motdepasse" si la préprod est
 *              protégée ; jamais écrite dans un fichier). Ces deux options écrivent :
 *              elles exigent donc `--apply`.
 *
 * Options : --apply  --max=N  --stall-min=N  --repair  --resume  --force  --quiet
 *           --only=active (restore : ne rétablit QUE `active`, garde la visibilité — pour un import
 *           manuel dont le fichier porte lui-même la colonne Visibilité, ex. catalogue complet)
 *           (--quiet : `watch` n'écrit rien tant que tout va bien — pour que cron n'envoie
 *           un e-mail (MAILTO) qu'en cas d'anomalie)
 *           --snapshot-file=CHEMIN (tests)  --ts=UNIX (tests : date de la photographie)
 *
 * Codes de sortie : 0 ok · 1 erreur · 2 anomalie à traiter (blocage détecté, frein déclenché).
 *
 * Exemple de planification (le cron système est en UTC ; le module planifie en heure de Paris,
 * jobs à 1 h / 2 h / 3 h Paris → fin vers 3 h 15 Paris) — NON installé, à valider :
 *   45 22 * * *      php .../scripts/cli/import_guard.php snapshot
 *   *\/10 22-23,0-2 * * *  php .../scripts/cli/import_guard.php watch
 *   30 2 * * *       php .../scripts/cli/import_guard.php restore --apply
 *
 * Limites connues : une modification manuelle qui pose précisément la valeur par défaut
 * (active = 1 ou visibilité « both ») entre la photographie et la restauration est annulée ;
 * un produit passé en statut 70 pendant la nuit n'est pas basculé en « recherche seule »
 * (le script ne rétablit que l'état d'avant, il ne calcule pas de règle métier).
 */

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "Ce script s'exécute en ligne de commande uniquement.\n");
    exit(1);
}

$cmd = $argv[1] ?? '';
$opt = static function (string $name, $default = null) use ($argv) {
    foreach ($argv as $a) {
        if ($a === '--' . $name) {
            return true;
        }
        if (strpos($a, '--' . $name . '=') === 0) {
            return substr($a, strlen($name) + 3);
        }
    }

    return $default;
};
if (!in_array($cmd, ['snapshot', 'restore', 'watch'], true)) {
    fwrite(STDERR, "Usage : import_guard.php snapshot|restore|watch [--apply] [--max=N] [--stall-min=N] [--repair] [--resume]\n");
    exit(1);
}
$apply = (bool) $opt('apply', false);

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
$p = _DB_PREFIX_;
$idShop = (int) Context::getContext()->shop->id ?: 1;
$guardDir = _PS_ROOT_DIR_ . '/var/import_guard';
$snapFile = (string) $opt('snapshot-file', $guardDir . '/snapshot.tsv');
$now = time();

function say($msg)
{
    echo '[' . date('Y-m-d H:i:s') . '] ' . $msg . "\n";
}

/** Jobs du module en cours (status_imported = 2) + drapeaux globaux. */
function moduleState(Db $db, $p)
{
    $jobs = $db->executeS(
        "SELECT id_importer_config AS id, status_imported AS status, products_imported AS progress
         FROM {$p}ba_cronjobs_importer"
    ) ?: [];
    $running = array_values(array_filter($jobs, static function ($j) {
        return (int) $j['status'] === 2;
    }));

    return [
        'jobs' => $jobs,
        'running' => $running,
        'is_run' => (int) Configuration::getGlobalValue('baautoimpor_is_run'),
        'product_end' => (string) Configuration::getGlobalValue('baautoimpor_product_end'),
        'queue' => (string) Configuration::getGlobalValue('baautoimpor_id_queue'),
    ];
}

/** État courant : une ligne par produit ayant une référence. */
function currentState(Db $db, $p, $idShop)
{
    $rows = $db->executeS(
        "SELECT p.id_product AS id, p.reference AS ref, p.active AS a, ps.active AS sa,
                p.visibility AS v, ps.visibility AS sv, p.date_upd AS upd
         FROM {$p}product p
         JOIN {$p}product_shop ps ON ps.id_product = p.id_product AND ps.id_shop = " . (int) $idShop . "
         WHERE p.reference <> ''"
    ) ?: [];
    $out = [];
    foreach ($rows as $r) {
        $out[(int) $r['id']] = $r;
    }

    return $out;
}

function chunked(array $ids, $size = 500)
{
    return array_chunk(array_map('intval', $ids), $size);
}

// ─────────────────────────────────────────────────────────────── snapshot
if ($cmd === 'snapshot') {
    $st = moduleState($db, $p);
    if (($st['running'] || $st['is_run'] === 1) && !$opt('force', false)) {
        say('✗ Un import est en cours (ou figé) : photographie refusée, elle capturerait les écrasements du module.');
        exit(2);
    }
    if (!is_dir($guardDir) && !@mkdir($guardDir, 0700, true)) {
        fwrite(STDERR, "Impossible de créer $guardDir\n");
        exit(1);
    }
    $cur = currentState($db, $p, $idShop);
    $tmp = $snapFile . '.tmp';
    $fh = fopen($tmp, 'w');
    fwrite($fh, '# ts=' . $now . ' shop=' . $idShop . "\n");
    fwrite($fh, "id\tref\ta\tsa\tv\tsv\n");
    foreach ($cur as $r) {
        fwrite($fh, implode("\t", [$r['id'], str_replace("\t", ' ', $r['ref']), $r['a'], $r['sa'], $r['v'], $r['sv']]) . "\n");
    }
    fclose($fh);
    chmod($tmp, 0600);
    rename($tmp, $snapFile);
    $inactive = count(array_filter($cur, static function ($r) {
        return $r['a'] === '0' || $r['sa'] === '0';
    }));
    $special = count(array_filter($cur, static function ($r) {
        return $r['v'] !== 'both' || $r['sv'] !== 'both';
    }));
    say('✓ Photographie : ' . count($cur) . " produits ($inactive inactifs, $special à visibilité ≠ both) → $snapFile");
    exit(0);
}

// ──────────────────────────────────────────────────────────────── restore
if ($cmd === 'restore') {
    if (!is_file($snapFile)) {
        say("✗ Photographie introuvable ($snapFile) : lancer d'abord « snapshot ».");
        exit(1);
    }
    $snap = [];
    $ts = 0;
    foreach (file($snapFile, FILE_IGNORE_NEW_LINES) as $i => $line) {
        if ($i === 0 && preg_match('/^# ts=(\d+)/', $line, $m)) {
            $ts = (int) $m[1];
            continue;
        }
        if ($i === 1 || $line === '') {
            continue; // en-tête
        }
        $f = explode("\t", $line);
        if (count($f) >= 6) {
            $snap[(int) $f[0]] = ['ref' => $f[1], 'a' => $f[2], 'sa' => $f[3], 'v' => $f[4], 'sv' => $f[5]];
        }
    }
    if ($ts <= 0 || !$snap) {
        say('✗ Photographie illisible.');
        exit(1);
    }
    if ($now - $ts > 12 * 3600 && !$opt('force', false)) {
        say('✗ Photographie trop ancienne (' . round(($now - $ts) / 3600, 1) . ' h) : on ne restaure pas depuis un état périmé (--force pour passer outre).');
        exit(2);
    }
    $st = moduleState($db, $p);
    if ($st['running'] && !$opt('force', false)) {
        say('✗ Un import est encore en cours : restauration refusée (elle serait écrasée par la suite).');
        exit(2);
    }

    if ($opt('ts')) {
        $ts = (int) $opt('ts'); // tests uniquement : après le contrôle de péremption
    }
    // date_upd est stocké à l'heure de PrestaShop (Paris) : on compare en chaînes, dans le même fuseau.
    $tsStr = date('Y-m-d H:i:s', $ts);
    $cur = currentState($db, $p, $idShop);
    $only = (string) $opt('only', '');
    if ($only !== '' && $only !== 'active') {
        say('✗ --only accepte uniquement « active ».');
        exit(1);
    }
    $onlyActive = $only === 'active';
    if ($onlyActive) {
        say('Mode --only=active : seul le flag `active` est restauré, la visibilité n\'est pas touchée.');
    }
    $act = ['a' => [], 'sa' => []];   // flags à remettre à 0
    $vis = ['v' => [], 'sv' => []];   // [valeur => ids]
    $touched = [];
    $examples = ['active' => [], 'visibility' => []];
    foreach ($cur as $id => $r) {
        if (!isset($snap[$id]) || $r['upd'] < $tsStr) {
            continue; // produit nouveau ou non modifié depuis la photographie
        }
        $s = $snap[$id];
        foreach (['a', 'sa'] as $k) {
            if ($s[$k] === '0' && $r[$k] === '1') {
                $act[$k][] = $id;
                $touched[$id] = true;
                if (count($examples['active']) < 10) {
                    $examples['active'][$id] = $r['ref'];
                }
            }
        }
        foreach (['v', 'sv'] as $k) {
            if ($onlyActive) {
                break; // --only=active : la visibilité vient du fichier importé, on la garde
            }
            if ($s[$k] !== 'both' && $r[$k] === 'both') {
                $vis[$k][$s[$k]][] = $id;
                $touched[$id] = true;
                if (count($examples['visibility']) < 10) {
                    $examples['visibility'][$id] = $r['ref'] . ' → ' . $s[$k];
                }
            }
        }
    }
    $nbAct = count(array_unique(array_merge($act['a'], $act['sa'])));
    $nbVis = 0;
    $seen = [];
    foreach ($vis as $byVal) {
        foreach ($byVal as $ids) {
            foreach ($ids as $id) {
                $seen[$id] = true;
            }
        }
    }
    $nbVis = count($seen);
    say("Photographie du " . date('Y-m-d H:i', $ts) . " · produits comparés : " . count($cur));
    say("Réactivés par le module : $nbAct · visibilité écrasée : $nbVis · produits distincts à corriger : " . count($touched));
    foreach ($examples as $k => $list) {
        foreach ($list as $id => $label) {
            echo "   - $k #$id $label\n";
        }
    }
    $max = (int) $opt('max', 2000);
    if (count($touched) > $max && !$opt('force', false)) {
        say("✗ Frein : " . count($touched) . " produits > --max=$max. Photographie probablement périmée ou import anormal : rien n'est écrit.");
        exit(2);
    }
    if (!$touched) {
        say('✓ Rien à corriger.');
        exit(0);
    }
    if (!$apply) {
        say('SIMULATION — rien n\'a été écrit. Relancer avec --apply.');
        exit(0);
    }
    foreach ($act as $k => $ids) {
        $table = $k === 'a' ? "{$p}product" : "{$p}product_shop";
        foreach (chunked($ids) as $chunk) {
            $db->execute("UPDATE $table SET active = 0 WHERE id_product IN (" . implode(',', $chunk) . ')'
                . ($k === 'sa' ? ' AND id_shop = ' . (int) $idShop : ''));
        }
    }
    foreach ($vis as $k => $byVal) {
        $table = $k === 'v' ? "{$p}product" : "{$p}product_shop";
        foreach ($byVal as $value => $ids) {
            foreach (chunked($ids) as $chunk) {
                $db->execute("UPDATE $table SET visibility = '" . pSQL($value) . "' WHERE id_product IN (" . implode(',', $chunk) . ')'
                    . ($k === 'sv' ? ' AND id_shop = ' . (int) $idShop : ''));
            }
        }
    }
    say('✓ Restauré : ' . count($touched) . ' produits.');
    exit(0);
}

// ───────────────────────────────────────────────────────────────── watch
$st = moduleState($db, $p);
$stallMin = max(1, (int) $opt('stall-min', 15));
$stateFile = $guardDir . '/watch.json';
$last = is_file($stateFile) ? (json_decode((string) file_get_contents($stateFile), true) ?: []) : [];
$next = [];
$stalled = [];
foreach ($st['running'] as $j) {
    $id = (string) $j['id'];
    $progress = (string) $j['progress'];
    $since = $now;
    if (isset($last[$id]) && $last[$id]['progress'] === $progress) {
        $since = (int) $last[$id]['since'];
    }
    $next[$id] = ['progress' => $progress, 'since' => $since];
    if ($now - $since >= $stallMin * 60) {
        $stalled[$id] = $now - $since;
    }
    if (!$opt('quiet', false) || $now - $since >= $stallMin * 60) {
        say("Job $id en cours : $progress (inchangé depuis " . round(($now - $since) / 60) . ' min)');
    }
}
if (!is_dir($guardDir)) {
    @mkdir($guardDir, 0700, true);
}
@file_put_contents($stateFile, json_encode($next));
if (!$st['running']) {
    if (!$opt('quiet', false)) {
        say('Aucun import en cours (is_run=' . $st['is_run'] . ', file="' . $st['queue'] . '").');
    }
    exit(0);
}
if (!$stalled) {
    exit(0);
}
foreach ($stalled as $id => $sec) {
    say("✗ BLOCAGE : le job $id n'avance plus depuis " . round($sec / 60) . ' min (is_run=' . $st['is_run']
        . ', reprise à la ligne ' . $st['product_end'] . ').');
    $table = $p . 'ba_importer_data_' . (int) $id;
    $cols = array_column($db->executeS("SHOW COLUMNS FROM `$table`") ?: [], 'Field');
    if (!in_array('6', $cols, true) || !in_array('24', $cols, true)) {
        say("  table de travail $table introuvable ou sans les colonnes 6 et 24 : diagnostic manuel nécessaire.");
        continue;
    }
    $where = "`6` NOT REGEXP '^[0-9]+,[0-9]{2}$' OR `24` IS NULL";
    $bad = $db->executeS("SELECT `2` AS ref, LEFT(`3`, 60) AS nom FROM `$table` WHERE $where LIMIT 20") ?: [];
    $nbBad = (int) $db->getValue("SELECT COUNT(*) FROM `$table` WHERE $where");
    say("  lignes mal formées dans $table : $nbBad");
    foreach ($bad as $r) {
        echo '   - ' . $r['ref'] . ' | ' . $r['nom'] . "\n";
    }
    if ($opt('repair', false)) {
        if (!$apply) {
            say('  SIMULATION — ajouter --apply pour retirer ces lignes.');
            continue;
        }
        $db->execute("DELETE FROM `$table` WHERE $where");
        say('  ✓ ' . $db->Affected_Rows() . ' ligne(s) retirée(s) de la table de travail (recréée à chaque import).');
        if ($opt('resume', false)) {
            $module = Module::getInstanceByName('ba_importer');
            $url = Context::getContext()->shop->getBaseURL(true)
                . 'index.php?controller=autoimport&fc=module&module=ba_importer&batoken=' . $module->cookiekeymodule();
            $ch = curl_init($url);
            curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_TIMEOUT => 10, CURLOPT_UNRESTRICTED_AUTH => true]);
            $auth = getenv('MSS_BASIC_AUTH');
            if ($auth) {
                curl_setopt($ch, CURLOPT_USERPWD, $auth);
            }
            curl_exec($ch);
            say('  Reprise demandée au module (HTTP ' . curl_getinfo($ch, CURLINFO_HTTP_CODE) . ').');
            curl_close($ch);
        } else {
            say('  Reprise : relancer le module (appel horaire habituel) ou ajouter --resume.');
        }
    }
}
exit(2);
