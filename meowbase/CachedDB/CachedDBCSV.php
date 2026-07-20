<?php
/**
 * CachedDBCSV Class
 *
 * Cached CSV data access via {@see CsvDB}, implementing {@see CachedDBInterface}.
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2
 */
namespace Paheon\MeowBase2\CachedDB;

use PDOStatement;
use Paheon\MeowBase2\Cache\Cache;
use Paheon\MeowBase2\CsvDB\CsvDB;
use Paheon\MeowBase2\SysLog\SysLog;
use Paheon\MeowBase2\Trait\PropertyCtrl;

class CachedDBCSV implements CachedDBInterface {

    use PropertyCtrl;

    // Object //
    protected   CsvDB   $csv;
    protected   Cache   $cache;
    protected   SysLog  $log;

    // Log //
    public      bool    $enableCache    = true;
    public      bool    $enableLog      = false;
    public      bool    $enableTrace    = false;

    protected   ?string $lastInsertId   = null;

    function __construct(Cache $cache, SysLog $log, string $csvFile, ?array $header = null) {
        $this->denyWrite = array_merge($this->denyWrite, ['csv', 'cache', 'log', 'lastInsertId']);

        $this->csv = new CsvDB($csvFile, $header);
        $this->cache = $cache;
        $this->log = $log;
        $this->reloadCsv();
    }

    // Cache Management //
    public function delQueryCache(): ?bool {
        return $this->cache->delItemByTag([
            'CSVSel', 'CSVGet', 'CSVHas', 'CSVCnt', 'CSVAvg', 'CSVMax', 'CSVMin', 'CSVSum',
        ]);
    }

    public function delTableCache(string $table): ?bool {
        return $this->cache->delItemByTag(['CSVTbl-' . trim($table)]);
    }

    public function delTagCache(string $tag): ?bool {
        return $this->cache->delItemByTag($tag);
    }

    protected function buildQueryParams(string $table, string|array|null $join, string|array|null $columns, ?array $where = null): array {
        $args = ['table' => $table];
        if ($where !== null) {
            $args['join'] = $join;
            $args['columns'] = $columns;
            $args['where'] = $where;
        } elseif ($columns !== null) {
            $args['columns'] = $join;
            $args['where'] = $columns;
        } elseif ($join !== null) {
            $args['columns'] = $join;
        }
        return $args;
    }

    protected function buildTableTags(string $type, string $table, ?array $join, ?array $tags): array {
        if (is_null($tags)) {
            $tags = [];
        }
        $typeTag = 'CSV' . trim($type);
        $tableTag = 'CSVTbl-' . trim($table);
        if (!in_array($typeTag, $tags, true)) {
            $tags[] = $typeTag;
        }
        if (!in_array($tableTag, $tags, true)) {
            $tags[] = $tableTag;
        }
        if (!is_null($join)) {
            $re = '/^\s*\[[^\]]*\]\s*([^\s]+)/i';
            foreach (array_keys($join) as $tableName) {
                preg_match($re, $tableName, $matches);
                if (count($matches) > 0 && isset($matches[1])) {
                    $joinTag = 'CSVTbl-' . trim($matches[1]);
                    if (!in_array($joinTag, $tags, true)) {
                        $tags[] = $joinTag;
                    }
                }
            }
        }
        return $tags;
    }

    public function getCacheKey(string $method, string $table, string|array|null $join = null, array|string|callable|null $columns = null, array|callable|null $where = null): string {
        $key = urlencode(
            $method . '.'
            . $table . '.'
            . $this->encodeCachePart($join) . '.'
            . $this->encodeCachePart($columns) . '.'
            . $this->encodeCachePart($where)
        );
        if ($this->enableLog && $this->enableTrace) {
            $this->log->sysLogContext("Cache key: $key", [
                'table' => $table,
                'join' => $join,
                'columns' => is_callable($columns) ? 'callable' : $columns,
                'where' => is_callable($where) ? 'callable' : $where,
            ]);
        }
        return $key;
    }

    protected function encodeCachePart(mixed $part): string {
        if (is_callable($part)) {
            return 'callable';
        }
        if (is_array($part)) {
            return json_encode($part) ?: '';
        }
        return (string)($part ?? '');
    }

