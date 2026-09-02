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

    public function canWrite(): bool;

    public function select(?array $columns = null, ?array $where = null): array;

    public function get(?array $columns = null, ?array $where = null): ?array;

    public function has(?array $where = null): bool;

    public function count(?array $where = null): int;

    public function insert(array $row): bool;

    public function update(array $data, ?array $where = null): int;

    public function delete(?array $where = null): int;
}
