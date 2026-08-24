# CachedDB — Cached Database Layer

[正體中文](../zh-Hant/CachedDB.md)

## Design Philosophy

The `CachedDB` component provides a unified, cache-aware database access layer supporting both SQL databases (via Medoo) and flat CSV files (via [CsvDB](CsvDB.md)). It abstracts away the underlying storage mechanism, allowing the application to switch between a lightweight CSV backend and a robust SQL engine without changing the data access code. It natively integrates with the [Cache](Cache.md) component to automatically cache query results and invalidate them when mutations (inserts, updates, deletes) occur.

## How it works & when to use

`CachedDB` implements `CachedDBInterface` with two primary engines: `CachedDBSQL` (wrapping Medoo) and `CachedDBCSV` (wrapping `CsvDB`).

When a read operation (`select()`, `get()`, `has()`, `count()`, etc.) is called, it generates a deterministic cache key based on the query parameters. If `enableCache` is true and a cache hit occurs, it returns the cached data immediately. If it misses, it queries the underlying engine, caches the result, and tags the cache entry with the table name.

When a mutation operation (`insert()`, `update()`, `delete()`, `replace()`, etc.) is performed with `$autoClear = true`, it automatically invalidates all cache entries tagged with the mutated table's name.

**When to use:**
- When you need a unified query builder syntax (Medoo-style) for both SQL databases and CSV files.
- To drastically improve read performance by automatically caching database queries.
- When you want to effortlessly clear relevant caches upon data mutation.
- As the primary database interaction layer for models or controllers.

*Note: Both implementations use `PropertyCtrl` to prevent dynamic property creation.*

## Lifecycle

Cache-aside for reads; table-tagged invalidation on writes (`$autoClear = true`).

```text
CachedDBFactory::create / createFromConfig / Container
        │
        ▼
CachedDBSQL  or  CachedDBCSV   (+ Cache + SysLog)
        │
        ├─ READ  (select / get / has / count / …)
        │     1. build deterministic cache key
        │     2. if enableCache && Cache hit → return
        │     3. else query engine → Cache set + table tags → return
        │
        └─ WRITE (insert / update / delete / replace / drop, autoClear)
              1. mutate underlying engine
              2. delTableCache(table) / tag invalidate
```

| Step | Who | What |
|------|-----|------|
| Create | `CachedDBFactory` / DI | Pick `ENGINE_SQL` or `ENGINE_CSV`; wire `Cache` + `SysLog` |
| Read miss | `CachedDB*` | Query Medoo / CsvDB; store under key; tag with table name |
| Read hit | `Cache` | Return cached payload; no DB round-trip |
| Write | `CachedDB*` | Mutate storage; with `$autoClear=true` clear that table’s tagged entries |
| Manual clear | App | `delTableCache($table)`, `delTagCache($tag)`, `delQueryCache()` |

Toggle with `$db->enableCache = false` for cold measurements (see `demo.php` CachedDB section). Config lives under `meowbase-data/config/CachedDB/`.

## Usage

```php
use Paheon\MeowBase2\CachedDB\CachedDBInterface;
use Paheon\MeowBase2\CachedDB\CachedDBFactory;

// Method 1: Using DI Container (recommended — needs factory-shaped Config)
$db = $container->get(CachedDBInterface::class);

// Method 2: Manual instantiation via factory (demo.php style)
$db = CachedDBFactory::create([
    'engine' => CachedDBFactory::ENGINE_SQL,
    'sql' => [
        'type' => 'mysql',
        'database' => 'mydb',
        'server' => 'localhost',
        'username' => 'user',
        'password' => 'pass'
    ]
], $cache, $log);
```

## Examples

### 1. CSV engine from shipped `localDB` block

```php
$local = $config->getConfigByPath('CachedDB/localDB');
$db = CachedDBFactory::create([
    'engine' => CachedDBFactory::ENGINE_CSV,
    'enableCache' => true,
    'csv' => [
        'path' => $local['path'] . '/users.csv',
    ],
], $cache, $log);

// Explicit join=null style for CSV
$user = $db->get('users', null, '*', ['id' => 123]);
$rows = $db->select('users', null, ['id', 'name'], ['status' => 'active']);
```

