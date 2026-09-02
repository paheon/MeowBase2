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
use Paheon\MeowBase2\DataSource\Adapter\CachedDBSourceAdapter;
use Paheon\MeowBase2\DataSource\DataSource;
use Paheon\MeowBase2\MeowBase;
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
     * @param array<string, string> $map app => source
     * @param list<string> $intFields
     * @param list<string> $dateFields
     * @return array<string, array<string, mixed>>
     */
    protected function schemaFromFieldMap(array $map, array $intFields = [], array $dateFields = []): array {
        $schema = [];
        foreach ($map as $app => $source) {
            $spec = ['source' => $source];
            if (in_array($app, $intFields, true)) {
                $spec['type'] = 'int';
            } elseif (in_array($app, $dateFields, true)) {
                $spec['transform'] = fn (mixed $v, array $row): int => $this->inboundUnixTime($v, $row);
            } else {
                $spec['type'] = 'string';
            }
            $schema[$app] = $spec;
        }
        return $schema;
    }

    protected function inboundUnixTime(mixed $value, array $row = []): int {
        if ($value === null || $value === '' || $value === '0000-00-00 00:00:00') {
            return 0;
        }
        $ts = strtotime((string) $value);
        return $ts === false ? 0 : $ts;
    }

    /**
     * @param array<string, mixed> $record
     * @param list<string> $dateFields
     * @return array<string, mixed>
     */
    protected function applyOutboundDates(array $record, array $dateFields): array {
        foreach ($dateFields as $field) {
            if (!array_key_exists($field, $record)) {
                continue;
            }
            $value = $record[$field];
            $record[$field] = ($value === null || $value === '' || $value === 0 || $value === '0')
                ? '0000-00-00 00:00:00'
                : date('Y-m-d H:i:s', (int) $value);
        }
        return $record;
    }

    /**
     * @param array<string, array<string, mixed>> $schema
     */
    protected function makeCachedDbDataSource(MeowBase $meow, CachedDBInterface $db, string $table, array $schema): DataSource {
        return new DataSource($meow, new CachedDBSourceAdapter($db, $table), $schema);
    }

    protected function appendDataSourceError(DataSource $ds): void {
        $dsError = (string) $ds->lastError;
        if ($dsError !== '') {
            $this->lastError .= ' [DataSource: ' . $dsError . ']';
        }
    }

    /**
     * @param callable(): mixed $callback
     */
    protected function withCacheBypass(bool $forceLoad, callable $callback, ?CachedDBInterface $db = null): mixed {
        if (!$forceLoad) {
            return $callback();
        }

        $cacheDb = $db ?? $this->db;
        if (!$cacheDb instanceof CachedDBCSV && !$cacheDb instanceof CachedDBSQL) {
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
