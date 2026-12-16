<?php
/**
 * Lance un profil ba_importer en ligne de commande, sans navigateur.
 * ==============================================
 *
 * Pourquoi : un import manuel ba_importer passe par le back-office (upload, puis une
 * chaîne d'appels AJAX de 20 lignes). Sur ~50 000 lignes, il faut garder l'onglet ouvert
 * des heures, et une coupure réseau interrompt tout. Ce script fait EXACTEMENT ce que fait
 * le back-office, avec le code du module, sans rien patcher :
 *
 *   load   CSV → table de travail `ps_ba_importer_data_<profil>`, via
 *          Ba_importer::saveDataCsvToDatabase() (même lecture fgetcsv que l'upload BO).
 *          Le fichier est copié dans modules/ba_importer/stories/ (là où le module le lit).
 *
 *   batch  UN lot : rejoue l'appel AJAX du BO (controllers/front/ajax_import.php →
 *          AjaxImport::submitAddDb()) avec les paramètres du profil (ba_step1 = « arr »,
 *          ba_step2 = « select »). Le module termine par `exit` : d'où un processus par lot.
 *          Affiche le JSON du module (status, product_end, array_result).
 *
 *   run    Enchaîne les lots comme views/js/ajax.js (début = 2, puis product_end + 1 tant
 *          que status = 0), chacun dans un processus PHP séparé. Journal dans
 *          var/ba_import_cli/<profil>.log ; reprise possible par --start=N.
 *
 * Usage (SSH, à la racine du site) :
 *   php scripts/cli/run_ba_import.php load  <id_profil> <chemin_csv>
 *   php scripts/cli/run_ba_import.php batch <id_profil> --start=2 --size=5
 *   php scripts/cli/run_ba_import.php run   <id_profil> [--start=N] [--size=200] [--stop-after=N]
 *
 * Écrit en base (c'est un import) : à lancer après sauvegarde. Aucune simulation possible
 * côté module — tester d'abord un petit lot (`batch --size=5`) et vérifier les produits.
 */

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "CLI uniquement.\n");
    exit(1);
}
ini_set('memory_limit', '-1');
set_time_limit(0);

