<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Encryption helpers built on libsodium.
 *  - encrypt()/decrypt(): secrets at rest (GitHub token, API keys, device signing secrets)
 *  - encryptFile()/decryptFile(): streaming backup encryption (secretstream)
 * Keys are derived per-purpose from the application master key (config app.key).
 */
final class Crypto
{
    private const CTX = 'AKDHKEY1';

    public static function masterKey(): string
    {
        $b64 = (string)Config::get('app.key', '');
        $raw = base64_decode(preg_replace('/^base64:/', '', $b64) ?? '', true);
        if ($raw === false || strlen($raw) !== SODIUM_CRYPTO_SECRETBOX_KEYBYTES) {
            throw new \RuntimeException('Application key is missing or invalid');
        }
        return $raw;
    }

    public static function generateKey(): string
    {
        return 'base64:' . base64_encode(random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES));
    }

    private static function subKey(int $id): string
    {
        return sodium_crypto_kdf_derive_from_key(SODIUM_CRYPTO_SECRETBOX_KEYBYTES, $id, self::CTX, self::masterKey());
    }

    public static function encrypt(string $plain): string
    {
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        return 'v1:' . base64_encode($nonce . sodium_crypto_secretbox($plain, $nonce, self::subKey(1)));
    }

    public static function decrypt(?string $cipher): ?string
    {
        if ($cipher === null || $cipher === '') {
            return null;
        }
        if (!str_starts_with($cipher, 'v1:')) {
            throw new \RuntimeException('Unknown cipher format');
        }
        $raw = base64_decode(substr($cipher, 3), true);
        if ($raw === false || strlen($raw) < SODIUM_CRYPTO_SECRETBOX_NONCEBYTES + 16) {
            throw new \RuntimeException('Corrupt ciphertext');
        }
        $plain = sodium_crypto_secretbox_open(
            substr($raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
            substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
            self::subKey(1)
        );
        if ($plain === false) {
            throw new \RuntimeException('Decryption failed');
        }
        return $plain;
    }

    public static function token(int $bytes = 32): string
    {
        return rtrim(strtr(base64_encode(random_bytes($bytes)), '+/', '-_'), '=');
    }

    public static function hash(string $token): string
    {
        return hash_hmac('sha256', $token, self::subKey(2));
    }

    /** Mask a secret for display: never reveal more than the last 4 chars. */
    public static function mask(?string $secret): string
    {
        if (!$secret) {
            return '';
        }
        return str_repeat('•', 8) . substr($secret, -4);
    }

    public const FILE_MAGIC = "AKDHENC1";

    public static function encryptFile(string $src, string $dst): void
    {
        $in = fopen($src, 'rb');
        $out = fopen($dst, 'wb');
        if (!$in || !$out) {
            throw new \RuntimeException('Cannot open files for encryption');
        }
        [$state, $header] = sodium_crypto_secretstream_xchacha20poly1305_init_push(self::subKey(3));
        fwrite($out, self::FILE_MAGIC . $header);
        $chunk = 65536;
        while (!feof($in)) {
            $data = fread($in, $chunk);
            $tag = feof($in) ? SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL : SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_MESSAGE;
            fwrite($out, sodium_crypto_secretstream_xchacha20poly1305_push($state, (string)$data, '', $tag));
        }
        fclose($in);
        fclose($out);
    }

    public static function decryptFile(string $src, string $dst): void
    {
        $in = fopen($src, 'rb');
        if (!$in) {
            throw new \RuntimeException('Cannot open encrypted file');
        }
        $magic = fread($in, strlen(self::FILE_MAGIC));
        if ($magic !== self::FILE_MAGIC) {
            throw new \RuntimeException('Not an AK DataHub encrypted file');
        }
        $header = fread($in, SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_HEADERBYTES);
        $state = sodium_crypto_secretstream_xchacha20poly1305_init_pull($header, self::subKey(3));
        $out = fopen($dst, 'wb');
        $chunk = 65536 + SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_ABYTES;
        $final = false;
        while (!feof($in)) {
            $data = fread($in, $chunk);
            if ($data === '' || $data === false) {
                break;
            }
            $res = sodium_crypto_secretstream_xchacha20poly1305_pull($state, $data);
            if ($res === false) {
                fclose($in);
                fclose($out);
                @unlink($dst);
                throw new \RuntimeException('Backup decryption failed (tampered or wrong key)');
            }
            [$plain, $tag] = $res;
            fwrite($out, $plain);
            if ($tag === SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL) {
                $final = true;
                break;
            }
        }
        fclose($in);
        fclose($out);
        if (!$final) {
            @unlink($dst);
            throw new \RuntimeException('Backup file truncated');
        }
    }
}
