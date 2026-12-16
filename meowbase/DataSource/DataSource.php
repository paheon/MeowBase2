<?php
/**
 * DataSource.php - Schema mapping, validation, and transform pipeline
 *
 * Presents a SourceAdapterInterface as application-field arrays. Reverse-maps
 * $where/$columns, hydrates rows through type/required/transform/calc, and
 * drops calc/readonly keys on write. has/count use the same pipeline.
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2\DataSource
 */
namespace Paheon\MeowBase2\DataSource;

use Paheon\MeowBase2\DataSource\Adapter\SourceAdapterInterface;
use Paheon\MeowBase2\MeowBase;
use Paheon\MeowBase2\Trait\ErrorCtrl;
use Paheon\MeowBase2\Trait\PropertyCtrl;

class DataSource {

    use PropertyCtrl;
    use ErrorCtrl;

    public const ERR_READ_ONLY = 1;
    public const ERR_MISSING_REQUIRED = 2;
    public const ERR_INVALID_TYPE = 3;
    public const ERR_UNKNOWN_WHERE = 4;
    public const ERR_CALC_FILTER = 5;
    public const ERR_INVALID_WHERE = 6;
    public const ERR_UNKNOWN_COLUMN = 7;
    public const ERR_INVALID_COLUMN = 8;
    public const ERR_ADAPTER = 9;

    private const AND = 'AND';
    private const OR = 'OR';
    private const ORDER = 'ORDER';
    private const LIMIT = 'LIMIT';
    private const GROUP = 'GROUP';
    private const HAVING = 'HAVING';
    private const MATCH = 'MATCH';

    private const RESERVED_WHERE = [
        self::AND,
        self::OR,
        self::ORDER,
        self::LIMIT,
        self::GROUP,
        self::HAVING,
        self::MATCH,
    ];

    protected MeowBase $meow;
    protected SourceAdapterInterface $adapter;
    protected array $schema = [];
    protected bool $skipInvalid = true;

    public function __construct(MeowBase $meow, SourceAdapterInterface $adapter, array $schema = []) {
        $this->denyWrite = array_merge($this->denyWrite, ['meow', 'adapter']);
        $this->meow = $meow;
        $this->adapter = $adapter;
        $this->schema = $schema;
    }

    public function canWrite(): bool {
        return $this->adapter->canWrite();
    }

    public function select(?array $columns = null, ?array $where = null): array {
        $rows = $this->pipelineSelect($columns, $where);
        return $rows ?? [];
    }

    public function get(?array $columns = null, ?array $where = null): ?array {
        $rows = $this->pipelineSelect($columns, $where);
        if ($rows === null) {
            return null;
        }
        return $rows[0] ?? null;
    }

    public function has(?array $where = null): bool {
        return $this->count($where) > 0;
    }

    public function count(?array $where = null): int {
        return count($this->select(null, $where));
    }

    public function insert(array $row): bool {
        if (!$this->canWrite()) {
            return $this->fail('DataSource: adapter is read-only', self::ERR_READ_ONLY, false);
        }
        $code = self::ERR_ADAPTER;
        $prepared = $this->prepareWrite($row, false, $code);
        if (is_string($prepared)) {
            return $this->fail($prepared, $code, false);
        }
        $ok = $this->adapter->insert($prepared);
        if ($ok === false) {
            $this->copyAdapterError();
            $this->throwException($this->lastError, self::ERR_ADAPTER);
            return false;
        }
        return true;
    }

    public function update(array $data, ?array $where = null): int {
        if (!$this->canWrite()) {
            return $this->fail('DataSource: adapter is read-only', self::ERR_READ_ONLY, 0);
        }
        $code = self::ERR_ADAPTER;
        $prepared = $this->prepareWrite($data, true, $code);
        if (is_string($prepared)) {
            return $this->fail($prepared, $code, 0);
        }
        $whereErr = $this->validateWhereFields($where, $code);
        if ($whereErr !== null) {
            return $this->fail($whereErr, $code, 0);
        }
        $sourceWhere = $this->reverseMapWhere($where);
        if ($sourceWhere === false) {
            return $this->fail($this->lastError !== '' ? $this->lastError : 'DataSource: invalid where', self::ERR_INVALID_WHERE, 0);
        }
        $n = $this->adapter->update($prepared, $sourceWhere);
        return $this->writeCountOrFail($n);
    }