    protected function reloadCsv(): void {
        try {
            $this->csv->load();
        } catch (\Throwable) {
            // New or empty CSV — keep in-memory state from constructor.
        }
    }

    protected function parseWhere(?array $where): array {
        $criteria = $where ?? [];
        $order = null;
        $limit = null;
        if (isset($criteria['ORDER'])) {
            $order = $criteria['ORDER'];
            unset($criteria['ORDER']);
        }
        if (isset($criteria['LIMIT'])) {
            $limit = $criteria['LIMIT'];
            unset($criteria['LIMIT']);
        }
        unset($criteria['GROUP']);
        return ['criteria' => $criteria, 'order' => $order, 'limit' => $limit];
    }

    protected function resolveColumn(array|string|null $columns): ?string {
        if (is_null($columns)) {
            return null;
        }
        if (is_string($columns)) {
            if ($columns === '*') {
                return '*';
            }
            return trim((string)preg_split('/\s+|\[/', $columns)[0]);
        }
        if ($columns === ['*']) {
            return '*';
        }
        $firstKey = array_key_first($columns);
        if (is_int($firstKey)) {
            return $this->resolveColumn($columns[$firstKey]);
        }
        return (string)$firstKey;
    }

    protected function pickColumns(array $rows, array|string|null $columns): array {
        if (is_null($columns) || $columns === '*' || $columns === ['*']) {
            return $rows;
        }

        $fields = [];
        if (is_string($columns)) {
            $fields[] = (string)$this->resolveColumn($columns);
        } else {
            foreach ($columns as $key => $value) {
                $fields[] = is_int($key)
                    ? (string)$this->resolveColumn($value)
                    : (string)$key;
            }
        }

        return array_map(static function (array $row) use ($fields): array {
            $picked = [];
            foreach ($fields as $field) {
                if (array_key_exists($field, $row)) {
                    $picked[$field] = $row[$field];
                }
            }
            return $picked;
        }, $rows);
    }

    /**
     * Normalize Medoo-style ORDER into field => ascending map.
     * Accepts: "name", ["name", "age"], ["name" => "ASC", "age" => "DESC"].
     *
     * @return array<string, bool>
     */
    protected function normalizeOrder(mixed $order): array {
        if (is_string($order)) {
            $field = trim($order);
            return $field === '' ? [] : [$field => true];
        }
        if (!is_array($order)) {
            return [];
        }
        $map = [];
        foreach ($order as $key => $value) {
            if (is_int($key)) {
                $field = trim((string)$value);
                if ($field !== '') {
                    $map[$field] = true;
                }
                continue;
            }
            $field = trim((string)$key);
            if ($field === '') {
                continue;
            }
            $map[$field] = !preg_match('/^desc/i', (string)$value);
        }
        return $map;
    }

    protected function applyOrderLimit(array $rows, mixed $order, mixed $limit): array {
        $orderMap = $this->normalizeOrder($order);
        if ($orderMap !== []) {
            $indexed = array_values($rows);
            $arrays = [];
            $dirs = [];
            foreach ($orderMap as $field => $asc) {
                $values = [];
                foreach ($indexed as $row) {
                    $values[] = $row[$field] ?? null;
                }
                $arrays[] = $values;
                $dirs[] = $asc ? SORT_ASC : SORT_DESC;
            }
            $arrays[] = $indexed;

            $args = [];
            $last = count($arrays) - 1;
            for ($i = 0; $i < $last; $i++) {
                $args[] = &$arrays[$i];
                $args[] = $dirs[$i];
                $args[] = SORT_REGULAR;
            }
            $args[] = &$arrays[$last];
            array_multisort(...$args);
            $rows = $arrays[$last];
        }
        if ($limit === null) {
            return $rows;
        }
        if (is_array($limit)) {
            $offset = (int)($limit[0] ?? 0);
            $count = isset($limit[1]) ? (int)$limit[1] : null;
            return array_slice($rows, $offset, $count);
        }
        return array_slice($rows, 0, (int)$limit);
    }

