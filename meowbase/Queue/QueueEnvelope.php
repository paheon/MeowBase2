<?php
/**
 * QueueEnvelope.php - Sole queue data-exchange type
 *
 * Holds id (RFC 4122 UUID v4), type, service, payload data, and stamps
 * (retry, expectResponse, correlation, etc.). JsonSerializable for transports.
 * Optional apiKey sealing is applied at the transport layer via
 * QueueEnvelopeCrypto; routing metadata stays cleartext. Uses PropertyCtrl and
 * ErrorCtrl.
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2\Queue
 */
declare(strict_types=1);

namespace Paheon\MeowBase2\Queue;

use Paheon\MeowBase2\Trait\PropertyCtrl;
use Paheon\MeowBase2\Trait\ErrorCtrl;
use InvalidArgumentException;
use JsonSerializable;
use ReflectionClass;

class QueueEnvelope implements JsonSerializable {

    use PropertyCtrl;
    use ErrorCtrl;


    public const ERR_INVALID_UUID = 1;
    public const ERR_JSON_ENCODE = 2;
    public const ERR_MISSING_ID = 3;
    public const ERR_MISSING_TYPE = 4;
    public const ERR_MISSING_SERVICE = 5;
    public const ERR_DATA_NOT_ARRAY = 6;
    public const ERR_STAMPS_NOT_ARRAY = 7;
    public const ERR_JSON_NOT_ARRAY = 8;
    public const ERR_INVALID_UNSERIALIZE = 9;

    protected string $id = '';
    protected string $type = '';
    protected string $service = '';
    /** @var array<string, mixed> */
    protected array $data = [];
    /** @var array<string, mixed> */
    protected array $stamps = [];

    protected bool $isValid = false;

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed> $stamps
     */
    public function __construct(string $id, string $type, string $service, array $data = [], array $stamps = []) {
        $this->denyWrite = array_merge($this->denyWrite, ['id', 'type', 'service', 'stamps', 'isValid']);
        $id = trim($id);
        $this->id = $id;
        $this->type = trim($type);
        $this->service = trim($service);
        $this->data = $data;
        $this->stamps = $stamps;

        // Check if the id is a valid UUID //
        $this->exceptionClass = InvalidArgumentException::class;
        $this->useException = true;
        if (!$this->validateId($id)) {
            $this->lastError = 'Queue envelope id must be an RFC 4122 UUID';
            $this->throwException($this->lastError, self::ERR_INVALID_UUID);
        } else {
            $this->isValid = true;
        }
    }