    public function delete(?array $where = null): int {
        if (!$this->canWrite()) {
            return $this->fail('DataSource: adapter is read-only', self::ERR_READ_ONLY, 0);
        }
        $code = self::ERR_ADAPTER;
        $whereErr = $this->validateWhereFields($where, $code);
        if ($whereErr !== null) {
            return $this->fail($whereErr, $code, 0);
        }
        $sourceWhere = $this->reverseMapWhere($where);
        if ($sourceWhere === false) {
            return $this->fail($this->lastError !== '' ? $this->lastError : 'DataSource: invalid where', self::ERR_INVALID_WHERE, 0);
        }
        $n = $this->adapter->delete($sourceWhere);
        return $this->writeCountOrFail($n);
    }

    private function fail(string $message, int $code, mixed $empty): mixed {
        $this->lastError = $message;
        $this->throwException($message, $code);
        return $empty;
    }

    private function copyAdapterError(): void {
        $this->lastError = (string) $this->adapter->lastError;
    }

    private function writeCountOrFail(int $n): int {
        $adapterError = (string) $this->adapter->lastError;
        if ($n === 0 && $adapterError !== '') {
            return $this->fail($adapterError, self::ERR_ADAPTER, 0);
        }
        $this->lastError = '';
        return $n;
    }

    private function sourceName(string $appField): ?string {
        if ($this->schema === []) {
            return $appField;
        }
        if (!isset($this->schema[$appField]) || $this->isCalc($appField)) {
            return null;
        }
        $spec = $this->schema[$appField];
        if (isset($spec['source']) && is_string($spec['source']) && $spec['source'] !== '') {
            return $spec['source'];
        }
        return $appField;
    }

    private function isCalc(string $appField): bool {
        return isset($this->schema[$appField]['calc']);
    }

    /**
     * @param array<string, mixed>|null $where
     * @return array<string, mixed>|false|null
     */
    private function reverseMapWhere(?array $where): array|false|null {
        if ($where === null) {
            return null;
        }
        $out = [];
        foreach ($where as $key => $value) {
            if (is_int($key) && is_array($value)) {
                $mapped = $this->reverseMapWhere($value);
                if ($mapped === false) {
                    return false;
                }
                $out[$key] = $mapped;
                continue;
            }
            $keyStr = (string) $key;
            if (in_array($keyStr, self::RESERVED_WHERE, true)) {
                if (($keyStr === self::AND || $keyStr === self::OR || $keyStr === self::HAVING) && is_array($value)) {
                    $mapped = $this->reverseMapWhere($value);
                    if ($mapped === false) {
                        return false;
                    }
                    $out[$keyStr] = $mapped;
                } elseif ($keyStr === self::ORDER || $keyStr === self::GROUP) {
                    $mapped = $this->reverseMapOrderOrGroup($value);
                    if ($mapped === false) {
                        return false;
                    }
                    $out[$keyStr] = $mapped;
                } else {
                    $out[$keyStr] = $value;
                }
                continue;
            }
            $field = $keyStr;
            $suffix = '';
            if (preg_match('/^(.+)(\[.*\])$/', $keyStr, $m) === 1) {
                $field = $m[1];
                $suffix = $m[2];
            }
            $source = $this->sourceName($field);
            if ($source === null) {
                return false;
            }
            $out[$source . $suffix] = $value;
        }
        return $out;
    }