    protected function fetchRows(array|callable|null $where = null, array|string|callable|null $columns = null): array {
        if (is_callable($where)) {
            $rows = $this->csv->customSearch($where);
            if ($rows === false) {
                return [];
            }
            return $this->pickColumns($rows, is_string($columns) || is_array($columns) ? $columns : null);
        }
        if (is_callable($columns)) {
            $rows = $this->csv->customSearch($columns);
            return is_array($rows) ? $rows : [];
        }

        $parsed = $this->parseWhere(is_array($where) ? $where : null);
        $rows = $this->csv->search($parsed['criteria']);
        if ($rows === false) {
            return [];
        }
        $rows = $this->applyOrderLimit($rows, $parsed['order'], $parsed['limit']);
        return $this->pickColumns($rows, is_string($columns) || is_array($columns) ? $columns : null);
    }

    protected function aggregateRows(array $rows, ?string $column, string $type): int|string|null {
        if ($column === null || $column === '*' || $column === '') {
            if ($type === 'count') {
                return count($rows);
            }
            return null;
        }

        $values = [];
        foreach ($rows as $row) {
            if (array_key_exists($column, $row) && $row[$column] !== '') {
                $values[] = $row[$column];
            }
        }
        if ($values === []) {
            return $type === 'count' ? 0 : null;
        }

        return match ($type) {
            'count' => count($values),
            'avg' => (string)(array_sum(array_map('floatval', $values)) / count($values)),
            'max' => (string)max($values),
            'min' => (string)min($values),
            'sum' => (string)array_sum(array_map('floatval', $values)),
            default => null,
        };
    }

    protected function fetchCached(
        string $methodTag,
        string $table,
        array|string|null $join,
        array|string|callable|null $columns,
        array|callable|null $where,
        ?array $extraTags,
        ?int $expire,
        callable $loader,
        bool $skipCache = false
    ): mixed {
        $key = $this->getCacheKey($methodTag, $table, $join, $columns, $where);

        if (!$skipCache && $this->enableCache && $this->cache->isHit($key)) {
            $data = $this->cache->get();
            if ($this->enableLog) {
                $this->log->sysLogContext('Cache Hit!', $this->enableTrace ? $data : null);
            }
            return $data;
        }

        $data = $loader();
        if ($this->enableLog) {
            $this->log->sysLogContext(
                "Cache Miss! Run CSV query on table: $table",
                $this->enableTrace ? ['data' => $data] : null
            );
        }

        $this->cache->set($data);
        $tags = $this->buildTableTags($methodTag, $table, is_array($join) ? $join : null, $extraTags);
        $this->cache->tag($tags);
        $this->cache->expiresAfter($expire ?? Cache::DEF_LIFETIME);

        if ($this->cache->save()) {
            if ($this->enableLog) {
                $this->log->sysLog('Data is successfully saved to cache!');
            }
        } elseif ($this->enableLog) {
            $this->log->sysLog('Fail to save data to cache!');
        }

        return $data;
    }

    protected function countResultRows(array $result, string $section): int {
        $count = 0;
        if (!isset($result[$section]) || !is_array($result[$section])) {
            return 0;
        }
        foreach ($result[$section] as $group) {
            if (is_array($group)) {
                $count += count($group);
            }
        }
        return $count;
    }

    protected function lastInsertRowId(array $result): ?int {
        if (empty($result['add']) || !is_array($result['add'])) {
            return null;
        }
        $lastGroup = end($result['add']);
        if (!is_array($lastGroup) || $lastGroup === []) {
            return null;
        }
        return (int)end($lastGroup);
    }

    protected function runQueueMutation(string $table, bool $autoClear, callable $queueFn, string $resultSection): int {
        $this->csv->clearQueue();
        $queueFn();
        $result = $this->csv->runQueue();
        $this->csv->clearQueue();
        $this->reloadCsv();

        $rowCount = $this->countResultRows($result, $resultSection);
        if ($rowCount > 0 && $autoClear) {
            $this->delTableCache($table);
            if ($this->enableLog) {
                $this->log->sysLog('Clear cache for table: ' . $table);
            }
        }
        return $rowCount;
    }

    protected function parseColumnNames(array $columns): array {
        $names = [];
        foreach ($columns as $key => $definition) {
            if (is_string($key)) {
                $names[] = $key;
                continue;
            }
            $parts = preg_split('/\s+|\[/', (string)$definition);
            if (is_array($parts) && isset($parts[0])) {
                $name = trim($parts[0]);
                if ($name !== '') {
                    $names[] = $name;
                }
            }
        }
        return $names;
    }

