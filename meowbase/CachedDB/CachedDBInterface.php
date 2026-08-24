<?php
/**
 * CachedDBInterface.php - Medoo-style query contract for CachedDB engines
 *
 * Shared read/write API implemented by CachedDBCSV and CachedDBSQL: select, get,
 * has, count, insert, update, delete, and cache-key helpers. Reads build a
 * deterministic cache key; mutations with autoClear drop table-tagged cache
 * entries so callers do not serve stale data.
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2\CachedDB
 */
namespace Paheon\MeowBase2\CachedDB;

use \PDOStatement;

interface CachedDBInterface {

    /**
     * @property bool $enableCache
     * @property bool $enableLog
     * @property bool $enableTrace
     */

    // Cache Management //
    public function delQueryCache():?bool;
    public function delTableCache(string $table):?bool;
    public function delTagCache(string $tag):?bool;

    // Cachable SQL Statements //
    public function select(string $table, array|string|null $join, array|string|callable|null $columns = null, array|callable|null $where = null, ?callable $fetchFunc = null, ?array $extraTags = null, ?int $expire = null): ?array;    
    public function get(string $table, array|string|null $join, array|string|null $columns, ?array $where = null, ?array $extraTags = null, ?int $expire = null):?array;
    public function has(string $table, array|string|null $join = null, ?array $where = null, ?array $extraTags = null, ?int $expire = null): bool;
    public function count(string $table, array|string|null $join = null, array|string|null $column = null, ?array $where = null, ?array $extraTags = null, ?int $expire = null): ?int;
    public function avg(string $table, array|string|null $join, array|string|null $columns = null, ?array $where = null, ?array $extraTags = null, ?int $expire = null): ?string;
    public function max(string $table, array|string|null $join, array|string|null $columns = null, ?array $where = null, ?array $extraTags = null, ?int $expire = null): ?string;
    public function min(string $table, array|string|null $join, array|string|null $columns = null, ?array $where = null, ?array $extraTags = null, ?int $expire = null): ?string;
    public function sum(string $table, array|string|null $join, array|string|null $columns = null, ?array $where = null, ?array $extraTags = null, ?int $expire = null): ?string;

    // Non-cachable SQL Statements //
    public function insert(string $table, array $values, ?string $primaryKey = null, ?int &$rowInsert = null, bool $autoClear = true): ?PDOStatement;
    public function update(string $table, array $data, ?array $where = null, ?int &$rowUpdate = null, bool $autoClear = true): ?PDOStatement;
    public function delete(string $table, mixed $where, ?int &$rowDelete = null, bool $autoClear = true): ?PDOStatement;
    public function replace(string $table, array $columns, ?array $where = null, ?int &$rowReplace = null, bool $autoClear = true): ?PDOStatement;
    public function create(string $table, array $columns, array|string|null $options = null): ?PDOStatement;
    public function drop(string $table, bool $autoClear = true): ?PDOStatement; 
    public function query(string $statement, array $map = []): ?PDOStatement;
    public function rand(string $table, array|string|null $join = null, array|string|null $columns = null, ?array $where = null): array;
    public function id(?string $name = null): ?string;
}