    private function reverseMapOrderOrGroup(mixed $value): mixed {
        if (is_string($value)) {
            $source = $this->sourceName($value);
            return $source ?? false;
        }
        if (!is_array($value)) {
            return $value;
        }
        $out = [];
        foreach ($value as $k => $v) {
            if (is_int($k) && is_string($v)) {
                $source = $this->sourceName($v);
                if ($source === null) {
                    return false;
                }
                $out[$k] = $source;
                continue;
            }
            $source = $this->sourceName((string) $k);
            if ($source === null) {
                return false;
            }
            $out[$source] = $v;
        }
        return $out;
    }

    /**
     * @param list<string>|null $columns
     * @return list<string>|string|null
     */
    private function reverseMapColumns(?array $columns): array|string|null {
        if ($columns === null) {
            return null;
        }
        $out = [];
        foreach ($columns as $col) {
            if (!is_string($col)) {
                continue;
            }
            if ($this->isCalc($col)) {
                continue;
            }
            $source = $this->sourceName($col);
            if ($source === null) {
                return 'DataSource: unknown column: ' . $col;
            }
            $out[] = $source;
        }
        return $out;
    }

    /**
     * @param array<string, mixed>|null $where
     */
    private function validateWhereFields(?array $where, int &$code): ?string {
        if ($where === null || $this->schema === []) {
            return null;
        }
        foreach ($where as $key => $value) {
            if (is_int($key) && is_array($value)) {
                $err = $this->validateWhereFields($value, $code);
                if ($err !== null) {
                    return $err;
                }
                continue;
            }
            $keyStr = (string) $key;
            if (in_array($keyStr, self::RESERVED_WHERE, true)) {
                if (($keyStr === self::AND || $keyStr === self::OR || $keyStr === self::HAVING) && is_array($value)) {
                    $err = $this->validateWhereFields($value, $code);
                    if ($err !== null) {
                        return $err;
                    }
                } elseif ($keyStr === self::ORDER || $keyStr === self::GROUP) {
                    $err = $this->validateOrderOrGroupFields($value, $code);
                    if ($err !== null) {
                        return $err;
                    }
                }
                continue;
            }
            $field = $keyStr;
            if (preg_match('/^(.+)(\[.*\])$/', $keyStr, $m) === 1) {
                $field = $m[1];
            }
            $err = $this->validateWhereFieldName($field, $code);
            if ($err !== null) {
                return $err;
            }
        }
        return null;
    }

    private function validateOrderOrGroupFields(mixed $value, int &$code): ?string {
        if (is_string($value)) {
            return $this->validateWhereFieldName($value, $code);
        }
        if (!is_array($value)) {
            return null;
        }
        foreach ($value as $k => $v) {
            $field = (is_int($k) && is_string($v)) ? $v : (string) $k;
            $err = $this->validateWhereFieldName($field, $code);
            if ($err !== null) {
                return $err;
            }
        }
        return null;
    }

    private function validateWhereFieldName(string $field, int &$code): ?string {
        if (!isset($this->schema[$field])) {
            $code = self::ERR_UNKNOWN_WHERE;
            return 'DataSource: unknown where field: ' . $field;
        }
        if ($this->isCalc($field)) {
            $code = self::ERR_CALC_FILTER;
            return 'DataSource: cannot filter on calc field: ' . $field;
        }
        return null;
    }

    /**
     * @param list<string>|null $columns
     */
    private function validateColumnFields(?array $columns, int &$code): ?string {
        if ($columns === null || $this->schema === []) {
            return null;
        }
        foreach ($columns as $col) {
            if (!is_string($col)) {
                $code = self::ERR_INVALID_COLUMN;
                return 'DataSource: invalid column name';
            }
            if (!isset($this->schema[$col])) {
                $code = self::ERR_UNKNOWN_COLUMN;
                return 'DataSource: unknown column: ' . $col;
            }
        }
        return null;
    }

