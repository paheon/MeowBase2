<?php
/**
 * DataSourceInterface.php - Unified array data contract
 *
 * Callers use application field names. select/get/has/count/insert/update/delete
 * always deal with arrays. Writes may be unsupported (canWrite() === false).
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2\DataSource
 */
namespace Paheon\MeowBase2\DataSource;

interface DataSourceInterface {

    public function canWrite(): bool;

    public function select(?array $columns = null, ?array $where = null): array;

    public function get(?array $columns = null, ?array $where = null): ?array;

    public function has(?array $where = null): bool;

    public function count(?array $where = null): int;

    public function insert(array $row): bool;

    public function update(array $data, ?array $where = null): int;

    public function delete(?array $where = null): int;
}