### 2. SQL engine (Medoo-style args) + cache hit

```php
$mysql = $config->getConfigByPath('CachedDB/mysql');
$db = CachedDBFactory::create([
    'engine' => CachedDBFactory::ENGINE_SQL,
    'enableCache' => true,
    'sql' => $mysql,
], $cache, $log);

$user = $db->get('users', '*', ['id' => 123]);          // miss → DB + cache
$userAgain = $db->get('users', '*', ['id' => 123]);     // hit → Cache only
$exists = $db->has('users', ['email' => 'test@example.com']);
```

### 3. Mutation invalidates table cache

```php
$db->insert('users', ['name' => 'Alice', 'status' => 'active']);
$db->update('users', ['status' => 'inactive'], ['id' => 123]);
$db->delete('users', ['status' => 'banned']);
// Each of the above uses $autoClear = true by default → delTableCache('users')

// Skip auto-clear for bulk import, then clear once:
$db->insert('users', $batch, null, $n, false);
$db->delTableCache('users');
```

### 4. Aggregations and manual cache control

```php
$total = $db->count('users', null, '*', ['status' => 'active']);
$maxAge = $db->max('users', null, 'age');

$db->enableCache = false;   // force live queries
$db->enableCache = true;
$db->delQueryCache();       // wipe all CachedDB query caches
```

### 5. Factory / DI root shape (override named blocks)

```php
// Required shape for CachedDBFactory::createFromConfig() / Container
$config->data['CachedDB'] = [
    'engine' => CachedDBFactory::ENGINE_CSV,
    'enableCache' => true,
    'enableLog' => false,
    'csv' => ['path' => MEOWBASE_DATA_PATH . '/db/app.csv'],
];
$db = $container->get(CachedDBInterface::class);
```

## Common members (concise)

- `select($table, $join, $columns, $where)`: Fetches multiple rows. Cachable.
- `get($table, $join, $columns, $where)`: Fetches a single row. Cachable.
- `has($table, $join, $where)`: Checks if a record exists. Cachable.
- `insert($table, $values, $primaryKey, &$rowInsert, $autoClear)`: Inserts new records. Clears cache by default.
- `update($table, $data, $where, &$rowUpdate, $autoClear)`: Updates existing records. Clears cache by default.
- `delete($table, $where, &$rowDelete, $autoClear)`: Deletes records. Clears cache by default.
- `count($table, $join, $column, $where)`: Returns the number of records. Cachable.

## Public API Reference

### `Paheon\MeowBase2\CachedDB\CachedDBInterface`

| Type | Member | Description |
| ---- | ------ | ----------- |
| `method` | `delQueryCache(): ?bool` | Deletes all query caches across tables. |
| `method` | `delTableCache(string $table): ?bool` | Deletes cache specific to a table. |
| `method` | `delTagCache(string $tag): ?bool` | Deletes cache by a specific tag. |
| `method` | `select(string $table, array\|string\|null $join, array\|string\|callable\|null $columns = null, array\|callable\|null $where = null, ?callable $fetchFunc = null, ?array $extraTags = null, ?int $expire = null): ?array` | Selects multiple rows. |
| `method` | `get(string $table, array\|string\|null $join, array\|string\|null $columns, ?array $where = null, ?array $extraTags = null, ?int $expire = null): ?array` | Gets a single row. |
| `method` | `has(string $table, array\|string\|null $join = null, ?array $where = null, ?array $extraTags = null, ?int $expire = null): bool` | Checks if a record exists. |
| `method` | `count(string $table, array\|string\|null $join = null, array\|string\|null $column = null, ?array $where = null, ?array $extraTags = null, ?int $expire = null): ?int` | Counts the number of rows. |
| `method` | `avg(string $table, array\|string\|null $join, array\|string\|null $columns = null, ?array $where = null, ?array $extraTags = null, ?int $expire = null): ?string` | Calculates the average value of a column. |
| `method` | `max(string $table, array\|string\|null $join, array\|string\|null $columns = null, ?array $where = null, ?array $extraTags = null, ?int $expire = null): ?string` | Finds the maximum value of a column. |
| `method` | `min(string $table, array\|string\|null $join, array\|string\|null $columns = null, ?array $where = null, ?array $extraTags = null, ?int $expire = null): ?string` | Finds the minimum value of a column. |
| `method` | `sum(string $table, array\|string\|null $join, array\|string\|null $columns = null, ?array $where = null, ?array $extraTags = null, ?int $expire = null): ?string` | Calculates the sum of a column. |
| `method` | `insert(string $table, array $values, ?string $primaryKey = null, ?int &$rowInsert = null, bool $autoClear = true): ?PDOStatement` | Inserts new records into the table. |
| `method` | `update(string $table, array $data, ?array $where = null, ?int &$rowUpdate = null, bool $autoClear = true): ?PDOStatement` | Updates records in the table. |
| `method` | `delete(string $table, mixed $where, ?int &$rowDelete = null, bool $autoClear = true): ?PDOStatement` | Deletes records from the table. |
| `method` | `replace(string $table, array $columns, ?array $where = null, ?int &$rowReplace = null, bool $autoClear = true): ?PDOStatement` | Replaces records in the table. |
| `method` | `create(string $table, array $columns, array\|string\|null $options = null): ?PDOStatement` | Creates a new table. |
| `method` | `drop(string $table, bool $autoClear = true): ?PDOStatement` | Drops a table. |
| `method` | `query(string $statement, array $map = []): ?PDOStatement` | Executes a raw SQL/CSV query. |
| `method` | `rand(string $table, array\|string\|null $join = null, array\|string\|null $columns = null, ?array $where = null): array` | Fetches random rows. |
| `method` | `id(?string $name = null): ?string` | Gets the last inserted ID. |

