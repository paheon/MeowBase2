<?php
/**
 * CachedDBSourceAdapter.php - One CachedDB table as a SourceAdapter
 *
 * Delegates select/get/has/count/insert/update/delete to CachedDBInterface with
 * a bound table name and join = null. Null select results become []. Writes
 * succeed when insert returns a statement or an affected-row count.
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2\DataSource\Adapter
 */
namespace Paheon\MeowBase2\DataSource\Adapter;

use Paheon\MeowBase2\CachedDB\CachedDBInterface;
use Paheon\MeowBase2\Trait\ErrorCtrl;
use Paheon\MeowBase2\Trait\PropertyCtrl;

class CachedDBSourceAdapter implements SourceAdapterInterface {

    use PropertyCtrl;
    use ErrorCtrl;

    public const ERR_DB = 1;

    protected CachedDBInterface $db;
    protected string $table;

    public function __construct(CachedDBInterface $db, string $table) {
        $this->denyWrite = array_merge($this->denyWrite, ['db']);
        $this->db = $db;
        $this->table = $table;
    }

    public function canWrite(): bool {
        return true;
    }

    public function select(?array $columns = null, ?array $where = null): array {
        $rows = $this->db->select($this->table, null, $columns ?? '*', $where);
        if ($rows === null) {
            $this->copyDbError();
            return [];
        }
        return $rows;
    }

    public function get(?array $columns = null, ?array $where = null): ?array {
        return $this->db->get($this->table, null, $columns ?? '*', $where);
    }

    public function has(?array $where = null): bool {
        return $this->db->has($this->table, null, $where);
    }

    public function count(?array $where = null): int {
        return $this->db->count($this->table, null, '*', $where) ?? 0;
    }

    public function insert(array $row): bool {
        $rowInsert = 0;
        $stmt = $this->db->insert($this->table, $row, null, $rowInsert);
        if ($stmt !== null || $rowInsert > 0) {
            return true;
        }
        $this->copyDbError();
        return false;
    }

    public function update(array $data, ?array $where = null): int {
        $rowUpdate = 0;
        $this->db->update($this->table, $data, $where, $rowUpdate);
        return $rowUpdate;
    }

    public function delete(?array $where = null): int {
        $rowDelete = 0;
        $this->db->delete($this->table, $where, $rowDelete);
        return $rowDelete;
    }

    private function copyDbError(): void {
        $error = $this->db->lastError ?? '';
        if (is_string($error) && $error !== '') {
            $this->lastError = $error;
            $this->throwException($error, self::ERR_DB);
        }
    }
}
