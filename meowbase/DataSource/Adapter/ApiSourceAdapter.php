<?php
/**
 * ApiSourceAdapter.php - JsonAPI collection as a SourceAdapter
 *
 * Fetches a JSON collection via JsonAPI, walks optional listPath, then filters
 * in PHP with WhereMatcher. v1 does not merge $where into the HTTP request.
 * Writes are off by default; when enabled they POST/PUT/DELETE the same path.
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2\DataSource\Adapter
 */
namespace Paheon\MeowBase2\DataSource\Adapter;

use Paheon\MeowBase2\API\JsonAPI;
use Paheon\MeowBase2\DataSource\WhereMatcher;
use Paheon\MeowBase2\Trait\ErrorCtrl;
use Paheon\MeowBase2\Trait\PropertyCtrl;

class ApiSourceAdapter implements SourceAdapterInterface {

    use PropertyCtrl;
    use ErrorCtrl;

    public const ERR_PATH_REQUIRED = 1;
    public const ERR_INVALID_JSON = 2;
    public const ERR_LIST_PATH = 3;
    public const ERR_NOT_OBJECT_LIST = 4;
    public const ERR_REQUEST_FAILED = 5;

    protected JsonAPI $api;
    protected string $path = '';
    protected string $readMethod;
    /** @var array<string, mixed> */
    protected array $readPayload = [];
    protected string $listPath = '';
    protected bool $canWrite = false;
    protected string $insertMethod;
    protected string $updateMethod;
    protected string $deleteMethod;

    /**
     * @param array<string, mixed> $options
     */
    public function __construct(JsonAPI $api, array $options) {
        $this->denyWrite = array_merge($this->denyWrite, [
            'api', 'path', 'readMethod', 'readPayload', 'listPath',
            'canWrite', 'insertMethod', 'updateMethod', 'deleteMethod',
        ]);
        $this->api = $api;
        $this->path = is_string($options['path'] ?? null) ? $options['path'] : '';
        $this->readMethod = is_string($options['readMethod'] ?? null)
            ? $options['readMethod']
            : JsonAPI::METHOD_GET;
        $this->readPayload = is_array($options['readPayload'] ?? null)
            ? $options['readPayload']
            : [];
        $this->listPath = is_string($options['listPath'] ?? null) ? $options['listPath'] : '';
        $this->canWrite = (bool) ($options['canWrite'] ?? false);
        $this->insertMethod = is_string($options['insertMethod'] ?? null)
            ? $options['insertMethod']
            : JsonAPI::METHOD_POST;
        $this->updateMethod = is_string($options['updateMethod'] ?? null)
            ? $options['updateMethod']
            : JsonAPI::METHOD_PUT;
        $this->deleteMethod = is_string($options['deleteMethod'] ?? null)
            ? $options['deleteMethod']
            : JsonAPI::METHOD_DELETE;

        if ($this->path === '') {
            $this->fail('ApiSourceAdapter: path is required', self::ERR_PATH_REQUIRED);
        }
    }

    public function canWrite(): bool {
        return $this->canWrite;
    }

    public function select(?array $columns = null, ?array $where = null): array {
        return (new ArraySourceAdapter($this->fetchList($where)))->select($columns, null);
    }

    public function get(?array $columns = null, ?array $where = null): ?array {
        $rows = $this->select($columns, $where);
        return $rows[0] ?? null;
    }

    public function has(?array $where = null): bool {
        return $this->count($where) > 0;
    }

    public function count(?array $where = null): int {
        return count($this->fetchList($where));
    }

    public function insert(array $row): bool {
        if (!$this->canWrite()) {
            return false;
        }
        return $this->writeRequest($this->insertMethod, $row) !== null;
    }

    public function update(array $data, ?array $where = null): int {
        if (!$this->canWrite()) {
            return 0;
        }
        return $this->writeRequest($this->updateMethod, $data) !== null ? 1 : 0;
    }

    public function delete(?array $where = null): int {
        if (!$this->canWrite()) {
            return 0;
        }
        return $this->writeRequest($this->deleteMethod, $where ?? []) !== null ? 1 : 0;
    }

    /**
     * @param array<string, mixed>|null $where
     * @return list<array<string, mixed>>
     */
    protected function fetchList(?array $where): array {
        if ($this->path === '') {
            $this->fail('ApiSourceAdapter: path is required', self::ERR_PATH_REQUIRED);
            return [];
        }

        $response = $this->api->request($this->path, $this->readMethod, $this->readPayload);
        if ($response === null) {
            $this->copyApiError();
            return [];
        }

        $body = $response['body'] ?? '';
        if (!is_string($body)) {
            $this->fail('ApiSourceAdapter: invalid JSON response', self::ERR_INVALID_JSON);
            return [];
        }

        $decoded = json_decode($body);
        if (json_last_error() !== JSON_ERROR_NONE) {
            $this->fail('ApiSourceAdapter: invalid JSON response', self::ERR_INVALID_JSON);
            return [];
        }

        $walked = $this->walkListPath($decoded);
        if (!$walked['ok']) {
            $this->fail('ApiSourceAdapter: listPath not found: ' . $this->listPath, self::ERR_LIST_PATH);
            return [];
        }

        $rows = $this->normalizeToRowList($walked['value']);
        if ($rows === null) {
            $this->fail('ApiSourceAdapter: response is not a list of objects', self::ERR_NOT_OBJECT_LIST);
            return [];
        }

        $this->lastError = '';
        return (new WhereMatcher())->filter($rows, $where);
    }

    /**
     * @param array<string, mixed>|list<mixed> $payload
     */
    private function writeRequest(string $method, array $payload): ?array {
        if ($this->path === '') {
            $this->fail('ApiSourceAdapter: path is required', self::ERR_PATH_REQUIRED);
            return null;
        }
        $response = $this->api->request($this->path, $method, $payload);
        if ($response === null) {
            $this->copyApiError();
            return null;
        }
        return $response;
    }

    /**
     * @return array{ok: bool, value: mixed}
     */
    private function walkListPath(mixed $data): array {
        $path = trim($this->listPath);
        if ($path === '') {
            return ['ok' => true, 'value' => $data];
        }
        foreach (explode('/', $path) as $segment) {
            if ($segment === '') {
                continue;
            }
            if ($data instanceof \stdClass) {
                if (!property_exists($data, $segment)) {
                    return ['ok' => false, 'value' => null];
                }
                $data = $data->$segment;
            } elseif (is_array($data)) {
                if (!array_key_exists($segment, $data)) {
                    return ['ok' => false, 'value' => null];
                }
                $data = $data[$segment];
            } else {
                return ['ok' => false, 'value' => null];
            }
        }
        return ['ok' => true, 'value' => $data];
    }

    /**
     * @return list<array<string, mixed>>|null
     */
    private function normalizeToRowList(mixed $value): ?array {
        if ($value instanceof \stdClass) {
            $value = [$value];
        }
        if (!is_array($value)) {
            return null;
        }
        if ($value === []) {
            return [];
        }
        if (!array_is_list($value)) {
            return null;
        }
        $rows = [];
        foreach ($value as $item) {
            if (!$item instanceof \stdClass) {
                return null;
            }
            $rows[] = json_decode(json_encode($item), true);
        }
        return $rows;
    }

    private function copyApiError(): void {
        $error = $this->api->lastError ?? '';
        if (!is_string($error) || $error === '') {
            $error = 'ApiSourceAdapter: API request failed';
        }
        $this->fail($error, self::ERR_REQUEST_FAILED);
    }

    private function fail(string $message, int $code): void {
        $this->lastError = $message;
        $this->throwException($this->lastError, $code);
    }
}
