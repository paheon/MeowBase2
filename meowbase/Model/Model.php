<?php
/**
 * Model.php - Application model backed by one or more DataSources
 *
 * A controller builds the DataSource instances (adapter + schema) and injects
 * them here. One DataSource, a list, or a name => DataSource map are all
 * accepted. An empty list throws ERR_MISSING_SOURCE. find/select/update/delete
 * take a where array. insert writes one row. merge() calls the callback for
 * each matching row and keeps the array it returns. The default source is
 * $defaultSource when set, otherwise the first injected source. There is no
 * run() method.
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2\Model
 */
namespace Paheon\MeowBase2\Model;

use InvalidArgumentException;
use Paheon\MeowBase2\DataSource\DataSource;
use Paheon\MeowBase2\MeowBase;
use Paheon\MeowBase2\Trait\ErrorCtrl;
use Paheon\MeowBase2\Trait\PropertyCtrl;

class Model {

    use PropertyCtrl;
    use ErrorCtrl;

    public const ERR_DEFAULT_SOURCE = 2;
    public const ERR_UNKNOWN_SOURCE = 3;
    public const ERR_EMPTY_SOURCE_NAME = 4;
    public const ERR_DUPLICATE_SOURCE_NAME = 5;
    public const ERR_MISSING_SOURCE = 6;
    public const ERR_INVALID_SOURCE = 7;
    public const ERR_MERGE = 8;

    protected MeowBase $meow;

    /** @var array<string, DataSource> */
    protected array $sources = [];

    /** Source used when a call omits the name. Set in the constructor. */
    protected string $defaultSource = '';

    /**
     * Stores the injected DataSource map and picks the default source name.
     * A single DataSource is stored under the name "default". An empty list,
     * a missing default name, or a non-DataSource entry throws.
     *
     * @param DataSource|array<int|string, DataSource> $dataSource One source, a list, or a name => source map. Built by the controller.
     */
    public function __construct(MeowBase $meow, array|DataSource|null $dataSource = null, string $defaultSource = '') {
        $this->denyWrite = array_merge($this->denyWrite, ['meow', 'sources', 'defaultSource']);
        $this->meow = $meow;
        $this->exceptionClass = InvalidArgumentException::class;
        $this->useException = true;
        $this->sources = $this->normalizeSources($dataSource ?? []);
        if ($defaultSource) {
            if (!isset($this->sources[$defaultSource])) {
                $this->lastError = 'Default DataSource "' . $defaultSource . '" was not injected';
                $this->throwException($this->lastError, self::ERR_DEFAULT_SOURCE);
            }
            $this->defaultSource = $defaultSource;
        } else {
            $first = array_key_first($this->sources);
            $this->defaultSource = $first === null ? '' : (string) $first;
        } 
    }

    /**
     * Get the DataSource by name.
     * @param string|null $name
     * @return DataSource
     */
    public function getDataSource(?string $name = null): DataSource {
        $name ??= $this->resolvedDefaultName();
        if (!isset($this->sources[$name])) {
            $this->lastError = 'Unknown DataSource: ' . $name;
            $this->throwException($this->lastError, self::ERR_UNKNOWN_SOURCE);
        }
        return $this->sources[$name];
    }

    /**
     * Forwards to DataSource::get() on the named (or default) source and returns
     * the first matching application-field row, or null when none match.
     * Copies the DataSource lastError onto this model.
     *
     * @param array<string, mixed> $where
     */
    public function find(array $where, ?string $source = null): ?array {
        $ds = $this->getDataSource($source);
        $row = $ds->get(null, $where);
        $this->lastError = (string) $ds->lastError;
        return is_array($row) ? $row : null;
    }

    /**
     * Forwards to DataSource::select() on the named (or default) source and
     * returns every matching application-field row. Copies lastError from the source.
     *
     * @param array<string, mixed>|null $where
     * @return array<int, array<string, mixed>>
     */
    public function select(?string $source = null, ?array $where = null): array {
        $ds = $this->getDataSource($source);
        $rows = $ds->select(null, $where);
        $this->lastError = (string) $ds->lastError;
        return $rows;
    }

