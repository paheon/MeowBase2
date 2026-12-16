<?php
/**
 * ArraySourceAdapter.php - In-memory list of associative arrays
 *
 * Reads and writes mutate an in-memory row list via WhereMatcher. Optional
 * unserialize helpers load a payload or file; invalid input yields rows=[] and
 * lastError. Serialized files are not auto-saved.
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2\DataSource\Adapter
 */
namespace Paheon\MeowBase2\DataSource\Adapter;

use Paheon\MeowBase2\DataSource\WhereMatcher;
use Paheon\MeowBase2\Trait\ErrorCtrl;
use Paheon\MeowBase2\Trait\PropertyCtrl;

class ArraySourceAdapter implements SourceAdapterInterface {

    use PropertyCtrl;
    use ErrorCtrl;

    public const ERR_INVALID_SERIALIZED = 1;
    public const ERR_READ_FAILED = 2;

    /** @var list<array<string, mixed>> */
    protected array $rows = [];

    /**
     * @param list<array<string, mixed>> $rows
     */
    public function __construct(array $rows = []) {
        $this->denyWrite = array_merge($this->denyWrite, ['rows']);
        $this->rows = $rows;
    }

    public static function fromSerialized(string $payload): self {
        $adapter = new self();
        $data = @unserialize($payload, ['allowed_classes' => false]);
        if (!$adapter->isRowList($data)) {
            $adapter->lastError = 'ArraySourceAdapter: invalid serialized payload';
            $adapter->throwException($adapter->lastError, self::ERR_INVALID_SERIALIZED);
            return $adapter;
        }
        $adapter->rows = $data;
        return $adapter;
    }

    public static function fromSerializedFile(string $path): self {
        $payload = @file_get_contents($path);
        if ($payload === false) {
            $adapter = new self([]);
            $adapter->lastError = 'ArraySourceAdapter: cannot read file: ' . $path;
            $adapter->throwException($adapter->lastError, self::ERR_READ_FAILED);
            return $adapter;
        }
        return self::fromSerialized($payload);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function allRows(): array {
        return $this->rows;
    }

    public function canWrite(): bool {
        return true;
    }

    public function select(?array $columns = null, ?array $where = null): array {
        $rows = (new WhereMatcher())->filter($this->rows, $where);
        if (!$this->isStringColumnList($columns)) {
            return $rows;
        }
        $projected = [];
        foreach ($rows as $row) {
            $out = [];
            foreach ($columns as $col) {
                if (array_key_exists($col, $row)) {
                    $out[$col] = $row[$col];
                }
            }
            $projected[] = $out;
        }
        return $projected;
    }

    public function get(?array $columns = null, ?array $where = null): ?array {
        $rows = $this->select($columns, $where);
        return $rows[0] ?? null;
    }

    public function has(?array $where = null): bool {
        return count($this->select(null, $where)) > 0;
    }

    public function count(?array $where = null): int {
        return count($this->select(null, $where));
    }

    public function insert(array $row): bool {
        $this->rows[] = $row;
        return true;
    }

    public function update(array $data, ?array $where = null): int {
        $indices = $this->matchingIndices($where);
        foreach ($indices as $i) {
            $this->rows[$i] = array_merge($this->rows[$i], $data);
        }
        return count($indices);
    }

    public function delete(?array $where = null): int {
        $indices = $this->matchingIndices($where);
        $remove = array_flip($indices);
        $kept = [];
        foreach ($this->rows as $i => $row) {
            if (!isset($remove[$i])) {
                $kept[] = $row;
            }
        }
        $this->rows = $kept;
        return count($indices);
    }

    private function isRowList(mixed $data): bool {
        if (!is_array($data) || !array_is_list($data)) {
            return false;
        }
        foreach ($data as $row) {
            if (!is_array($row)) {
                return false;
            }
        }
        return true;
    }

    private function isStringColumnList(?array $columns): bool {
        if ($columns === null || $columns === [] || !array_is_list($columns)) {
            return false;
        }
        foreach ($columns as $col) {
            if (!is_string($col)) {
                return false;
            }
        }
        return true;
    }

    /**
     * @return list<int>
     */
    private function matchingIndices(?array $where): array {
        $indexKey = "\0idx";
        $indexed = [];
        foreach ($this->rows as $i => $row) {
            $indexed[] = [$indexKey => $i] + $row;
        }
        $matched = (new WhereMatcher())->filter($indexed, $where);
        $indices = [];
        foreach ($matched as $hit) {
            $indices[] = (int) $hit[$indexKey];
        }
        return $indices;
    }
}