    // Cachable CSV queries //
    public function select(string $table, array|string|null $join, array|string|callable|null $columns = null, array|callable|null $where = null, ?callable $fetchFunc = null, ?array $extraTags = null, ?int $expire = null): ?array {
        $skipCache = is_callable($fetchFunc) || is_callable($columns) || is_callable($where);
        $data = $this->fetchCached('Sel', $table, $join, $columns, $where, $extraTags, $expire, function () use ($where, $columns): array {
            return $this->fetchRows($where, $columns);
        }, $skipCache);

        if (is_callable($fetchFunc) && is_array($data)) {
            foreach ($data as $idx => $row) {
                $data[$idx] = $fetchFunc($row);
            }
        }
        return $data;
    }

    public function get(string $table, array|string|null $join, array|string|null $columns, ?array $where = null, ?array $extraTags = null, ?int $expire = null): ?array {
        $row = $this->fetchCached('Get', $table, $join, $columns, $where, $extraTags, $expire, function () use ($where, $columns): ?array {
            $rows = $this->fetchRows($where, $columns);
            return $rows[0] ?? null;
        });
        return is_array($row) ? $row : null;
    }

    public function has(string $table, array|string|null $join = null, ?array $where = null, ?array $extraTags = null, ?int $expire = null): bool {
        $data = $this->fetchCached('Has', $table, $join, $where, $where, $extraTags, $expire, function () use ($where): bool {
            $parsed = $this->parseWhere($where);
            $rows = $this->csv->search($parsed['criteria']);
            return is_array($rows) && count($rows) > 0;
        });
        return (bool)$data;
    }

    protected function calc(string $type, string $table, array|string|null $join = null, array|string|null $columns = null, ?array $where = null, ?array $extraTags = null, ?int $expire = null): int|string|null {
        $typeList = ['count' => 'Cnt', 'avg' => 'Avg', 'max' => 'Max', 'min' => 'Min', 'sum' => 'Sum'];
        if (!isset($typeList[$type])) {
            if ($this->enableLog) {
                $this->log->sysLog("Invalid value type '$type'!");
            }
            return null;
        }

        $methodTag = $typeList[$type];
        $column = $this->resolveColumn($columns);

        return $this->fetchCached($methodTag, $table, $join, $columns, $where, $extraTags, $expire, function () use ($type, $where, $column): int|string|null {
            $parsed = $this->parseWhere($where);
            $rows = $this->csv->search($parsed['criteria']);
            if ($rows === false) {
                return $type === 'count' ? 0 : null;
            }
            return $this->aggregateRows($rows, $column, $type);
        });
    }

    public function count(string $table, array|string|null $join = null, array|string|null $column = null, ?array $where = null, ?array $extraTags = null, ?int $expire = null): ?int {
        $result = $this->calc('count', $table, $join, $column, $where, $extraTags, $expire);
        return is_int($result) ? $result : (is_numeric($result) ? (int)$result : null);
    }

    public function avg(string $table, array|string|null $join, array|string|null $columns = null, ?array $where = null, ?array $extraTags = null, ?int $expire = null): ?string {
        $result = $this->calc('avg', $table, $join, $columns, $where, $extraTags, $expire);
        return is_null($result) ? null : (string)$result;
    }

    public function max(string $table, array|string|null $join, array|string|null $columns = null, ?array $where = null, ?array $extraTags = null, ?int $expire = null): ?string {
        $result = $this->calc('max', $table, $join, $columns, $where, $extraTags, $expire);
        return is_null($result) ? null : (string)$result;
    }

    public function min(string $table, array|string|null $join, array|string|null $columns = null, ?array $where = null, ?array $extraTags = null, ?int $expire = null): ?string {
        $result = $this->calc('min', $table, $join, $columns, $where, $extraTags, $expire);
        return is_null($result) ? null : (string)$result;
    }

    public function sum(string $table, array|string|null $join, array|string|null $columns = null, ?array $where = null, ?array $extraTags = null, ?int $expire = null): ?string {
        $result = $this->calc('sum', $table, $join, $columns, $where, $extraTags, $expire);
        return is_null($result) ? null : (string)$result;
    }

