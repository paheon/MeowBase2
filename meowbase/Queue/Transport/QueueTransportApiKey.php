<?php
/**
 * QueueTransportApiKey.php - Read optional apiKey from driver config
 *
 * Helper used by file and keyed transports to pick apiKey from driverList.
 * Empty key means envelopes are stored in cleartext data; non-empty enables
 * QueueEnvelopeCrypto seal/open.
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2\Queue\Transport
 */
declare(strict_types=1);

namespace Paheon\MeowBase2\Queue\Transport;

use Paheon\MeowBase2\Queue\QueueEnvelopeCrypto;
use RuntimeException;

trait QueueTransportApiKey {

    public const ERR_DATA_NOT_ARRAY = 1;
    public const ERR_OPEN_FAILED = 2;

    protected string $apiKey = '';

    /**
     * Return the configured payload encryption key. Empty means data is stored in cleartext.
     */
    public function getApiKey(): string {
        return $this->apiKey;
    }

    /**
     * Store a trimmed apiKey. Non-empty values enable seal/open of envelope data.
     */
    public function setApiKey(string $apiKey): void {
        $this->apiKey = trim($apiKey);
    }

    /**
     * Encrypt the envelope `data` array with the apiKey before persist.
     * Routing fields stay cleartext. Empty key leaves data unchanged.
     *
     * @param array<string, mixed> $envelopeArray
     * @return array<string, mixed>
     */
    protected function sealEnvelopeArray(array $envelopeArray): array {
        $data = $envelopeArray['data'] ?? [];
        if (!is_array($data)) {
            $data = [];
        }
        $envelopeArray['data'] = QueueEnvelopeCrypto::seal($data, $this->apiKey);

        return $envelopeArray;
    }

    /**
     * Decrypt the envelope `data` array after receive. Throws when data is not
     * an array or decryption fails.
     *
     * @param array<string, mixed> $envelopeArray
     * @return array<string, mixed>
     */
    protected function openEnvelopeArray(array $envelopeArray): array {
        $data = $envelopeArray['data'] ?? [];
        if (!is_array($data)) {
            $this->exceptionClass = RuntimeException::class;
            $this->lastError = 'Queue envelope data must be an array';
            $this->throwException($this->lastError, self::ERR_DATA_NOT_ARRAY);
        }
        try {
            $envelopeArray['data'] = QueueEnvelopeCrypto::open($data, $this->apiKey);
        } catch (RuntimeException $e) {
            $this->exceptionClass = RuntimeException::class;
            $this->lastError = $e->getMessage();
            $this->throwException($this->lastError, self::ERR_OPEN_FAILED);
        }

        return $envelopeArray;
    }
}
