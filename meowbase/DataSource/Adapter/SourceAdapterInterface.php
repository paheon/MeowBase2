<?php
/**
 * SourceAdapterInterface.php - Internal I/O contract for backing stores
 *
 * Adapters use source field names. select/get/has/count/insert/update/delete
 * always deal with raw arrays. No schema, mapping, or validation.
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2\DataSource\Adapter
 */
namespace Paheon\MeowBase2\DataSource\Adapter;

interface SourceAdapterInterface {

    /**
     * Returns whether this adapter currently allows insert/update/delete.
     */
    public function canWrite(): bool;

    /**
     * Returns raw source-field rows matching $where, optionally projected to $columns.
     *
     * @return list<array<string, mixed>>
     */
    public function select(?array $columns = null, ?array $where = null): array;

    /**
     * Returns the first matching raw row, or null when none match.
     *
     * @return array<string, mixed>|null
     */
    public function get(?array $columns = null, ?array $where = null): ?array;

    /**
     * Returns true when at least one raw row matches $where.
     */
    public function has(?array $where = null): bool;

    /**
     * Returns how many raw rows match $where.
     */
    public function count(?array $where = null): int;

    /**
     * Inserts one raw source-field row. Returns true on success.
     *
     * @param array<string, mixed> $row
     */
    public function insert(array $row): bool;

    /**
     * Merges $data into raw rows matching $where. Returns the affected-row count.
     *
     * @param array<string, mixed> $data
     * @param array<string, mixed>|null $where
     */
    public function update(array $data, ?array $where = null): int;

    /**
     * Deletes raw rows matching $where. Returns the affected-row count.
     *
     * @param array<string, mixed>|null $where
     */
    public function delete(?array $where = null): int;
}
