<?php

namespace Burrow\Addons\Burrow\Helpers;

/**
 * Encrypts Burrow credentials at rest using AES-256-CBC + HKDF-SHA256
 * derived from the ExpressionEngine encryption_key.
 */
final class CredentialCrypto
{
    private const PREFIX = 'b1:';

    public const INFO_INGESTION_KEY = 'burrow-credential/ingestion-key';

    public const INFO_CONNECTION_API_KEY = 'burrow-credential/connection-api-key';

    public static function seal(string $plain, string $info): string
    {
        if ($plain === '') {
            return '';
        }

        $key = self::deriveKey($info);
        $iv = random_bytes(16);
        $cipher = openssl_encrypt($plain, 'AES-256-CBC', $key, OPENSSL_RAW_DATA, $iv);
        if ($cipher === false) {
            return '';
        }

        return self::PREFIX . base64_encode($iv . $cipher);
    }

    public static function unseal(string $stored, string $info): string
    {
        if ($stored === '') {
            return '';
        }

        if (!str_starts_with($stored, self::PREFIX)) {
            return $stored;
        }

        $raw = base64_decode(substr($stored, strlen(self::PREFIX)), true);
        if ($raw === false || strlen($raw) < 17) {
            return '';
        }

        $iv = substr($raw, 0, 16);
        $cipher = substr($raw, 16);
        $key = self::deriveKey($info);
        $plain = openssl_decrypt($cipher, 'AES-256-CBC', $key, OPENSSL_RAW_DATA, $iv);

        return $plain === false ? '' : (string) $plain;
    }

    private static function deriveKey(string $info): string
    {
        $master = (string) ee()->config->item('encryption_key');
        if ($master === '') {
            throw new \RuntimeException('ExpressionEngine encryption_key is not configured.');
        }

        return hash_hkdf('sha256', $master, 32, $info);
    }
}
