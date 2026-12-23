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

    /**
     * Binds this adapter to one CachedDB table. Joins are not used.
     */
    public function __construct(CachedDBInterface $db, string $table) {
        $this->denyWrite = array_merge($this->denyWrite, ['db']);
        $this->db = $db;
        $this->table = $table;
    }

    /**
     * Always true: CachedDB tables are treated as writable.
     */
    public function canWrite(): bool {
        return true;
    }

    /**
     * Selects from the bound table. A null CachedDB result copies lastError
     * and returns []. Null $columns becomes '*'.
     */
    public function select(?array $columns = null, ?array $where = null): array {
        $rows = $this->db->select($this->table, null, $columns ?? '*', $where);
        if ($rows === null) {
            $this->copyDbError();
            return [];
        }
        return $rows;
    }

    /**
     * Returns one row from the bound table via CachedDB::get(), or null.
     */
    public function get(?array $columns = null, ?array $where = null): ?array {
        return $this->db->get($this->table, null, $columns ?? '*', $where);
    }

    /**
     * Returns whether the bound table has a row matching $where.
     */
    public function has(?array $where = null): bool {
        return $this->db->has($this->table, null, $where);
    }

    /**
     * Returns the CachedDB count for the bound table, or 0 when the count is null.
     */
    public function count(?array $where = null): int {
        return $this->db->count($this->table, null, '*', $where) ?? 0;
    }

    /**
     * Inserts $row into the bound table. Success is a non-null statement or a
     * positive affected-row count. Failure copies the CachedDB error.
     */
    public function insert(array $row): bool {
        $rowInsert = 0;
        $stmt = $this->db->insert($this->table, $row, null, $rowInsert);
        if ($stmt !== null || $rowInsert > 0) {
            return true;
        }
        $this->copyDbError();
        return false;
    }

    /**
     * Updates matching rows on the bound table and returns the affected-row count.
     */
    public function update(array $data, ?array $where = null): int {
        $rowUpdate = 0;
        $this->db->update($this->table, $data, $where, $rowUpdate);
        return $rowUpdate;
    }

    /**
     * Deletes matching rows on the bound table and returns the affected-row count.
     */
    public function delete(?array $where = null): int {
        $rowDelete = 0;
        $this->db->delete($this->table, $where, $rowDelete);
        return $rowDelete;
    }

    /**
     * Copies CachedDB lastError onto this adapter when it is a non-empty string,
     * and may throw ERR_DB.
     */
    private function copyDbError(): void {
        $error = $this->db->lastError ?? '';
        if (is_string($error) && $error !== '') {
            $this->lastError = $error;
            $this->throwException($error, self::ERR_DB);
        }
    }
}