    /**
     * @param array<string, mixed> $raw
     * @return array<string, mixed>|string
     */
    private function mapRow(array $raw, int &$code): array|string {
        if ($this->schema === []) {
            return $raw;
        }
        $mapped = [];
        foreach ($this->schema as $field => $spec) {
            if ($this->isCalc($field)) {
                continue;
            }
            $source = $this->sourceName($field);
            if ($source !== null && array_key_exists($source, $raw)) {
                $mapped[$field] = $raw[$source];
            }
        }
        foreach ($this->schema as $field => $spec) {
            if ($this->isCalc($field) || !array_key_exists($field, $mapped)) {
                continue;
            }
            $type = $spec['type'] ?? null;
            if (is_string($type) && $type !== '') {
                $mapped[$field] = $this->coerce($mapped[$field], $type);
            }
        }
        foreach ($this->schema as $field => $spec) {
            if ($this->isCalc($field)) {
                continue;
            }
            $required = (bool) ($spec['required'] ?? false);
            $present = array_key_exists($field, $mapped);
            $value = $present ? $mapped[$field] : null;
            if ($required && (!$present || $value === null || $value === '')) {
                $code = self::ERR_MISSING_REQUIRED;
                return 'DataSource: missing required field: ' . $field;
            }
            $type = $spec['type'] ?? null;
            if ($present && is_string($type) && $type !== '') {
                $err = $this->validateType($mapped[$field], $type);
                if ($err !== null) {
                    $code = self::ERR_INVALID_TYPE;
                    return 'DataSource: invalid type for ' . $field . ': ' . $err;
                }
            }
        }
        foreach ($this->schema as $field => $spec) {
            if ($this->isCalc($field) || !array_key_exists($field, $mapped)) {
                continue;
            }
            $transform = $spec['transform'] ?? null;
            if (is_callable($transform)) {
                $mapped[$field] = $transform($mapped[$field], $mapped);
            }
        }
        foreach ($this->schema as $field => $spec) {
            $calc = $spec['calc'] ?? null;
            if (is_callable($calc)) {
                $mapped[$field] = $calc($mapped);
            }
        }
        return $mapped;
    }

    private function coerce(mixed $v, string $type): mixed {
        return match ($type) {
            'int' => (is_array($v) || is_object($v)) ? $v : (int) $v,
            'float' => (is_array($v) || is_object($v)) ? $v : (float) $v,
            'string' => (is_array($v) || is_object($v)) ? $v : (string) $v,
            'bool' => $this->coerceBool($v),
            'array' => $this->coerceArray($v),
            'datetime' => $this->coerceDateTime($v),
            default => $v,
        };
    }

    private function coerceBool(mixed $v): bool {
        if ($v === null || $v === false || $v === 0 || $v === 0.0 || $v === '' || $v === '0') {
            return false;
        }
        if (is_string($v) && in_array(strtolower($v), ['false', 'no'], true)) {
            return false;
        }
        return true;
    }

    private function coerceArray(mixed $v): mixed {
        if (is_array($v)) {
            return $v;
        }
        if (is_string($v)) {
            $decoded = json_decode($v, true);
            return is_array($decoded) ? $decoded : $v;
        }
        return $v;
    }

    private function coerceDateTime(mixed $v): mixed {
        if (is_int($v) || is_float($v) || (is_string($v) && is_numeric($v))) {
            return date('Y-m-d H:i:s', (int) $v);
        }
        if (is_string($v)) {
            return $v;
        }
        return $v;
    }

    private function validateType(mixed $v, string $type): ?string {
        return match ($type) {
            'int' => gettype($v) === 'integer' ? null : 'expected int',
            'float' => gettype($v) === 'double' ? null : 'expected float',
            'string' => gettype($v) === 'string' ? null : 'expected string',
            'bool' => gettype($v) === 'boolean' ? null : 'expected bool',
            'array' => is_array($v) ? null : 'expected array',
            'datetime' => (is_string($v) && $v !== '') ? null : 'expected datetime string',
            default => null,
        };
    }