$cmd = $argv[1] ?? '';
$idProfile = (int) ($argv[2] ?? 0);
$opt = static function (string $name, $default = null) use ($argv) {
    foreach ($argv as $a) {
        if (strpos($a, '--' . $name . '=') === 0) {
            return substr($a, strlen($name) + 3);
        }
    }

    return $default;
};
if (!in_array($cmd, ['load', 'batch', 'run'], true) || $idProfile <= 0) {
    fwrite(STDERR, "Usage : run_ba_import.php load|batch|run <id_profil> [...]\n");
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
if (!$configPath) {
    fwrite(STDERR, "config/config.inc.php introuvable\n");
    exit(1);
}
define('_PS_ADMIN_DIR_', dirname($configPath) . '/admin');
require_once $configPath;

$db = Db::getInstance();
$p = _DB_PREFIX_;
$cfg = $db->getRow("SELECT * FROM {$p}ba_importer_config WHERE id_importer_config = " . $idProfile);
if (!$cfg) {
    fwrite(STDERR, "Profil $idProfile introuvable.\n");
    exit(1);
}
$step1 = json_decode($cfg['ba_step1'], true);
$step2 = json_decode($cfg['ba_step2'], true);
$table = 'ba_importer_data_' . $idProfile;

// Contexte équivalent à un employé connecté au BO (le module lit employee_id / shop).
$idEmployee = (int) $opt('employee', 1);
$context = Context::getContext();
$context->employee = new Employee($idEmployee);
$context->shop = new Shop((int) $cfg['id_shop']);
Shop::setContext(Shop::CONTEXT_SHOP, (int) $cfg['id_shop']);

$module = Module::getInstanceByName('ba_importer');
if (!$module) {
    fwrite(STDERR, "Module ba_importer introuvable.\n");
    exit(1);
}

// ───────────────────────────────────────────────────────────────── load
if ($cmd === 'load') {
    $csv = $argv[3] ?? '';
    if (!is_file($csv)) {
        fwrite(STDERR, "CSV introuvable : $csv\n");
        exit(1);
    }
    $name = basename($csv);
    $dest = _PS_MODULE_DIR_ . 'ba_importer/stories/' . $name;
    if (!copy($csv, $dest)) {
        fwrite(STDERR, "Copie impossible vers $dest\n");
        exit(1);
    }
    $_POST['baencode'] = $step1['baencode'];
    $_POST['import_header'] = $step1['import_header'];
    $module->saveDataCsvToDatabase($name, $table, null, $step1['characters_csv']);
    $n = (int) $db->getValue("SELECT COUNT(*) FROM {$p}{$table}");
    $cols = count($db->executeS("SHOW COLUMNS FROM {$p}{$table}"));
    echo "Table {$p}{$table} : $n lignes, $cols colonnes (fichier $name).\n";
    exit(0);
}

// ───────────────────────────────────────────────────────────────── batch
if ($cmd === 'batch') {
    $start = (int) $opt('start', 2);
    $size = max(1, (int) $opt('size', 20));
    require_once _PS_MODULE_DIR_ . 'ba_importer/classes/ajaximport.php';
    // Défaut ba_importer v1.1.33 (TECH_DEBT) : logImport() INSÈRE dans ps_baimporter_logs à chaque
    // étape ; la création d'un produit lit ensuite Insert_ID() (ajaximport.php l.2158) et récupère
    // l'id du JOURNAL, pas celui du produit → produit créé à moitié, données écrites sous un faux id.
    // On neutralise le journal en base, sans toucher au module.
    if (!class_exists('AjaxImportCli', false)) {
        eval('class AjaxImportCli extends AjaxImport { public function logImport($a, $t, $i) { return; } }');
    }
    // --no-categories : ba_importer ne touche plus aux catégories (colonnes 47/48 retirées en mémoire,
    // mode « ajout » : aucune suppression). Les catégories sont posées ensuite par id (script dédié).
    if (in_array('--no-categories', $argv, true)) {
        foreach ($step2 as $k => $v) {
            if (in_array($v, ['main_category', 'category_associated', 'main_category_id', 'category_associated_id'], true)) {
                $step2[$k] = '';
            }
        }
        $step1['update_categories'] = 'more_categories';
    }
    $req = [
        'ajax' => 'true',
        'product_start_import' => $start,
        'select' => $step2,
        'arr' => json_encode($step1),
        'get_id_config' => (string) $idProfile,
        'shop_id' => (int) $cfg['id_shop'],
        'employee_id' => $idEmployee,
        'file_name' => '',      // vide : le module n'efface pas de fichier en fin d'import
        'tokenProducts' => '',
        'demo_mode' => 0,
    ];
    $_POST = $req;
    $_GET = $req;
    if ($opt('rollback', null) !== null || in_array('--rollback', $argv, true)) {
        // Diagnostic : tout le lot tourne dans une transaction annulée à la sortie (le module finit par exit).
        ini_set('display_errors', '1');
        error_reporting(E_ALL);
        Db::getInstance()->execute('SET autocommit = 0');
        Db::getInstance()->execute('START TRANSACTION');
        $diagRefs = array_filter(explode(',', (string) $opt('diag', '')));
        register_shutdown_function(static function () use ($diagRefs) {
            $e = error_get_last();
            if ($e) {
                echo "\n[dernière erreur PHP] {$e['message']} — {$e['file']}:{$e['line']}\n";
            }
            $db = Db::getInstance();
            $p = _DB_PREFIX_;
            foreach ($diagRefs as $ref) { // état DANS la transaction, avant annulation
                $ids = array_column($db->executeS("SELECT id_product FROM {$p}product WHERE reference = '" . pSQL($ref) . "'") ?: [], 'id_product');
                echo "\n[diag $ref] ids produit : " . (implode(',', $ids) ?: 'aucun');
                foreach ($ids as $id) {
                    echo "\n   #$id shop=" . $db->getValue("SELECT COUNT(*) FROM {$p}product_shop WHERE id_product=$id")
                        . ' lang=' . $db->getValue("SELECT COUNT(*) FROM {$p}product_lang WHERE id_product=$id")
                        . ' stock=' . $db->getValue("SELECT COUNT(*) FROM {$p}stock_available WHERE id_product=$id")
                        . ' décl=' . $db->getValue("SELECT COUNT(*) FROM {$p}product_attribute WHERE id_product=$id")
                        . ' catdef=' . $db->getValue("SELECT id_category_default FROM {$p}product_shop WHERE id_product=$id AND id_shop=1")
                        . ' cats=' . implode(',', array_column($db->executeS("SELECT id_category FROM {$p}category_product WHERE id_product=$id ORDER BY id_category") ?: [], 'id_category'))
                        . ' nom=' . $db->getValue("SELECT name FROM {$p}product_lang WHERE id_product=$id AND id_lang=1");
                }
            }
            echo "\n[diag] lignes de journal module ajoutées : " . $db->getValue("SELECT COUNT(*) FROM {$p}baimporter_logs WHERE date_add >= NOW() - INTERVAL 2 MINUTE");
            $db->execute('ROLLBACK');
            echo "\n[ROLLBACK effectué : rien n'a été écrit]\n";
        });
        set_exception_handler(static function ($ex) {
            echo "\n[EXCEPTION] " . get_class($ex) . ' : ' . $ex->getMessage() . ' — ' . $ex->getFile() . ':' . $ex->getLine() . "\n";
        });
    }
    $a = new AjaxImportCli();
    $a->number_add_product = $size;
    $a->submitAddDb(); // affiche le JSON puis exit
    exit(0);
}

// ───────────────────────────────────────────────────────────────── run
$start = (int) $opt('start', 2);
$size = max(1, (int) $opt('size', 200));
$stopAfter = (int) $opt('stop-after', 0);
$total = (int) $db->getValue("SELECT COUNT(*) FROM {$p}{$table}");
$logDir = _PS_ROOT_DIR_ . '/var/ba_import_cli';
@mkdir($logDir, 0700, true);
$log = $logDir . '/' . $idProfile . '.log';
$php = PHP_BINARY;
$self = __FILE__;
$say = static function ($msg) use ($log) {
    $line = '[' . date('Y-m-d H:i:s') . '] ' . $msg . "\n";
    echo $line;
    file_put_contents($log, $line, FILE_APPEND);
};
$say("Profil $idProfile « {$cfg['ba_name_setting']} » · $total lignes en table · début $start · lots de $size");
$batches = 0;
$t0 = microtime(true);
while (true) {
    $tb = microtime(true);
    $out = shell_exec(escapeshellarg($php) . ' ' . escapeshellarg($self) . ' batch ' . $idProfile
        . ' --start=' . $start . ' --size=' . $size . ' --employee=' . $idEmployee
        . (in_array('--no-categories', $argv, true) ? ' --no-categories' : '') . ' 2>&1');
    $jsonStart = strrpos((string) $out, '{"status"');
    $res = $jsonStart !== false ? json_decode(substr($out, $jsonStart), true) : null;
    if (!is_array($res) || !isset($res['product_end'])) {
        $say("✗ Lot à partir de $start : réponse inattendue du module. Reprendre avec --start=$start.");
        file_put_contents($log, "----- sortie brute -----\n" . $out . "\n", FILE_APPEND);
        exit(2);
    }
    foreach ($res['array_result'] ?? [] as $r) {
        $txt = trim(strip_tags(html_entity_decode((string) $r)));
        if ($txt !== '' && stripos($r, 'error') !== false) {
            file_put_contents($log, "   ! $txt\n", FILE_APPEND);
        }
    }
    ++$batches;
    $done = (int) $res['product_end'] - 1;
    $el = microtime(true) - $t0;
    $eta = $done > 0 ? ($el / max(1, $done - ($opt('start', 2) - 1))) * max(0, $total - $done) : 0;
    $say(sprintf('lignes %d → %d / %d · lot %.1f s · écoulé %d min · reste ~%d min',
        $start, $res['product_end'], $total, microtime(true) - $tb, $el / 60, $eta / 60));
    if ((int) $res['status'] === 1) {
        $say('✓ Import terminé.');
        exit(0);
    }
    $start = (int) $res['product_end'] + 1;
    if ($stopAfter > 0 && $batches >= $stopAfter) {
        $say("Arrêt demandé après $batches lot(s). Reprendre avec --start=$start.");
        exit(0);
    }
}
