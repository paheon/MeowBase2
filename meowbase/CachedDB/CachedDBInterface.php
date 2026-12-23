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
    /**
     * Drops cached select/get/has/count/avg/max/min/sum entries for this engine.
     */
    public function delQueryCache():?bool;
    /**
     * Drops cache entries tagged for $table.
     */
    public function delTableCache(string $table):?bool;
    /**
     * Drops cache entries tagged with $tag.
     */
    public function delTagCache(string $tag):?bool;

    // Cachable SQL Statements //
    /**
     * Returns matching rows, using cache unless a callable column, where, or fetchFunc is given.
     * On a miss the result is stored under table tags until $expire (or the default lifetime).
     */
    public function select(string $table, array|string|null $join, array|string|callable|null $columns = null, array|callable|null $where = null, ?callable $fetchFunc = null, ?array $extraTags = null, ?int $expire = null): ?array;    
    /**
     * Returns the first matching row, or null. Cached like select().
     */
    public function get(string $table, array|string|null $join, array|string|null $columns, ?array $where = null, ?array $extraTags = null, ?int $expire = null):?array;
    /**
     * Returns true when at least one row matches. Cached like select().
     */
    public function has(string $table, array|string|null $join = null, ?array $where = null, ?array $extraTags = null, ?int $expire = null): bool;
    /**
     * Returns the matching row count, or null on failure. Cached like select().
     */
    public function count(string $table, array|string|null $join = null, array|string|null $column = null, ?array $where = null, ?array $extraTags = null, ?int $expire = null): ?int;
    /**
     * Returns the average of a column as a string, or null. Cached like select().
     */
    public function avg(string $table, array|string|null $join, array|string|null $columns = null, ?array $where = null, ?array $extraTags = null, ?int $expire = null): ?string;
    /**
     * Returns the maximum of a column as a string, or null. Cached like select().
     */
    public function max(string $table, array|string|null $join, array|string|null $columns = null, ?array $where = null, ?array $extraTags = null, ?int $expire = null): ?string;
    /**
     * Returns the minimum of a column as a string, or null. Cached like select().
     */
    public function min(string $table, array|string|null $join, array|string|null $columns = null, ?array $where = null, ?array $extraTags = null, ?int $expire = null): ?string;
    /**
     * Returns the sum of a column as a string, or null. Cached like select().
     */
    public function sum(string $table, array|string|null $join, array|string|null $columns = null, ?array $where = null, ?array $extraTags = null, ?int $expire = null): ?string;

    // Non-cachable SQL Statements //
    /**
     * Inserts $values. Writes the affected-row count into $rowInsert when provided.
     * When $autoClear is true and rows were inserted, table cache tags are dropped.
     */
    public function insert(string $table, array $values, ?string $primaryKey = null, ?int &$rowInsert = null, bool $autoClear = true): ?PDOStatement;
    /**
     * Updates matching rows. Writes the count into $rowUpdate. May clear table cache.
     */
    public function update(string $table, array $data, ?array $where = null, ?int &$rowUpdate = null, bool $autoClear = true): ?PDOStatement;
    /**
     * Deletes matching rows. Writes the count into $rowDelete. May clear table cache.
     */
    public function delete(string $table, mixed $where, ?int &$rowDelete = null, bool $autoClear = true): ?PDOStatement;
    /**
     * Inserts or updates depending on whether a matching row exists. May clear table cache.
     */
    public function replace(string $table, array $columns, ?array $where = null, ?int &$rowReplace = null, bool $autoClear = true): ?PDOStatement;
    /**
     * Creates the table or CSV header from $columns.
     */
    public function create(string $table, array $columns, array|string|null $options = null): ?PDOStatement;
    /**
     * Drops the table or clears the CSV rows. May clear table cache.
     */
    public function drop(string $table, bool $autoClear = true): ?PDOStatement; 
    /**
     * Runs a raw statement. The CSV engine does not support this and returns null.
     */
    public function query(string $statement, array $map = []): ?PDOStatement;
    /**
     * Returns matching rows in random order. Not cached.
     */
    public function rand(string $table, array|string|null $join = null, array|string|null $columns = null, ?array $where = null): array;
    /**
     * Returns the last insert id, or null when none is available.
     */
    public function id(?string $name = null): ?string;
}
