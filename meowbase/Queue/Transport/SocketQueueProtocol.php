<?php
/**
 * SocketQueueProtocol.php - JSON-line protocol for socket queue
 *
 * Encode/decode frames between SocketQueueTransport and SocketQueueBroker
 * (dispatch, receive, ack, nack, fail, notify, ping).
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2\Queue\Transport
 */
declare(strict_types=1);

namespace Paheon\MeowBase2\Queue\Transport;

use Paheon\MeowBase2\Trait\ErrorCtrl;
use InvalidArgumentException;
use JsonException;
use RuntimeException;

class SocketQueueProtocol {

    use ErrorCtrl;

    public const ERR_ENCODE_FRAME = 1;

    /**
     * Enable exceptions for protocol encode failures.
     */
    public function __construct() {
        $this->exceptionClass = RuntimeException::class;
        $this->useException = true;
    }

    /**
     * Encode a protocol payload as one JSON line ending with a newline.
     * Throws when JSON encoding fails.
     *
     * @param array<string, mixed> $payload
     */
    public static function encodeLine(array $payload): string {
        try {
            $json = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        } catch (JsonException $e) {
            $helper = new self();
            $helper->exceptionClass = InvalidArgumentException::class;
            $helper->lastError = 'Cannot encode socket queue frame: ' . $e->getMessage();
            $helper->throwException($helper->lastError, self::ERR_ENCODE_FRAME, $e);
        }

        return $json . "\n";
    }

    /**
     * Decode one JSON line into an associative array. Returns null for empty
     * lines, invalid JSON, or non-array payloads.
     *
     * @return array<string, mixed>|null
     */
    public static function decodeLine(string $line): ?array {
        $line = trim($line);
        if ($line === '') {
            return null;
        }

        try {
            $decoded = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

        return is_array($decoded) ? $decoded : null;
    }
}
