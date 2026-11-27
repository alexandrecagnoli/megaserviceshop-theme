<?php
/**
 * Fait parler FTPS au module ba_importer (profil d'import « MAJ_CONSTRUCTEUR »).
 * ==============================================
 *
 * ftp1.ktm.com exige FTPS (« 530 Policy requires SSL » en FTP clair). ba_importer v1.1.33
 * appelle ftp_connect() — FTP en clair — à deux endroits, sans journaliser l'échec : l'import
 * manuel affichait « notftp » et l'import automatique échouait en silence.
 *
 * Ce script remplace ces deux appels par ftp_ssl_connect(), avec repli sur ftp_connect() si le
 * serveur n'offre pas TLS. Il étouffe aussi l'avertissement « SSL_read on shutdown » que PHP émet
 * à ftp_close() avec un serveur IIS : inoffensif, mais affiché en mode dev il perturbe les
 * redirections du back-office. Le module est un produit tiers absent du dépôt : une mise à jour
 * l'écrase, il faut alors REJOUER ce script (idempotent).
 *
 * Usage (en SSH, depuis la racine PrestaShop ou n'importe où dessous) :
 *   /opt/plesk/php/8.2/bin/php scripts/cli/patch_ba_importer_ftps.php --check   # état, sans écrire
 *   /opt/plesk/php/8.2/bin/php scripts/cli/patch_ba_importer_ftps.php           # applique
 *   /opt/plesk/php/8.2/bin/php scripts/cli/patch_ba_importer_ftps.php --revert  # restaure l'original
 *
 * Sauvegarde : <fichier>.bak-avant-ftps, créée une seule fois (jamais écrasée).
 */

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "Ce script s'exécute en ligne de commande uniquement.\n");
    exit(1);
}

$mode = in_array('--check', $argv, true) ? 'check' : (in_array('--revert', $argv, true) ? 'revert' : 'apply');

$dir = __DIR__;
$root = null;
for ($i = 0; $i < 15; ++$i) {
    if (is_dir($dir . '/modules/ba_importer')) {
        $root = $dir;
        break;
    }
    $parent = dirname($dir);
    if ($parent === $dir) {
        break;
    }
    $dir = $parent;
}
if (!$root) {
    fwrite(STDERR, "modules/ba_importer introuvable en remontant depuis " . __DIR__ . "\n");
    exit(1);
}

const PATCH_MARK = '/* MSS-FTPS */';
const PATCH_OLD  = 'ftp_connect($ftp_server, $ftp_user_port)';
const PATCH_NEW  = '(@ftp_ssl_connect($ftp_server, $ftp_user_port) ?: ftp_connect($ftp_server, $ftp_user_port)) ' . PATCH_MARK;

$files = [
    $root . '/modules/ba_importer/ba_importer.php',
    $root . '/modules/ba_importer/classes/autoimport.php',
];

$status = 0;
foreach ($files as $file) {
    $rel = str_replace($root . '/', '', $file);
    if (!is_file($file)) {
        fwrite(STDERR, "✗ $rel introuvable\n");
        $status = 1;
        continue;
    }
    $src     = (string) file_get_contents($file);
    $bak     = $file . '.bak-avant-ftps';
    $patched = strpos($src, PATCH_MARK) !== false;
    $closeTodo = preg_match_all('/(?<!@)ftp_close\(\$conn_id\)/', $src);

    if ($mode === 'check') {
        printf("%s : connexion %s ; ftp_close à étouffer : %d\n", $rel,
            $patched ? 'FTPS (patchée)' : (substr_count($src, PATCH_OLD) . ' appel(s) en clair'), $closeTodo);
        continue;
    }

    if ($mode === 'revert') {
        if (!is_file($bak)) {
            echo "- $rel : pas de sauvegarde, rien à restaurer\n";
            continue;
        }
        copy($bak, $file);
        echo "✓ $rel restauré depuis la sauvegarde\n";
        continue;
    }

    $new = $src;
    if (!$patched) {
        // Garde-fou : un seul appel attendu par fichier. Autre chose = version différente du module.
        if (substr_count($src, PATCH_OLD) !== 1) {
            fwrite(STDERR, "✗ $rel : " . substr_count($src, PATCH_OLD) . " appel(s) trouvé(s), 1 attendu — module modifié ? Rien écrit.\n");
            $status = 1;
            continue;
        }
        $new = str_replace(PATCH_OLD, PATCH_NEW, $new);
    }
    $new = (string) preg_replace('/(?<!@)ftp_close\(\$conn_id\)/', '@ftp_close($conn_id)', $new);

    if ($new === $src) {
        echo "= $rel déjà patché\n";
        continue;
    }
    if (!is_file($bak) && !copy($file, $bak)) {
        fwrite(STDERR, "✗ $rel : sauvegarde impossible\n");
        $status = 1;
        continue;
    }
    file_put_contents($file, $new);

    // Vérification de syntaxe : en cas d'erreur, on remet l'original.
    $out = [];
    exec(escapeshellarg(PHP_BINARY) . ' -l ' . escapeshellarg($file) . ' 2>&1', $out, $rc);
    if ($rc !== 0) {
        file_put_contents($file, $src);
        fwrite(STDERR, "✗ $rel : erreur de syntaxe après patch, fichier remis dans son état précédent\n");
        $status = 1;
        continue;
    }
    echo "✓ $rel patché (sauvegarde de l'original : " . basename($bak) . ")\n";
}

exit($status);