    // Non-cachable CSV mutations //
    public function insert(string $table, array $values, ?string $primaryKey = null, ?int &$rowInsert = null, bool $autoClear = true): ?PDOStatement {
        $this->csv->clearQueue();
        $this->csv->queueAppend($values);
        $result = $this->csv->runQueue();
        $this->csv->clearQueue();
        $this->reloadCsv();

        $rowCount = $this->countResultRows($result, 'add');
        if ($rowCount > 0) {
            $rowId = $this->lastInsertRowId($result);
            if (!is_null($rowId)) {
                $this->lastInsertId = (string)$rowId;
            }
            if ($autoClear) {
                $this->delTableCache($table);
                if ($this->enableLog) {
                    $this->log->sysLog('Clear cache for table: ' . $table);
                }
            }
        }

        if (!is_null($rowInsert)) {
            $rowInsert = $rowCount;
        }
        if ($this->enableLog) {
            $this->log->sysLog("CSV insert on table: $table\n$rowCount row(s) inserted.");
        }
        return null;
    }

    public function update(string $table, array $data, ?array $where = null, ?int &$rowUpdate = null, bool $autoClear = true): ?PDOStatement {
        $criteria = $this->parseWhere($where)['criteria'];
        $rowCount = $this->runQueueMutation($table, $autoClear, function () use ($criteria, $data): void {
            $this->csv->queueUpdate($criteria, $data);
        }, 'update');

        if (!is_null($rowUpdate)) {
            $rowUpdate = $rowCount;
        }
        if ($this->enableLog) {
            $this->log->sysLog("CSV update on table: $table\n$rowCount row(s) updated.");
        }
        return null;
    }

    public function delete(string $table, mixed $where, ?int &$rowDelete = null, bool $autoClear = true): ?PDOStatement {
        $criteria = is_array($where) ? $this->parseWhere($where)['criteria'] : [];
        if (!is_array($where)) {
            $criteria = [CsvDB::REC_ROW_ID => $where];
        }

        $rowCount = $this->runQueueMutation($table, $autoClear, function () use ($criteria): void {
            $this->csv->queueDelete($criteria);
        }, 'del');

        if (!is_null($rowDelete)) {
            $rowDelete = $rowCount;
        }
        if ($this->enableLog) {
            $this->log->sysLog("CSV delete on table: $table\n$rowCount row(s) deleted.");
        }
        return null;
    }

    public function replace(string $table, array $columns, ?array $where = null, ?int &$rowReplace = null, bool $autoClear = true): ?PDOStatement {
        if ($this->has($table, null, $where, null, null)) {
            return $this->update($table, $columns, $where, $rowReplace, $autoClear);
        }
        return $this->insert($table, $columns, null, $rowReplace, $autoClear);
    }

    public function create(string $table, array $columns, array|string|null $options = null): ?PDOStatement {
        $this->csv->setHeader($this->parseColumnNames($columns));
        $this->csv->createCSVFile(true);
        $this->reloadCsv();

        if ($this->enableLog) {
            $this->log->sysLog("CSV create table: $table");
        }
        return null;
    }

    public function drop(string $table, bool $autoClear = true): ?PDOStatement {
        $this->csv->clearRec();
        $this->csv->save();
        $this->reloadCsv();

        if ($autoClear) {
            $this->delTableCache($table);
            if ($this->enableLog) {
                $this->log->sysLog('Clear cache for table: ' . $table);
            }
        }
        if ($this->enableLog) {
            $this->log->sysLog("CSV drop table: $table");
        }
        return null;
    }

    public function query(string $statement, array $map = []): ?PDOStatement {
        if ($this->enableLog) {
            $this->log->sysLogContext('CSV query is not supported', ['statement' => $statement, 'map' => $map]);
        }
        return null;
    }

    public function rand(string $table, array|string|null $join = null, array|string|null $columns = null, ?array $where = null): array {
        $rows = $this->fetchRows($where, $columns);
        if ($rows === []) {
            return [];
        }
        shuffle($rows);
        if ($this->enableLog) {
            $this->log->sysLogContext("CSV rand on table: $table\n" . count($rows) . ' row(s) queried.', $this->enableTrace ? $rows : null);
        }
        return $rows;
    }

    public function id(?string $name = null): ?string {
        if (!is_null($this->lastInsertId)) {
            return $this->lastInsertId;
        }
        return null;
    }
}
