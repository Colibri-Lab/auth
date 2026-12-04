<?php

namespace App\Modules\Auth\Oidc;

use App\Modules\Auth\Module;
use RuntimeException;

/**
 * Protects randomly generated OAuth client credentials at rest.
 * @class
 * @memberof App\Modules\Auth\Oidc
 * @extends Object
 */
class Secrets
{
    /**
     * Reads the provider's encryption key from canonical configuration.
     * @public
     * @static
     * @return string Secret key material.
     * @throws RuntimeException If the key file is invalid or unavailable.
     */
    public static function ReadEncryptionKey(): string
    {
        $path = Module::Instance()->Config('oidc.encryption-key', '')->GetValue();
        if (!is_string($path) || !str_starts_with($path, '/') || !is_file($path) || !is_readable($path)) {
            throw new RuntimeException('OAuth encryption key file is unavailable');
        }
        $key = file_get_contents($path);
        if (!is_string($key) || strlen($key) < 32) {
            throw new RuntimeException('The OAuth encryption key is invalid');
        }
        return $key;
    }

    /**
     * Encrypts the hash of a randomly generated, high-entropy client secret.
     * @public
     * @static
     * @param string $secret Generated client secret.
     * @return string Versioned encrypted hash.
     * @throws RuntimeException If encryption fails.
     */
    public static function ProtectClientSecret(string $secret): string
    {
        $nonce = random_bytes(12);
        $tag = '';
        $ciphertext = openssl_encrypt(
            hash('sha256', $secret, true),
            'aes-256-gcm',
            self::_clientKey(),
            OPENSSL_RAW_DATA,
            $nonce,
            $tag,
            'colibri-auth-oidc-client-secret-v1',
            16
        );
        if (!is_string($ciphertext) || strlen($tag) !== 16) {
            throw new RuntimeException('Unable to protect the OAuth client secret');
        }
        return 'v1.' . base64_encode($nonce . $tag . $ciphertext);
    }

    /**
     * Authenticates a supplied client secret without exposing its stored hash.
     * @public
     * @static
     * @param string $secret Supplied client secret.
     * @param string $protected Versioned encrypted hash.
     * @return bool Whether the secret matches.
     * @throws RuntimeException If stored credentials are invalid or cannot be decrypted.
     */
    public static function VerifyClientSecret(string $secret, string $protected): bool
    {
        $data = str_starts_with($protected, 'v1.') ? base64_decode(substr($protected, 3), true) : false;
        if (!is_string($data) || strlen($data) !== 60) {
            throw new RuntimeException('Stored OAuth client credentials are invalid');
        }
        $hash = openssl_decrypt(
            substr($data, 28),
            'aes-256-gcm',
            self::_clientKey(),
            OPENSSL_RAW_DATA,
            substr($data, 0, 12),
            substr($data, 12, 16),
            'colibri-auth-oidc-client-secret-v1'
        );
        if (!is_string($hash) || strlen($hash) !== 32) {
            throw new RuntimeException('Unable to decrypt OAuth client credentials');
        }
        return hash_equals($hash, hash('sha256', $secret, true));
    }

    /**
     * Derives a key dedicated to protecting client-secret hashes.
     * @private
     * @static
     * @ignore
     * @return string Binary AES key.
     */
    private static function _clientKey(): string
    {
        return hash_hkdf('sha256', self::ReadEncryptionKey(), 32, 'colibri-auth-oidc-client-secret-v1');
    }
}