    /**
     * @param array<string, mixed> $row
     * @param list<string>|null $columns
     * @return array<string, mixed>
     */
    private function project(array $row, ?array $columns): array {
        if ($columns === null) {
            return $row;
        }
        $out = [];
        foreach ($columns as $col) {
            if (!is_string($col)) {
                continue;
            }
            if (array_key_exists($col, $row)) {
                $out[$col] = $row[$col];
            }
        }
        return $out;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>|string
     */
    private function prepareWrite(array $row, bool $partial, int &$code): array|string {
        if ($this->schema !== []) {
            $clean = [];
            foreach ($this->schema as $field => $spec) {
                if (array_key_exists($field, $row)) {
                    $clean[$field] = $row[$field];
                }
            }
            $row = $clean;
        }
        foreach ($this->schema as $field => $spec) {
            if ($this->isCalc($field)) {
                continue;
            }
            $required = (bool) ($spec['required'] ?? false);
            $present = array_key_exists($field, $row);
            if ($partial && !$present) {
                continue;
            }
            $value = $present ? $row[$field] : null;
            $type = $spec['type'] ?? null;
            if ($present && is_string($type) && $type !== '') {
                $row[$field] = $this->coerce($value, $type);
                $value = $row[$field];
            }
            if ($required && (!$present || $value === null || $value === '')) {
                $code = self::ERR_MISSING_REQUIRED;
                return 'DataSource: missing required field: ' . $field;
            }
            if ($present && is_string($type) && $type !== '') {
                $err = $this->validateType($row[$field], $type);
                if ($err !== null) {
                    $code = self::ERR_INVALID_TYPE;
                    return 'DataSource: invalid type for ' . $field . ': ' . $err;
                }
            }
        }
        foreach ($this->schema as $field => $spec) {
            if ($this->isCalc($field) || (($spec['readonly'] ?? false) === true)) {
                unset($row[$field]);
            }
        }
        $out = [];
        foreach ($row as $field => $value) {
            $source = $this->sourceName((string) $field);
            if ($source === null) {
                continue;
            }
            $out[$source] = $value;
        }
        return $out;
    }

    /**
     * @param list<string>|null $columns
     * @param array<string, mixed>|null $where
     * @return list<array<string, mixed>>|null
     */
    private function pipelineSelect(?array $columns, ?array $where): array|null {
        $code = self::ERR_ADAPTER;
        $colErr = $this->validateColumnFields($columns, $code);
        if ($colErr !== null) {
            return $this->fail($colErr, $code, null);
        }
        $whereErr = $this->validateWhereFields($where, $code);
        if ($whereErr !== null) {
            return $this->fail($whereErr, $code, null);
        }
        $sourceWhere = $this->reverseMapWhere($where);
        if ($sourceWhere === false) {
            return $this->fail($this->lastError !== '' ? $this->lastError : 'DataSource: invalid where', self::ERR_INVALID_WHERE, null);
        }
        $sourceColumns = $this->reverseMapColumns($columns);
        if (is_string($sourceColumns)) {
            return $this->fail($sourceColumns, self::ERR_UNKNOWN_COLUMN, null);
        }
        if ($this->schema !== []) {
            $sourceColumns = $this->reverseMapColumns(array_keys($this->schema));
            if (is_string($sourceColumns)) {
                return $this->fail($sourceColumns, self::ERR_UNKNOWN_COLUMN, null);
            }
        }
        $rawRows = $this->adapter->select($sourceColumns, $sourceWhere);
        $adapterError = (string) $this->adapter->lastError;
        if ($rawRows === [] && $adapterError !== '') {
            return $this->fail($adapterError, self::ERR_ADAPTER, null);
        }
        $this->lastError = '';
        $out = [];
        foreach ($rawRows as $raw) {
            if (!is_array($raw)) {
                continue;
            }
            $mapped = $this->mapRow($raw, $code);
            if (is_string($mapped)) {
                if ($this->skipInvalid) {
                    $this->lastError = $mapped;
                    $this->meow->log->sysLog(__METHOD__ . ' - ' . $mapped);
                    continue;
                }
                return $this->fail($mapped, $code, null);
            }
            $out[] = $this->project($mapped, $columns);
        }
        return $out;
    }
}
