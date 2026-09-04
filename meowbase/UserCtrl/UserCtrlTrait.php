<?php
/**
 * UserCtrlTrait.php - Shared DataSource helpers for UserCtrl storage
 *
 * Date transforms, cache bypass on CachedDB-backed DataSources, and insert
 * primary-key recovery used by User, UserGroup, and UserPerm.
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
use Paheon\MeowBase2\Trait\PropertyCtrl;
use Paheon\MeowBase2\Trait\ErrorCtrl;

trait UserCtrlTrait {

    use PropertyCtrl;
    use ErrorCtrl;

    /**
     * @param array<string, mixed> $fileSection config file section (table/schema)
     * @param array<string, mixed> $localConfig constructor local overrides
     * @param array<string, array<string, mixed>> $defaults class default schema
     * @param list<string> $dateFields
     */
    protected function bindDataSource(
        DataSource $ds,
        array $fileSection,
        array $localConfig,
        array $defaults,
        array $dateFields = []
    ): DataSource {
        $section = array_replace_recursive($fileSection, $localConfig);
        $schema = array_replace_recursive(
            $defaults,
            is_array($section['schema'] ?? null) ? $section['schema'] : [],
            $ds->schema !== [] ? $ds->schema : []
        );
        $ds->schema = $this->attachDateTransforms($schema, $dateFields);
        return $ds;
    }

    /**
     * @param array<string, array<string, mixed>> $schema
     * @param list<string> $dateFields
     * @return array<string, array<string, mixed>>
     */
    protected function attachDateTransforms(array $schema, array $dateFields): array {
        foreach ($dateFields as $field) {
            if (!isset($schema[$field]) || !is_array($schema[$field])) {
                continue;
            }
            // DataSource checks is_callable() from its own scope. A protected
            // [$this, 'inboundUnixTime'] is skipped; wrap the call in a Closure.
            $schema[$field]['transform'] = fn (mixed $v, array $row): int => $this->inboundUnixTime($v, $row);
        }
        return $schema;
    }

    /**
     * @param array<string, mixed> $meowConfig Config::$data['UserCtrl'][$configName]
     */
    protected function userCtrlSection(array $meowConfig, string $section): array {
        $block = $meowConfig[$section] ?? [];
        return is_array($block) ? $block : [];
    }

    protected function inboundUnixTime(mixed $value, array $row = []): int {
        if ($value === null || $value === '' || $value === '0000-00-00 00:00:00') {
            return 0;
        }
        if (is_int($value) || is_float($value) || (is_string($value) && is_numeric($value) && !str_contains((string)$value, '-'))) {
            return (int)$value;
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

    protected function appendDataSourceError(DataSource $ds): void {
        $dsError = (string) $ds->lastError;
        if ($dsError !== '') {
            $this->lastError .= ' [DataSource: ' . $dsError . ']';
        }
    }

    protected function appendDbError(?DataSource $ds = null): void {
        $db = $this->cachedDbFrom($ds);
        if ($db instanceof CachedDBSQL) {
            $sqlError = $db->getSQLError();
            if ($sqlError) {
                $this->lastError .= ' [SQL Error: ' . json_encode($sqlError) . ']';
            }
        }
    }

    /**
     * @param callable(): mixed $callback
     */
    protected function withCacheBypass(bool $forceLoad, callable $callback, ?DataSource $ds = null): mixed {
        if (!$forceLoad) {
            return $callback();
        }

        $cacheDb = $this->cachedDbFrom($ds);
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

    protected function cachedDbFrom(?DataSource $ds): ?CachedDBInterface {
        if ($ds === null) {
            return null;
        }
        $adapter = $ds->adapter;
        if ($adapter instanceof CachedDBSourceAdapter) {
            return $adapter->db;
        }
        return null;
    }

    protected function sourceField(DataSource $ds, string $appField, string $default): string {
        $spec = $ds->schema[$appField] ?? null;
        if (is_array($spec) && isset($spec['source']) && is_string($spec['source']) && $spec['source'] !== '') {
            return $spec['source'];
        }
        return $default;
    }

    protected function lastInsertIdFrom(DataSource $ds): int {
        $db = $this->cachedDbFrom($ds);
        if ($db === null) {
            return -1;
        }
        $id = $db->id();
        return ($id === null || $id === '') ? -1 : (int)$id;
    }

    protected function syncPrimaryKeyAfterInsert(DataSource $ds, string $sourcePkField, int $primaryKey): void {
        if ($primaryKey < 0) {
            return;
        }
        $db = $this->cachedDbFrom($ds);
        $adapter = $ds->adapter;
        if ($db === null || !$adapter instanceof CachedDBSourceAdapter) {
            return;
        }
        $rowUpdate = 0;
        $db->update(
            $adapter->table,
            [$sourcePkField => (string)$primaryKey],
            ['csvRowID' => $primaryKey],
            $rowUpdate
        );
    }

    /**
     * @return array<string, mixed>|null
     */
    protected function recordAfterInsert(DataSource $ds, array $where, string $idField): ?array {
        $rec = $ds->get(null, $where);
        $id = (int)($rec[$idField] ?? 0);
        if ($rec !== null && $id > 0) {
            return $rec;
        }
        $insertId = $this->lastInsertIdFrom($ds);
        if ($insertId < 0) {
            return $rec;
        }
        if ($id <= 0) {
            $this->syncPrimaryKeyAfterInsert($ds, $this->sourceField($ds, $idField, $idField), $insertId);
            $rec = $ds->get(null, $where);
        }
        if ($rec === null) {
            return [$idField => $insertId];
        }
        if ((int)($rec[$idField] ?? 0) <= 0) {
            $rec[$idField] = $insertId;
        }
        return $rec;
    }

}
