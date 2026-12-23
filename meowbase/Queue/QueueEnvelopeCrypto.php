<?php
/**
 * QueueEnvelopeCrypto.php - AES-256-GCM seal/open for envelope data
 *
 * When Queue driver apiKey is set, transports seal() payload arrays before
 * persist and open() on receive. isEncrypted() detects the sealed shape.
 * Routing fields (id, type, service, stamps) remain unencrypted.
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2\Queue
 */
declare(strict_types=1);

namespace Paheon\MeowBase2\Queue;

use RuntimeException;

final class QueueEnvelopeCrypto {

    /**
     * Return true when the payload array is a sealed v1 envelope (`_enc` = `v1`).
     */
    public static function isEncrypted(array $data): bool {
        return isset($data['_enc']) && $data['_enc'] === 'v1';
    }

    /**
     * Encrypt payload data with AES-256-GCM using a SHA-256 digest of the apiKey.
     * Returns the original array unchanged when the key is empty. Throws when
     * OpenSSL encryption fails. Routing fields are not handled here.
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public static function seal(array $data, string $apiKey): array {
        $apiKey = trim($apiKey);
        if ($apiKey === '') {
            return $data;
        }
        $json = json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        $key = hash('sha256', $apiKey, true);
        $iv = random_bytes(12);
        $tag = '';
        $ct = openssl_encrypt($json, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);
        if ($ct === false || $tag === '') {
            throw new RuntimeException('Queue envelope data seal failed');
        }

        return [
            '_enc' => 'v1',
            'iv' => base64_encode($iv),
            'tag' => base64_encode($tag),
            'ct' => base64_encode($ct),
        ];
    }

    /**
     * Decrypt a sealed payload. Empty key with cleartext data returns the array
     * unchanged. Throws when encryption state and key presence disagree, or when
     * decryption or JSON decode fails.
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public static function open(array $data, string $apiKey): array {
        $apiKey = trim($apiKey);
        $encrypted = self::isEncrypted($data);

        if ($apiKey === '') {
            if ($encrypted) {
                throw new RuntimeException('Encrypted queue envelope data requires apiKey');
            }
            return $data;
        }

        if (!$encrypted) {
            throw new RuntimeException('Queue envelope data is not encrypted but apiKey is set');
        }

        $iv = base64_decode((string)($data['iv'] ?? ''), true);
        $tag = base64_decode((string)($data['tag'] ?? ''), true);
        $ct = base64_decode((string)($data['ct'] ?? ''), true);
        if ($iv === false || $tag === false || $ct === false || strlen($iv) !== 12) {
            throw new RuntimeException('Invalid encrypted queue envelope data');
        }

        $key = hash('sha256', $apiKey, true);
        $json = openssl_decrypt($ct, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);
        if ($json === false) {
            throw new RuntimeException('Queue envelope data open failed');
        }
        $plain = json_decode($json, true);
        if (!is_array($plain)) {
            throw new RuntimeException('Decrypted queue envelope data is not an array');
        }

        return $plain;
    }
}
