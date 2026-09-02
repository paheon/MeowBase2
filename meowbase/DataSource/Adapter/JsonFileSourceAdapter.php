<?php
/**
 * JsonFileSourceAdapter.php - JSON file as a list of objects
 *
 * Loads a JSON array of objects from disk. A missing file reads as []. Invalid
 * JSON or a non-list of objects yields lastError and an empty result. Writes
 * rewrite the whole file with JSON_UNESCAPED_UNICODE. Single-process only.
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2\DataSource\Adapter
 */
namespace Paheon\MeowBase2\DataSource\Adapter;

use Paheon\MeowBase2\Trait\ErrorCtrl;
use Paheon\MeowBase2\Trait\PropertyCtrl;

class JsonFileSourceAdapter implements SourceAdapterInterface {

    use PropertyCtrl;
    use ErrorCtrl;

    protected string $path;

    public function __construct(string $path) {
        $this->denyWrite = array_merge($this->denyWrite, ['path']);
        $this->path = $path;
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
        if (!is_file($this->path)) {
            $this->lastError = '';
            return new ArraySourceAdapter([]);
        }
        $raw = @file_get_contents($this->path);
        if ($raw === false) {
            $this->lastError = 'JsonFileSourceAdapter: cannot read file: ' . $this->path;
            $this->throwException($this->lastError);
            return new ArraySourceAdapter([]);
        }
        $data = json_decode($raw);
        if (json_last_error() !== JSON_ERROR_NONE || !$this->isRowList($data)) {
            $this->lastError = 'JsonFileSourceAdapter: invalid JSON or non-list of objects: ' . $this->path;
            $this->throwException($this->lastError);
            return new ArraySourceAdapter([]);
        }
        $this->lastError = '';
        $rows = [];
        foreach ($data as $row) {
            $rows[] = json_decode(json_encode($row), true);
        }
        return new ArraySourceAdapter($rows);
    }

    protected function save(ArraySourceAdapter $inner): bool {
        $rows = array_map(fn(array $row): object => (object) $row, $inner->allRows());
        $json = json_encode($rows, JSON_UNESCAPED_UNICODE);
        if ($json === false) {
            $this->lastError = 'JsonFileSourceAdapter: cannot encode JSON: ' . $this->path;
            $this->throwException($this->lastError);
            return false;
        }
        $written = @file_put_contents($this->path, $json);
        if ($written === false) {
            $this->lastError = 'JsonFileSourceAdapter: cannot write file: ' . $this->path;
            $this->throwException($this->lastError);
            return false;
        }
        return true;
    }

    private function isRowList(mixed $data): bool {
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
