#!/usr/bin/env php
<?php
declare(strict_types=1);
/**
 * Build a signed website release.
 *   php bin/make-release.php --keygen [--out=keys/]            create Ed25519 keypair (keep the secret key OFFLINE)
 *   php bin/make-release.php --key=release.key [--version=1.1.0] [--out=dist/]
 *   php bin/make-release.php --full [--key=release.key] [--out=dist/]   first-install deployment package
 *       (adds storage/ skeleton + deny rules; signed when a key is supplied, otherwise checksum only)
 * Produces: akdatahub-web-<version>.zip, SHA256SUMS, SHA256SUMS.sig  → upload as GitHub release assets (tag web-v<version>).
 */
if (PHP_SAPI !== 'cli') { exit(1); }
$root = dirname(__DIR__);
require $root . '/app/Services/UpdateService.php';
$o = getopt('', ['keygen', 'key:', 'version::', 'out::', 'root::', 'full']);
$full = isset($o['full']);
$out = rtrim((string)($o['out'] ?? $root . '/dist'), '/');
@mkdir($out, 0775, true);
if (isset($o['keygen'])) {
    $kp = sodium_crypto_sign_keypair();
    file_put_contents("$out/release.key", base64_encode(sodium_crypto_sign_secretkey($kp)));
    chmod("$out/release.key", 0600);
    file_put_contents("$out/release.pub", base64_encode(sodium_crypto_sign_publickey($kp)));
    echo "Secret key: $out/release.key (store offline / as CI secret AKDH_RELEASE_KEY)\nPublic key (paste into Update Manager): " . base64_encode(sodium_crypto_sign_publickey($kp)) . "\n";
    exit(0);
}
$src = rtrim((string)($o['root'] ?? $root), '/');
$keyB64 = getenv('AKDH_RELEASE_KEY') ?: (isset($o['key']) ? trim((string)file_get_contents($o['key'])) : '');
$sk = base64_decode($keyB64, true);
if (($sk === false || strlen($sk) !== SODIUM_CRYPTO_SIGN_SECRETKEYBYTES) && !($full && $keyB64 === '')) { fwrite(STDERR, "Provide --key=<file> or AKDH_RELEASE_KEY (base64 Ed25519 secret key)\n"); exit(1); }
$version = (string)($o['version'] ?? trim((string)file_get_contents("$src/VERSION")));
if (!preg_match('/^\d+\.\d+\.\d+(-[0-9A-Za-z.]+)?$/', $version)) { fwrite(STDERR, "Invalid version\n"); exit(1); }
$zipPath = $full ? "$out/akdatahub-web-$version-deploy.zip" : "$out/akdatahub-web-$version.zip";
$zip = new ZipArchive();
$zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE);
$n = 0;
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($src, FilesystemIterator::SKIP_DOTS));
foreach ($it as $f) {
    $rel = str_replace('\\', '/', substr($f->getPathname(), strlen($src) + 1));
    if (!App\Services\UpdateService::matchesAny($rel, App\Services\UpdateService::ALLOWLIST) || App\Services\UpdateService::matchesAny($rel, App\Services\UpdateService::PROTECTED)) { continue; }
    if ($rel === 'VERSION') { continue; }
    $zip->addFile($f->getPathname(), $rel);
    $n++;
}
$zip->addFromString('VERSION', $version . "\n");
if ($full) {
    // first-install extras (never part of update packages): deny rules + writable storage skeleton
    $zip->addFile("$src/config/.htaccess", 'config/.htaccess');
    $zip->addFile("$src/storage/.htaccess", 'storage/.htaccess');
    foreach (['logs', 'exports', 'backups', 'cache', 'imports', 'updates', 'tmp'] as $d) {
        $zip->addFromString("storage/$d/.gitkeep", '');
    }
}
$zip->close();
$sums = hash_file('sha256', $zipPath) . '  ' . basename($zipPath) . "\n";
$sumsFile = $full ? "$out/SHA256SUMS-deploy" : "$out/SHA256SUMS";
file_put_contents($sumsFile, $sums);
echo "Built $zipPath ($n files + VERSION $version)\n";
if ($sk !== false && strlen($sk) === SODIUM_CRYPTO_SIGN_SECRETKEYBYTES) {
    file_put_contents("$sumsFile.sig", base64_encode(sodium_crypto_sign_detached($sums, $sk)) . "\n");
    echo 'Signed ' . basename($sumsFile) . ' → ' . basename($sumsFile) . ".sig\n";
} else {
    echo "No signing key supplied: checksum only (deployment package).\n";
}