### `Paheon\MeowBase2\CachedDB\CachedDBSQL`

*Implementation-only public members.*

| Type | Member | Description |
| ---- | ------ | ----------- |
| `bool` | `$enableCache` | Toggle cache operations (`true` by default). |
| `bool` | `$enableLog` | Toggle logging operations. |
| `bool` | `$enableTrace` | Toggle trace query data and cache key in logs. |
| `method` | `getSQLError(): ?array` | Gets the SQL error message from PDO. |
| `method` | `getCacheKey(string $method, string $table, string\|array\|null $join = null, string\|array\|null $columns = null, ?array $where = null): string` | Generates a deterministic cache key. |
| `method` | `query(string $statement, array $map = [], ?array &$data = null): ?PDOStatement` | Executes a raw SQL query and optionally fetches all data into `$data`. |
| `method` | `static raw(string $string, array $map = []): Medoo\Raw` | Creates a raw Medoo object for complex queries. |
| `method` | `quote(string $string): string` | Quotes a string for use in a query. |
| `method` | `action(callable $actions): void` | Executes a transaction. |

### `Paheon\MeowBase2\CachedDB\CachedDBCSV`

*Implementation-only public members.*

| Type | Member | Description |
| ---- | ------ | ----------- |
| `bool` | `$enableCache` | Toggle cache operations (`true` by default). |
| `bool` | `$enableLog` | Toggle logging operations. |
| `bool` | `$enableTrace` | Toggle trace query data and cache key in logs. |
| `method` | `getCacheKey(string $method, string $table, string\|array\|null $join = null, array\|string\|callable\|null $columns = null, array\|callable\|null $where = null): string` | Generates a deterministic cache key. |

### `Paheon\MeowBase2\CachedDB\CachedDB`

| Type | Member | Description |
| ---- | ------ | ----------- |
| `method` | `static createFromConfig(Config $config, Cache $cache, SysLog $log): CachedDBInterface` | Facade for `CachedDBFactory::createFromConfig`. |
| `method` | `static create(array $settings, Cache $cache, SysLog $log): CachedDBInterface` | Facade for `CachedDBFactory::create`. |

### `Paheon\MeowBase2\CachedDB\CachedDBFactory`

