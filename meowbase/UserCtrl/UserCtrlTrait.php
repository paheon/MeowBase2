<?php
/**
 * UserCtrlTrait.php - Shared CachedDB helpers for UserCtrl storage
 *
 * Holds the CachedDBInterface, maps SQL vs CSV errors into ErrorCtrl lastError,
 * and provides common field/config helpers used by User, UserGroup, and
 * UserPerm.
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 2.0.0
 * @license MIT
 * @package Paheon\MeowBase2\UserCtrl
 */
namespace Paheon\MeowBase2\UserCtrl;

use Paheon\MeowBase2\CachedDB\CachedDBInterface;
use Paheon\MeowBase2\CachedDB\CachedDBCSV;
use Paheon\MeowBase2\CachedDB\CachedDBSQL;
use Paheon\MeowBase2\Trait\PropertyCtrl;
use Paheon\MeowBase2\Trait\ErrorCtrl;

trait UserCtrlTrait {

    use PropertyCtrl;
    use ErrorCtrl;
    protected CachedDBInterface $db;

    protected function appendDbError(): void {
        if ($this->db instanceof CachedDBSQL) {
            $sqlError = $this->db->getSQLError();
            if ($sqlError) {
                $this->lastError .= ' [SQL Error: ' . json_encode($sqlError) . ']';
            }
        }
    }

    /**
     * @param callable(): mixed $callback
     */
    protected function withCacheBypass(bool $forceLoad, callable $callback): mixed {
        if (!$forceLoad) {
            return $callback();
        }

        if ($this->db instanceof CachedDBCSV) {
            $cacheDb = $this->db;
        } elseif ($this->db instanceof CachedDBSQL) {
            $cacheDb = $this->db;
        } else {
            return $callback();
        }

        $original = $cacheDb->enableCache;
        $cacheDb->enableCache = false;
        try {
            return $callback();
        } finally {
            $cacheDb->enableCache = $original;
        }
    }

    protected function syncPrimaryKeyAfterInsert(string $table, string $primaryKeyField, int $primaryKey): void {
        if ($primaryKey < 0) {
            return;
        }

        $rowUpdate = 0;
        $this->db->update(
            $table,
            [$primaryKeyField => (string)$primaryKey],
            ['csvRowID' => $primaryKey],
            $rowUpdate
        );
    }

    protected function resolveRecordPrimaryKey(array $record, string $dbPrimaryKey): int {
        if (array_key_exists($dbPrimaryKey, $record) && $record[$dbPrimaryKey] !== '' && $record[$dbPrimaryKey] !== null) {
            return (int)$record[$dbPrimaryKey];
        }

        return (int)($record['csvRowID'] ?? -1);
    }

}
