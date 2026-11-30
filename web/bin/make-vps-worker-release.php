<?php
declare(strict_types=1);

/**
 * Build and sign a VPS worker release (docs/VPS_PROTOCOL.md §3).
 *   AKDH_RELEASE_KEY=<base64 secret key> php bin/make-vps-worker-release.php [--src=../vps] [--out=dist/] [--version=X.Y.Z]
 *   php bin/make-vps-worker-release.php --key=keys/release.key ...
 * Produces akdh-vps-worker-<version>.zip and prints JSON {version, sha256, signature, file}.
 * The signature is Ed25519 over "akdh-vps-worker\n<version>\n<sha256 of the zip>" with the same
 * release key as website updates; the matching public key is pinned on each VPS at install time.
 */
if (PHP_SAPI !== 'cli') {
    exit(1);
}
$o = getopt('', ['key:', 'src::', 'out::', 'version::']);
$keyB64 = getenv('AKDH_RELEASE_KEY') ?: (isset($o['key']) ? trim((string)file_get_contents($o['key'])) : '');
$sk = base64_decode($keyB64, true);
if ($sk === false || strlen($sk) !== SODIUM_CRYPTO_SIGN_SECRETKEYBYTES) {
    fwrite(STDERR, "Provide --key=<file> or AKDH_RELEASE_KEY (base64 Ed25519 secret key)\n");
    exit(1);
}
$src = realpath($o['src'] ?? dirname(__DIR__, 2) . '/vps');
if (!$src || !is_file("$src/akdh_vps/__main__.py")) {
    fwrite(STDERR, "VPS worker source not found (--src)\n");
    exit(1);
}
preg_match('/^__version__\s*=\s*"([0-9.]+)"/m', (string)file_get_contents("$src/akdh_vps/__init__.py"), $m);
$version = $o['version'] ?? ($m[1] ?? '');
if (!preg_match('/^\d{1,3}\.\d{1,3}\.\d{1,4}$/', $version) || ($m[1] ?? '') !== $version) {
    fwrite(STDERR, "Version mismatch: akdh_vps/__init__.py says '" . ($m[1] ?? '?') . "', requested '$version'\n");
    exit(1);
}
$out = rtrim($o['out'] ?? dirname(__DIR__) . '/dist', '/');
@mkdir($out, 0775, true);
$file = "$out/akdh-vps-worker-$version.zip";
@unlink($file);
$zip = new ZipArchive();
if ($zip->open($file, ZipArchive::CREATE | ZipArchive::EXCL) !== true) {
    fwrite(STDERR, "Cannot create $file\n");
    exit(1);
}
$add = static function (string $rel) use ($zip, $src): void {
    $zip->addFile("$src/$rel", "akdh-vps-worker/$rel");
    $zip->setMtimeName("akdh-vps-worker/$rel", 315532800); // reproducible
};
$files = ['requirements.txt', 'README.md'];
foreach (['akdh_vps', 'scripts'] as $dir) {
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$src/$dir", FilesystemIterator::SKIP_DOTS));
    foreach ($it as $f) {
        $rel = substr($f->getPathname(), strlen($src) + 1);
        if (!str_contains($rel, '__pycache__') && preg_match('/\.(py|sh)$/', $rel)) {
            $files[] = $rel;
        }
    }
}
sort($files);
foreach ($files as $rel) {
    if (is_file("$src/$rel")) {
        $add($rel);
    }
}
$zip->close();
$sha = hash_file('sha256', $file);
$sig = base64_encode(sodium_crypto_sign_detached("akdh-vps-worker\n$version\n$sha", $sk));
file_put_contents("$file.sig", $sig . "\n");
echo json_encode(['version' => $version, 'sha256' => $sha, 'signature' => $sig, 'file' => $file, 'public_key' => base64_encode(sodium_crypto_sign_publickey_from_secretkey($sk))], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