    /**
     * Forwards a single-row insert to DataSource::insert() on the named (or default)
     * source. Returns true on success and copies lastError from the source.
     *
     * @param array<string, mixed> $data
     */
    public function insert(array $data, ?string $source = null): bool {
        $ds = $this->getDataSource($source);
        $ok = $ds->insert($data);
        $this->lastError = (string) $ds->lastError;
        return $ok;
    }

    /**
     * Forwards to DataSource::update() on the named (or default) source.
     * Returns the number of rows changed and copies lastError from the source.
     *
     * @param array<string, mixed> $where
     * @param array<string, mixed> $data
     */
    public function update(array $where, array $data, ?string $source = null): int {
        $ds = $this->getDataSource($source);
        $count = $ds->update($data, $where);
        $this->lastError = (string) $ds->lastError;
        return $count;
    }

    /**
     * Forwards to DataSource::delete() on the named (or default) source.
     * Returns the number of rows removed and copies lastError from the source.
     *
     * @param array<string, mixed> $where
     */
    public function delete(array $where, ?string $source = null): int {
        $ds = $this->getDataSource($source);
        $count = $ds->delete($where);
        $this->lastError = (string) $ds->lastError;
        return $count;
    }

    /**
     * Partial view of $from. $view is called for each matching row and must
     * return the columns to keep. Use $model->getDataSource() inside $view
     * to read any other injected source.
     *
     * @param callable(array<string, mixed> $row, Model $model): array<string, mixed> $view
     * @param array<string, mixed>|null $where
     * @return list<array<string, mixed>>
     */
    public function merge(string $from, callable $view, ?array $where = null): array {
        $this->lastError = '';
        $rows = $this->select($from, $where);
        $merged = [];
        foreach ($rows as $row) {
            $partial = $view($row, $this);
            if (!is_array($partial)) {
                $this->lastError = 'Model merge must return an array';
                $this->throwException($this->lastError, self::ERR_MERGE);
            }
            $merged[] = $partial;
        }
        return $merged;
    }

    /**
     * Turns a DataSource, list, or name map into a name => DataSource array.
     * Integer keys become numeric names. Empty names, duplicates, a missing
     * source, or a non-DataSource value throw.
     *
     * @param DataSource|array<int|string, mixed> $dataSource
     * @return array<string, DataSource>
     */
    protected function normalizeSources(DataSource|array $dataSource): array {
        $this->lastError = '';
        if ($dataSource instanceof DataSource) {
            $name = $this->defaultSource !== '' ? $this->defaultSource : 'default';
            return [$name => $dataSource];
        }
        if ($dataSource === []) {
            $this->lastError = 'Model requires at least one DataSource';
            $this->throwException($this->lastError, self::ERR_MISSING_SOURCE);
            return [];
        }

        $sources = [];
        foreach ($dataSource as $key => $source) {
            if (!$source instanceof DataSource) {
                $this->lastError = 'Each Model data source must be a DataSource';
                $this->throwException($this->lastError, self::ERR_INVALID_SOURCE);
                return [];
            }
            $name = is_int($key) ? (string) $key : $key;
            if ($name === '') {
                $this->lastError = 'DataSource name must not be empty';
                $this->throwException($this->lastError, self::ERR_EMPTY_SOURCE_NAME);
                return [];
            }
            if (isset($sources[$name])) {
                $this->lastError = 'Duplicate DataSource name: ' . $name;
                $this->throwException($this->lastError, self::ERR_DUPLICATE_SOURCE_NAME);
                return [];
            }
            $sources[$name] = $source;
        }
        return $sources;
    }

    /**
     * Returns the default source name: $defaultSource when set, otherwise the
     * first key in $sources (empty string when no sources were injected).
     */
    protected function resolvedDefaultName(): string {
        if ($this->defaultSource !== '') {
            return $this->defaultSource;
        }
        return (string) array_key_first($this->sources);
    }
}
