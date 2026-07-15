<?php
/**
 * QueueEnvelope.php - MeowBase2 Queue Envelope
 *
 * Sole data-exchange type for the queue: id, type, service, data, stamps.
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2\Queue
 */
declare(strict_types=1);

namespace Paheon\MeowBase2\Queue;

use Paheon\MeowBase2\Trait\PropertyCtrl;
use InvalidArgumentException;
use JsonSerializable;

class QueueEnvelope implements JsonSerializable {

    use PropertyCtrl;

    protected string $id;
    protected string $type;
    protected string $service;
    /** @var array<string, mixed> */
    protected array $data;
    /** @var array<string, mixed> */
    protected array $stamps;

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed> $stamps
     */
    public function __construct(string $id, string $type, string $service, array $data = [], array $stamps = []) {
        $id = trim($id);
        if (
            preg_match('/\A[A-Za-z0-9._-]+\z/', $id) !== 1
            || str_contains($id, '..')
        ) {
            throw new InvalidArgumentException(
                'Queue envelope id must use only letters, digits, dots, underscores, and hyphens, without ".."'
            );
        }
        $this->id = $id;
        $this->type = trim($type);
        $this->service = trim($service);
        $this->data = $data;
        $this->stamps = $stamps;
    }

    public function getId(): string { return $this->id; }
    public function getType(): string { return $this->type; }
    public function getService(): string { return $this->service; }

    /** @return array<string, mixed> */
    public function getData(): array { return $this->data; }

    /** @return array<string, mixed> */
    public function getStamps(): array { return $this->stamps; }

    public function getDataValue(string $key, mixed $default = null): mixed {
        return $this->data[$key] ?? $default;
    }

    public function hasStamp(string $name): bool {
        return array_key_exists($name, $this->stamps);
    }

    public function getStamp(string $name): mixed {
        return $this->stamps[$name] ?? null;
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

    /** @param array<string, mixed> $payload */
    public static function fromArray(array $payload): self {
        if (!isset($payload['id']) || !is_string($payload['id'])) {
            throw new InvalidArgumentException('Queue envelope payload must include a string "id"');
        }
        if (!isset($payload['type']) || !is_string($payload['type'])) {
            throw new InvalidArgumentException('Queue envelope payload must include a string "type"');
        }
        if (!isset($payload['service']) || !is_string($payload['service'])) {
            throw new InvalidArgumentException('Queue envelope payload must include a string "service"');
        }
        $data = $payload['data'] ?? [];
        if (!is_array($data)) {
            throw new InvalidArgumentException('Queue envelope payload "data" must be an array');
        }
        $stamps = $payload['stamps'] ?? [];
        if (!is_array($stamps)) {
            throw new InvalidArgumentException('Queue envelope payload "stamps" must be an array');
        }
        return new self($payload['id'], $payload['type'], $payload['service'], $data, $stamps);
    }

    public function toJson(int $flags = 0): string {
        $json = json_encode($this->toArray(), $flags);
        if ($json === false) {
            throw new InvalidArgumentException('Queue envelope cannot be encoded to JSON: ' . json_last_error_msg());
        }
        return $json;
    }

    public static function fromJson(string $json): self {
        $payload = json_decode($json, true);
        if (!is_array($payload)) {
            throw new InvalidArgumentException('Queue envelope JSON must decode to an array');
        }
        return self::fromArray($payload);
    }

    public function jsonSerialize(): array { return $this->toArray(); }

    public function __serialize(): array { return $this->toArray(); }

    /** @param array{id?: mixed, type?: mixed, service?: mixed, data?: mixed, stamps?: mixed} $data */
    public function __unserialize(array $data): void {
        $env = self::fromArray([
            'id' => $data['id'] ?? '',
            'type' => $data['type'] ?? '',
            'service' => $data['service'] ?? '',
            'data' => $data['data'] ?? [],
            'stamps' => $data['stamps'] ?? [],
        ]);
        $this->id = $env->id;
        $this->type = $env->type;
        $this->service = $env->service;
        $this->data = $env->data;
        $this->stamps = $env->stamps;
    }
}
