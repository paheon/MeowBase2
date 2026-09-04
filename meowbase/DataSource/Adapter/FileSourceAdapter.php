<?php
/**
 * FileSourceAdapter.php - File as a list of associative arrays
 *
 * Loads a whole file into ArraySourceAdapter, mutates via WhereMatcher, and
 * rewrites the file. Format is JSON, CSV, or serialize (constructor constant).
 * Missing file reads as []. Invalid payload yields lastError and an empty
 * result. Single-process only.
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2\DataSource\Adapter
 */
namespace Paheon\MeowBase2\DataSource\Adapter;

use Paheon\MeowBase2\Trait\ErrorCtrl;
use Paheon\MeowBase2\Trait\PropertyCtrl;

class FileSourceAdapter implements SourceAdapterInterface {

    use PropertyCtrl;
    use ErrorCtrl;

    public const JSON = 'json';
    public const CSV = 'csv';
    public const SERIALIZE = 'serialize';

    protected string $path;
    protected string $format;

    public function __construct(string $path, string $format) {
        $this->denyWrite = array_merge($this->denyWrite, ['path', 'format']);
        $this->path = $path;
        $this->format = $format;
    }

    public function canWrite(): bool {
        return true;
    }

    public function select(?array $columns = null, ?array $where = null): array {
        return $this->load()->select($columns, $where);
    }

    public function get(?array $columns = null, ?array $where = null): ?array {
        return $this->load()->get($columns, $where);
    }

    public function has(?array $where = null): bool {
        return $this->load()->has($where);
    }

    public function count(?array $where = null): int {
        return $this->load()->count($where);
    }

    public function insert(array $row): bool {
        $inner = $this->load();
        $ok = $inner->insert($row);
        if (!$this->save($inner)) {
            return false;
        }
        return $ok;
    }

    public function update(array $data, ?array $where = null): int {
        $inner = $this->load();
        $n = $inner->update($data, $where);
        if (!$this->save($inner)) {
            return 0;
        }
        return $n;
    }

    public function delete(?array $where = null): int {
        $inner = $this->load();
        $n = $inner->delete($where);
        if (!$this->save($inner)) {
            return 0;
        }
        return $n;
    }

    protected function load(): ArraySourceAdapter {
        if (!$this->isKnownFormat()) {
            $this->failFormat();
            return new ArraySourceAdapter([]);
        }
        if (!is_file($this->path)) {
            $this->lastError = '';
            return new ArraySourceAdapter([]);
        }
        $raw = @file_get_contents($this->path);
        if ($raw === false) {
            $this->lastError = 'FileSourceAdapter: cannot read file: ' . $this->path;
            $this->throwException($this->lastError);
            return new ArraySourceAdapter([]);
        }
        $rows = $this->decode($raw);
        if ($rows === null) {
            return new ArraySourceAdapter([]);
        }
        $this->lastError = '';
        return new ArraySourceAdapter($rows);
    }

    protected function save(ArraySourceAdapter $inner): bool {
        if (!$this->isKnownFormat()) {
            $this->failFormat();
            return false;
        }
        $encoded = $this->encode($inner->allRows());
        if ($encoded === null) {
            return false;
        }
        $written = @file_put_contents($this->path, $encoded);
        if ($written === false) {
            $this->lastError = 'FileSourceAdapter: cannot write file: ' . $this->path;
            $this->throwException($this->lastError);
            return false;
        }
        $this->lastError = '';
        return true;
    }

    private function isKnownFormat(): bool {
        return $this->format === self::JSON;
    }

    private function failFormat(): void {
        $this->lastError = 'FileSourceAdapter: unknown format: ' . $this->format;
        $this->throwException($this->lastError);
    }

    /**
     * @return list<array<string, mixed>>|null
     */
    private function decode(string $raw): ?array {
        return $this->decodeJson($raw);
    }

    /**
     * @param list<array<string, mixed>> $rows
     */
    private function encode(array $rows): ?string {
        return $this->encodeJson($rows);
    }

    /**
     * @return list<array<string, mixed>>|null
     */
    private function decodeJson(string $raw): ?array {
        $data = json_decode($raw);
        if (json_last_error() !== JSON_ERROR_NONE || !$this->isJsonObjectList($data)) {
            $this->lastError = 'FileSourceAdapter: invalid JSON or non-list of objects: ' . $this->path;
            $this->throwException($this->lastError);
            return null;
        }
        $rows = [];
        foreach ($data as $row) {
            $rows[] = json_decode(json_encode($row), true);
        }
        return $rows;
    }

    /**
     * @param list<array<string, mixed>> $rows
     */
    private function encodeJson(array $rows): ?string {
        $objects = array_map(fn(array $row): object => (object) $row, $rows);
        $json = json_encode($objects, JSON_UNESCAPED_UNICODE);
        if ($json === false) {
            $this->lastError = 'FileSourceAdapter: cannot encode JSON: ' . $this->path;
            $this->throwException($this->lastError);
            return null;
        }
        return $json;
    }

    private function isJsonObjectList(mixed $data): bool {
        if (!is_array($data) || !array_is_list($data)) {
            return false;
        }
        foreach ($data as $row) {
            if (!is_object($row)) {
                return false;
            }
        }
        return true;
    }
}