| Type | Member | Description |
| ---- | ------ | ----------- |
| `const` | `ENGINE_SQL` | SQL engine identifier (`'sql'`). |
| `const` | `ENGINE_CSV` | CSV engine identifier (`'csv'`). |
| `method` | `static createFromConfig(Config $config, Cache $cache, SysLog $log): CachedDBInterface` | Creates a `CachedDBInterface` instance using main `Config`. |
| `method` | `static create(array $settings, Cache $cache, SysLog $log): CachedDBInterface` | Creates a `CachedDBInterface` instance from a specific config array. |
| `method` | `static registerContainerBindings(Container $container): void` | Registers `CachedDBInterface::class` singleton in the DI container. |
| `method` | `static getDefinitionsFromContainer(): array` | Returns DI definitions for PHP-DI builder. |

## Config Reference

Dedicated configuration file: `meowbase-data/config/CachedDB/000-CachedDB.php`. This merges into `Config::$data['CachedDB']`. (If not found, it falls back to `Config::$data['db']`).

> **WARNING — Two configuration shapes**
>
> The shipped `000-CachedDB.php` and what `CachedDBFactory::createFromConfig()` / DI expect are **not the same layout**. Do not silently replace one with the other.
>
> | Shape | Used by | Top-level keys |
> | --- | --- | --- |
> | **Named blocks** (shipped file) | Manual / demo-style setup: read a block with `Config::getConfigByPath('CachedDB/mysql')` (or `localDB`, `pgsql`) and pass it into `CachedDBFactory::create()` after wrapping with `engine` + `csv` / `sql`. | `localDB`, `mysql`, `pgsql` |
> | **Factory / DI** | `CachedDBFactory::createFromConfig()`, `$container->get(CachedDBInterface::class)` | `engine`, `enableCache`, `enableLog`, `enableTrace`, `csv`, `sql` |
>
> The shipped file defines **named connection profiles**, not a single factory-ready root config. For container resolution, override `Config::$data['CachedDB']` with the factory shape (see `demo.php` subtest 9.6).

### Factory / DI keys (root level)

These keys are read directly by `CachedDBFactory::createFromConfig()` and `CachedDBFactory::create()`:

| Key | Type | Default | Description |
| --- | ---- | ------- | ----------- |
| `engine` | `string` | `'sql'` | The engine to use (`'sql'` or `'csv'`). |
| `enableCache` | `bool` | `true` | Enables or disables query caching. |
| `enableLog` | `bool` | `false` | Enables or disables database logging. |
| `enableTrace` | `bool` | `false` | Logs detailed query data and cache keys. |
| `csv` | `array` | `null` | Configuration block for the CSV engine. |
| `sql` | `array` | `null` | Configuration block for the SQL engine (Medoo format). |

### `csv` sub-keys:

- `path` or `file`: Absolute path to the CSV file (default: `MEOWBASE_DATA_PATH . '/db/default.csv'`).
- `header`: Optional array of header definitions.

### `sql` (or `medoo`) sub-keys:

Accepts standard Medoo connection options. For example:
- `type`: Database type (e.g., `'mysql'`, `'pgsql'`).
- `database`: Database name.
- `server`: Server host.
- `username`: Database user.
- `password`: Database password.
- `charset`: Character set (e.g., `'utf8mb4'`).
- `prefix`: Table prefix (e.g., `'meow_'`).
- `port`: Database port.

### Shipped named blocks (`000-CachedDB.php`)

The default config file uses **named blocks** intended for manual instantiation (as in `demo.php`), not for direct DI consumption:

| Block | `type` | Keys |
| --- | --- | --- |
| `localDB` | `'csv'` | `path` (CSV directory), `prefix` |
| `mysql` | `'mysql'` | `database`, `server`, `username`, `password`, `prefix`, `charset`, `collation`, `port` |
| `pgsql` | `'pgsql'` | `database`, `server`, `username`, `password`, `prefix`, `charset`, `collation`, `port` |

Example — resolve a named block and wrap it for the factory (SQL, `demo.php` style):

```php
$mysql = $config->getConfigByPath('CachedDB/mysql');
$db = CachedDBFactory::create([
    'engine' => CachedDBFactory::ENGINE_SQL,
    'sql' => $mysql,
], $cache, $log);
```

Example — CSV from the `localDB` block:

```php
$local = $config->getConfigByPath('CachedDB/localDB');
$db = CachedDBFactory::create([
    'engine' => CachedDBFactory::ENGINE_CSV,
    'csv' => [
        'path' => $local['path'] . '/example.csv',
    ],
], $cache, $log);
```