    protected function validateId(string $id): bool {
        return preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[1-5][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i', $id) === 1;
    }

    /**
     * Bootstrap an ErrorCtrl-enabled loader for static factory entry points.
     */
    protected static function newLoader(): self {
        /** @var self $loader */
        $loader = (new ReflectionClass(self::class))->newInstanceWithoutConstructor();
        $loader->denyWrite = array_merge($loader->denyWrite, ['id', 'type', 'service', 'stamps', 'isValid']);
        $loader->exceptionClass = InvalidArgumentException::class;
        $loader->useException = true;
        $loader->isValid = false;

        return $loader;
    }

    public function getDataValue(string $key, mixed $default = null): mixed {
        if (!$this->isValid) {
            return $default;
        }
        return $this->data[$key] ?? $default;
    }

    public function hasStamp(string $name): bool {
        return array_key_exists($name, $this->stamps);
    }

    public function withStamp(string $name, mixed $value): self {
        $stamps = $this->stamps;
        $stamps[$name] = $value;
        return new self($this->id, $this->type, $this->service, $this->data, $stamps);
    }

    /** @param array<string, mixed> $data */
    public function withData(array $data): self {
        return new self($this->id, $this->type, $this->service, $data, $this->stamps);
    }

    /**
     * @return array{id: string, type: string, service: string, data: array<string, mixed>, stamps: array<string, mixed>}
     */
    public function toArray(): array {
        return [
            'id' => $this->id,
            'type' => $this->type,
            'service' => $this->service,
            'data' => $this->data,
            'stamps' => $this->stamps,
        ];
    }

    /**
     * Instance deserializer (ErrorCtrl-aware). Prefer {@see createFromArray()} from transports.
     *
     * @param array<string, mixed> $payload
     */
    public function fromArray(array $payload): ?self {
        if (!isset($payload['id']) || !is_string($payload['id'])) {
            $this->lastError = 'Queue envelope payload must include a string "id"';
            $this->throwException($this->lastError, self::ERR_MISSING_ID);
            return null;
        }
        if (!isset($payload['type']) || !is_string($payload['type'])) {
            $this->lastError = 'Queue envelope payload must include a string "type"';
            $this->throwException($this->lastError, self::ERR_MISSING_TYPE);
            return null;
        }
        if (!isset($payload['service']) || !is_string($payload['service'])) {
            $this->lastError = 'Queue envelope payload must include a string "service"';
            $this->throwException($this->lastError, self::ERR_MISSING_SERVICE);
            return null;
        }
        $data = $payload['data'] ?? [];
        if (!is_array($data)) {
            $this->lastError = 'Queue envelope payload "data" must be an array';
            $this->throwException($this->lastError, self::ERR_DATA_NOT_ARRAY);
            return null;
        }
        $stamps = $payload['stamps'] ?? [];
        if (!is_array($stamps)) {
            $this->lastError = 'Queue envelope payload "stamps" must be an array';
            $this->throwException($this->lastError, self::ERR_STAMPS_NOT_ARRAY);
            return null;
        }
        return new self($payload['id'], $payload['type'], $payload['service'], $data, $stamps);
    }

    /** @param array<string, mixed> $payload */
    public static function createFromArray(array $payload): ?self {
        return self::newLoader()->fromArray($payload);
    }

    public function toJson(int $flags = 0): false|string {
        $json = json_encode($this->toArray(), $flags);
        if ($json === false) {
            $this->lastError = 'Queue envelope cannot be encoded to JSON: ' . json_last_error_msg();
            $this->throwException($this->lastError, self::ERR_JSON_ENCODE);
            return false;
        }
        return $json;
    }

    public function fromJson(string $json): ?self {
        $payload = json_decode($json, true);
        if (!is_array($payload)) {
            $this->lastError = 'Queue envelope JSON must decode to an array';
            $this->throwException($this->lastError, self::ERR_JSON_NOT_ARRAY);
            return null;
        }
        return $this->fromArray($payload);
    }

    public static function createFromJson(string $json): ?self {
        return self::newLoader()->fromJson($json);
    }

    public function jsonSerialize(): array { return $this->toArray(); }

    public function __serialize(): array { return $this->toArray(); }

    /** @param array{id?: mixed, type?: mixed, service?: mixed, data?: mixed, stamps?: mixed} $data */
    public function __unserialize(array $data): void {
        $this->exceptionClass = InvalidArgumentException::class;
        $this->useException = true;
        $env = self::createFromArray([
            'id' => $data['id'] ?? '',
            'type' => $data['type'] ?? '',
            'service' => $data['service'] ?? '',
            'data' => $data['data'] ?? [],
            'stamps' => $data['stamps'] ?? [],
        ]);
        if ($env === null) {
            $this->lastError = 'Invalid QueueEnvelope payload for unserialize';
            $this->throwException($this->lastError, self::ERR_INVALID_UNSERIALIZE);
        }
        $this->denyWrite = array_merge($this->denyWrite, ['id', 'type', 'service', 'stamps', 'isValid']);
        $this->id = $env->id;
        $this->type = $env->type;
        $this->service = $env->service;
        $this->data = $env->data;
        $this->stamps = $env->stamps;
        $this->isValid = true;
    }
}
