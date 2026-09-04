# DataSource — unified array data layer

[正體中文](../zh-Hant/DataSource.md)

## Design Philosophy

The `DataSource` component presents every backing store — SQL or CSV via [CachedDB](CachedDB.md), JSON files, serialized or in-memory arrays, and HTTP JSON APIs via [JsonAPI](API.md) — as **arrays of associative arrays**. Callers type-hint `DataSource` and use **application field names**. The class applies field mapping, validation, transform, and calculated fields; a pluggable adapter owns the physical I/O. There is no `DataSourceInterface` in v1.

Writes are optional: reads always work; writes only if the adapter `canWrite()`. There is no factory and no config directory in v1 — construct `DataSource` with a `MeowBase` instance, one adapter, and one schema array.

## How it works & when to use

`DataSource` is a concrete class (no public interface) and wraps one `SourceAdapterInterface`. One instance is bound to **one resource** (one table / file / collection). Callers never pass a table name. Joins stay in CachedDB; a [Model](Model.md) may compose two DataSources.

Whole-file CSV/JSON/serialize lists use `FileSourceAdapter`. Table-oriented CSV (cache, `csvRowID`, queued writes) still uses `CachedDBSourceAdapter` with a CachedDB CSV engine.

`$columns` and `$where` use **app** field names. Medoo-style operator suffixes are preserved (`age[>]` → `user_age[>]`). Reserved `$where` keys (`AND`, `OR`, `ORDER`, `LIMIT`, `GROUP`, `HAVING`, `MATCH`) are not treated as fields. After the adapter returns raw arrays, DataSource maps source keys to app keys, coerces `type`, validates `required`, runs `transform`, then `calc`. `has()` and `count()` run the same fetch + pipeline and then count remaining rows — skipped invalids are not counted, and CachedDB `COUNT(*)` is not used as a shortcut in v1.

**When to use:**
- When a [Model](Model.md) or controller should talk to SQL, CSV, JSON, or an API with one array contract.
- When physical column names differ from application field names, or you need type coerce, required checks, inbound transforms, or calculated fields.
- When writes must be optional (`canWrite()`), for example a read-only JSON API.

*Note: `DataSource` and adapters use `PropertyCtrl` to prevent dynamic property creation, and `ErrorCtrl` for `lastError` / `useException`.*

## Lifecycle

Construct with `MeowBase` + one adapter + one schema. Reads always hydrate through the pipeline; writes reverse-map and persist only if `canWrite()`.

```text
new DataSource($meow, $adapter, $schema)
        │  app field names
        ▼
    reverse-map $columns / $where
        │
        ▼
SourceAdapterInterface   (source field names, raw arrays)
        │
   ┌────┼────────────┬──────────────┬─────────────┐
Array  CachedDB     File           Api
        │
        ▼
map → type → validate → transform → calc → project $columns
        │
        ├─ READ   select / get / has / count
        └─ WRITE  insert / update / delete   (only if canWrite())
```

| Step | Who | What |
|------|-----|------|
| Create | App | `new DataSource($meow, $adapter, $schema)`; no factory in v1 |
| Reverse-map | `DataSource` | App names in `$where` / `$columns` → source names (operator suffix kept) |
| Fetch | Adapter | Raw arrays with source keys |
| Pipeline | `DataSource` | Map → type coerce → required/type validate → transform → calc → project |
| `has` / `count` | `DataSource` | Same pipeline as `select`, then count remaining rows |
| Write | `DataSource` | If `canWrite()`: validate app payload, drop calc/readonly, reverse-map, adapter persist |

Empty schema means identity mapping (keep all source keys). A non-empty schema is strict: unlisted source keys are dropped on read; unlisted app keys are dropped on write.

Default `skipInvalid = true`: invalid read rows are skipped, SysLog’d, and `lastError` is set — even when `useException = true`. Set `skipInvalid = false` to abort the read (`select` → `[]`, `get` → `null`); with `useException = true`, that abort throws.

## Usage

```php
use Paheon\MeowBase2\DataSource\DataSource;
use Paheon\MeowBase2\DataSource\Adapter\CachedDBSourceAdapter;

$adapter = new CachedDBSourceAdapter($cachedDb, 'users');
$ds = new DataSource($meow, $adapter, [
    'id'     => ['source' => 'user_id', 'type' => 'int', 'readonly' => true],
    'email'  => ['type' => 'string', 'required' => true],
    'status' => ['type' => 'string'],
]);
$ds->skipInvalid = true;   // default true
$rows = $ds->select(null, ['status' => 'active']);
```

`$meow` and `$adapter` are deny-write. `schema` and `skipInvalid` are writable via PropertyCtrl.

There is **no** `meowbase-data/config/DataSource/` in v1. Construct adapters yourself and pass them in.

## Schema — what each field can control

`$schema` is an associative array. **Keys are application field names** (what callers pass in `$where` / `$columns` / write payloads). **Values are spec arrays.** `$schema` is writable after construct (`$ds->schema = …`).

```php
$schema = [
    'id'     => ['source' => 'user_id', 'type' => 'int', 'readonly' => true],
    'email'  => ['type' => 'string', 'required' => true, 'transform' => $fn],
    'label'  => ['calc' => $fn],
];
```

v1 recognises only these spec keys: `source`, `type`, `required`, `readonly`, `transform`, `calc`. Other keys are ignored.

### Empty vs non-empty schema

| Schema | Read | Write | `$where` / `$columns` |
| --- | --- | --- | --- |
| `[]` (empty) | Identity: keep every source key as-is. No type, required, transform, or calc. | Identity: persist every app key as the same source name. | Not validated against a field list. |
| Non-empty | **Strict.** Only listed app fields appear. Unlisted source keys are dropped. | **Strict.** Unlisted app keys are dropped. Then reverse-map remaining keys. | Unknown app names fail (`lastError`, empty result). Calc names cannot be used in `$where`. |

With a non-empty schema, the adapter is asked for **every** non-calc schema `source` column, not only the names in `$columns`. `$columns` only **projects** the hydrated row. Do not list engine-only keys such as CSV `csvRowID` unless that column exists on SQL too.

### Spec keys (one field)

Each app field is one spec array. Omit a key to use its default. A field is **persisted** unless it has `calc`.

#### `source` (string, optional)

Physical column, JSON key, or array key on the adapter.

- Omitted, missing, or `''` → source name equals the **app** name (`email` ↔ `email`).
- Set to a different string → map that physical name (`id` ↔ `user_id`).
- Medoo operator suffixes stay on the source name: `id[>]` → `user_id[>]`.
- Calc fields ignore `source` (they have no backing column). You cannot filter or `ORDER`/`GROUP` on them.

#### `type` (string, optional)

Coerce then type-check. On **read**: after mapping, before `required` / `transform`. On **write**: if the key is present in the payload (insert always; update only for keys you sent). No `type` → value is left unchanged and not type-checked.

Allowed values:

| `type` | Coerce | Valid after coerce |
| --- | --- | --- |
| `int` | `(int)` unless the value is an array or object (those are left as-is) | PHP integer |
| `float` | `(float)` unless array/object | PHP float (`double`) |
| `string` | `(string)` unless array/object | PHP string |
| `bool` | `false` for `null`, `false`, `0`, `0.0`, `''`, `'0'`, `'false'`, `'no'` (case-insensitive); otherwise `true` | PHP boolean |
| `array` | arrays kept; JSON-decodes strings that decode to an array; otherwise unchanged | PHP array |
| `datetime` | numeric (int/float/numeric string) → `date('Y-m-d H:i:s', (int) $v)`; other strings kept as-is | non-empty string |

Unknown `type` strings are not coerced and do not fail validation.

**Read vs write:** the same coerce/validate runs on both. There is **no** write-side `transform`. `datetime` turns Unix `0` into `1970-01-01 00:00:00` (server timezone). Do not use `datetime` when the app stores `0` as “empty time”; use inbound `transform` to Unix timestamps and convert outbound yourself (as [UserCtrl](UserCtrl.md) does).

`int` on a datetime **string** such as `'2026-01-15 12:00:00'` becomes a truncated integer, not a timestamp. Use `transform`, not `type` => `int`, for that.

#### `required` (bool, default `false`)

After coerce, the field must be present and not `null` or `''`. **`0` and `false` count as present.**

- **Read:** a missing/empty required field makes the row invalid (`skipInvalid` then applies).
- **Insert:** the key must be in the payload and non-empty.
- **Update:** missing keys are skipped (partial update). `required` is enforced only for keys you actually send.

#### `readonly` (bool, default `false`)

Write only. The field is still mapped on **read**. On **insert/update** it is stripped before reverse-map, so callers cannot persist it. It may still appear in `$where` (for example update by `id`).

#### `transform` (callable, optional) — inbound only

Runs **after** type coerce and `required`/`type` validation, **before** `calc`, in schema declaration order. Only if the field is present on the mapped row.

```php
'transform' => function (mixed $value, array $mappedRow): mixed {
    return strtolower((string) $value);
},
```

`$mappedRow` is the row **after** mapping and type coerce, keyed by **app** names. Sibling fields already coerced are visible; calc fields are not visible yet.

**Callable must be `is_callable` from `DataSource`.** Closures and public/static callables work. A **protected** instance method stored as `[$this, 'method']` is **not** callable from DataSource (`is_callable` is false) and is silently skipped. Use a Closure that calls the method:

```php
'transform' => fn (mixed $v, array $row): int => $this->inboundUnixTime($v, $row),
```

`transform` does **not** run on write. Convert outbound values in the caller before `insert` / `update`.

#### `calc` (callable, optional) — computed, never stored

```php
'calc' => function (array $mappedRow): mixed {
    return $mappedRow['email'] ?? '';
},
```

- No backing source. Not requested from the adapter. Dropped on every write.
- Runs after **all** `transform`s, in declaration order. Sees mapped + transformed siblings.
- Allowed in `$columns` (computed, then projected). **Not** allowed in `$where`, `ORDER`, or `GROUP` (`DataSource: cannot filter on calc field: …`).
- Presence of `calc` makes the field computed-only, even if `source` is also set.

### Pipeline order

**Read:** reverse-map `$where` / fetch sources → map `source` → app → coerce `type` → `required` + type validate → `transform` → `calc` → project `$columns`.

**Write:** keep only schema keys present in the payload → coerce `type` on those keys → `required` (insert: all required fields; update: only sent keys) → drop `calc` and `readonly` → reverse-map to source names → adapter.

Invalid read rows: default `skipInvalid = true` skips the row, SysLogs, sets `lastError`, and continues. `skipInvalid = false` aborts the whole read (`select` → `[]`, `get` → `null`); with `useException = true` that abort throws. `skipInvalid` is a DataSource property, not a schema key.

### What schema does not control

- Adapter, table, file, or API path (constructor / adapter options).
- `skipInvalid` / `useException` / `lastError`.
- Write-side transforms or default values (no `default` key in v1).
- Joins (stay in CachedDB). Whether the store accepts writes (`adapter->canWrite()`).

## Examples

### 1. In-memory Array adapter

```php
use Paheon\MeowBase2\DataSource\DataSource;
use Paheon\MeowBase2\DataSource\Adapter\ArraySourceAdapter;

$adapter = new ArraySourceAdapter([
    ['user_id' => 1, 'email' => 'Ada@Example.com'],
    ['user_id' => 2, 'email' => 'bob@example.com'],
]);
$users = new DataSource($meow, $adapter, [
    'id'    => ['source' => 'user_id', 'type' => 'int', 'readonly' => true],
    'email' => [
        'type'      => 'string',
        'required'  => true,
        'transform' => fn(mixed $v, array $row): string => strtolower((string) $v),
    ],
    'label' => ['calc' => fn(array $row): string => $row['email']],
]);

$list = $users->select(['id', 'label'], ['email[~]' => '%@example.com']);
$users->insert(['email' => 'cara@example.com']);   // canWrite() is true
$snapshot = $adapter->allRows();                   // persist serialize yourself if needed
```

`fromSerialized()` / `fromSerializedFile()` load a PHP `unserialize` list of arrays. The serialized file is **not** auto-saved; use `FileSourceAdapter($path, FileSourceAdapter::SERIALIZE)` (or `::JSON` / `::CSV`) when you want file persistence.

### 2. CachedDB `users` table (SQL or CSV engine)

```php
use Paheon\MeowBase2\DataSource\DataSource;
use Paheon\MeowBase2\DataSource\Adapter\CachedDBSourceAdapter;

$adapter = new CachedDBSourceAdapter($cachedDb, 'users');
$users = new DataSource($meow, $adapter, [
    'id'    => ['source' => 'user_id', 'type' => 'int', 'readonly' => true],
    'email' => ['type' => 'string', 'required' => true],
    'label' => ['calc' => fn(array $row): string => $row['email']],
]);

$list = $users->select(null, [
    'email[~]' => '%@example.com',
    'ORDER'    => ['id' => 'DESC'],
    'LIMIT'    => 20,
]);
```

`$cachedDb` may be `CachedDBSQL` or `CachedDBCSV` — same adapter. See [CachedDB](CachedDB.md) for engine setup.

### 3. POST JSON API (read collection, filter in PHP)

```php
use Paheon\MeowBase2\API\JsonAPI;
use Paheon\MeowBase2\DataSource\DataSource;
use Paheon\MeowBase2\DataSource\Adapter\ApiSourceAdapter;

$adapter = new ApiSourceAdapter($jsonApi, [
    'path'        => '/search',
    'readMethod'  => JsonAPI::METHOD_POST,
    'readPayload' => ['q' => 'active'],
    'listPath'    => 'data/items',
    'canWrite'    => false,   // default; reads only
]);
$ds = new DataSource($meow, $adapter, [
    'id'    => ['type' => 'int'],
    'title' => ['type' => 'string'],
]);

$rows = $ds->select(null, ['title[~]' => '%report%']);
// DataSource $where is not sent in the HTTP body in v1; WhereMatcher filters after fetch.
```

See [JsonAPI](API.md) for host, headers, and request construction. Set `canWrite` => `true` and optional `insertMethod` / `updateMethod` / `deleteMethod` to POST/PUT/DELETE the same `path`.

## Common members (concise)

- `canWrite()`: Whether the adapter accepts writes.
- `select($columns, $where)`: Mapped rows (always an array; empty on no rows or failure).
- `get($columns, $where)`: First matching mapped row, or `null`.
- `has($where)` / `count($where)`: Pipeline then existence / count (invalids skipped).
- `insert($row)`: One row; `true` on success.
- `update($data, $where)` / `delete($where)`: Affected row count (`0` on failure or no match).

## Public API Reference

### `Paheon\MeowBase2\DataSource\DataSource`

Type-hint this class. There is no `DataSourceInterface` in v1. `$columns` and `$where` use **app** field names. `ORDER` and `LIMIT` live inside `$where`, same as Medoo/[CachedDB](CachedDB.md).

| Type | Member | Description |
| ---- | ------ | ----------- |
| `method` | `__construct(MeowBase $meow, SourceAdapterInterface $adapter, array $schema = [])` | Bind one adapter and one schema. |
| `method` | `canWrite(): bool` | Whether writes are allowed (delegates to the adapter). |
| `method` | `select(?array $columns = null, ?array $where = null): array` | Multiple mapped rows. Always an array. |
| `method` | `get(?array $columns = null, ?array $where = null): ?array` | First mapped row, or `null`. |
| `method` | `has(?array $where = null): bool` | True if at least one pipeline row remains. |
| `method` | `count(?array $where = null): int` | Number of pipeline rows remaining. |
| `method` | `insert(array $row): bool` | Insert one app-field row. |
| `method` | `update(array $data, ?array $where = null): int` | Update matching rows; returns affected count. |
| `method` | `delete(?array $where = null): int` | Delete matching rows; returns affected count. |
| `bool` | `$skipInvalid` | Skip invalid read rows (default `true`). Writable. |
| `array` | `$schema` | App-field schema. Writable. |
| `string` | `$lastError` | Last error (ErrorCtrl via PropertyCtrl). |
| `bool` | `$useException` | Throw on DataSource `fail()` when `true`; does not override `skipInvalid`. |

`$columns = null` means: after the full pipeline, return every schema field (or every key if schema is empty). Calc field names in `$columns` are not sent to the adapter; they are applied after the pipeline, then the result is projected. Calc closures still see sibling mapped fields even when those fields are omitted from `$columns`.

If `$where` names a calc-only field, or `$where` / `$columns` names a field not in a non-empty schema, the call fails (`lastError`, empty / `null` / `false` / `0`). Calc names in `$columns` are kept, computed by the pipeline, then projected.

`denyWrite` includes `meow` and `adapter`. With `useException = true`, DataSource `fail()` throws (bad `$where`/`$columns`, read-only writes, empty-read adapter `lastError`, insert adapter failure). Adapter `update()`/`delete()` returning `0` copy `lastError` but do not throw. DataSource SysLogs each skipped invalid read row when `skipInvalid` is true: `__METHOD__ . " - " . $message`.

Read-only adapters: `insert` / `update` / `delete` set `lastError` to `DataSource: adapter is read-only` and return `false` / `0` without calling the adapter.

### Schema keys (summary)

Full rules: [Schema — what each field can control](#schema--what-each-field-can-control). Keys of `$schema` are **app** field names. v1 spec keys:

| Key | Meaning |
| --- | --- |
| `source` | Physical column / JSON key. If omitted or `''`, source name equals the app name. Ignored on `calc` fields. |
| `type` | `int` \| `string` \| `float` \| `bool` \| `array` \| `datetime`. After mapping, before validate. Same coerce on write if the key is present. |
| `required` | Missing or empty (`''`, `null`) fails. `0` and `false` are not empty. Update only checks keys you send. |
| `readonly` | Stripped on insert/update; still mapped on read; allowed in `$where`. |
| `transform` | Inbound only: `function (mixed $value, array $mappedRow): mixed`. After type coerce; not applied on write. Must be callable from `DataSource` (use a Closure, not a protected `[$this, 'method']`). |
| `calc` | `function (array $mappedRow): mixed`. No backing source; never persisted. After all `transform`s. Cannot filter. |

A field with `calc` is computed-only. A field without `calc` is persisted. Unknown spec keys are ignored. Unknown `type` strings are not coerced and do not fail validation.

### `Paheon\MeowBase2\DataSource\Adapter\SourceAdapterInterface`

Same method names as `DataSource`, but `$columns` / `$where` / row keys are **source** field names. No schema, mapping, or validation. `canWrite()` is authoritative.

### `Paheon\MeowBase2\DataSource\Adapter\ArraySourceAdapter`

| Type | Member | Description |
| ---- | ------ | ----------- |
| `method` | `__construct(array $rows)` | In-memory list of associative arrays. |
| `method` | `static fromSerialized(string $payload): self` | `unserialize` a list of arrays; invalid payload → `rows = []` and `lastError`. |
| `method` | `static fromSerializedFile(string $path): self` | Read file then `fromSerialized`; missing file sets `lastError` with the path. |
| `method` | `allRows(): array` | Current in-memory list (after writes). |
| `method` | `canWrite(): bool` | Always `true`. Writes mutate the list; serialized files are not auto-saved. |

Reads/writes use `WhereMatcher`.

### `Paheon\MeowBase2\DataSource\Adapter\CachedDBSourceAdapter`

| Type | Member | Description |
| ---- | ------ | ----------- |
| `method` | `__construct(CachedDBInterface $db, string $table)` | One CachedDB table (SQL or CSV engine). |
| `method` | `canWrite(): bool` | Always `true`. |

Delegates to CachedDB with `$table` and `join = null`. Null `$columns` become `'*'`. DataSource `has` / `count` still go through the pipeline, not `CachedDB::count`.

### `Paheon\MeowBase2\DataSource\Adapter\FileSourceAdapter`

| Type | Member | Description |
| ---- | ------ | ----------- |
| `method` | `__construct(string $path, string $format)` | File = list of rows. `$format` is `FileSourceAdapter::JSON`, `::CSV`, or `::SERIALIZE`. Required; not inferred from the extension. |
| `const` | `JSON` / `CSV` / `SERIALIZE` | `'json'`, `'csv'`, `'serialize'`. |
| `method` | `canWrite(): bool` | Always `true`. |

Missing file on read is `[]`. Each write loads, mutates via `ArraySourceAdapter`/`WhereMatcher`, and rewrites the whole file. Single-process only; not a concurrent store.

- **JSON:** array of objects, `JSON_UNESCAPED_UNICODE`. Invalid JSON or a non-list of objects → `lastError`.
- **CSV:** UTF-8 with BOM. Header = union of keys (first-seen). Nested arrays/objects are JSON in the cell and decoded back if the cell is a JSON array/object. Empty cells are `''`. Scalars come back as strings (`true`/`false` → `'1'`/`'0'`). This is **not** CachedDB CSV.
- **Serialize:** PHP `serialize` of a list of arrays; `unserialize` with `allowed_classes => false`. Auto-saves on write (unlike `ArraySourceAdapter::fromSerializedFile()`).

### `Paheon\MeowBase2\DataSource\Adapter\ApiSourceAdapter`

| Type | Member | Description |
| ---- | ------ | ----------- |
| `method` | `__construct(JsonAPI $api, array $options)` | Fetch a JSON collection; `path` is required. |
| `method` | `canWrite(): bool` | From `$options['canWrite']` (default `false`). |

**Read options:** `path` (required), `readMethod` (default `JsonAPI::METHOD_GET`), `readPayload` (default `[]`), `listPath` (default `''`; slash path such as `data/items`). Empty `listPath` means the response body is the list (or a single object wrapped as one row). After decode, `WhereMatcher` applies DataSource `$where`. v1 does **not** merge `$where` into the HTTP request.

**Write options** (used only when `canWrite` is true): `insertMethod` / `updateMethod` / `deleteMethod` (defaults `POST` / `PUT` / `DELETE`). Payload is the source-key row (insert/update) or remapped `$where` (delete), sent to the same `path`. JsonAPI transport errors become adapter `lastError`.

### `Paheon\MeowBase2\DataSource\WhereMatcher`

Used by Array, File, and Api adapters only. CachedDB does **not** use it: remapped `$where` is passed to CachedDB/Medoo.

Supported Medoo subset: equality; operators `[>]`, `[>=]`, `[<]`, `[<=]`, `[!]`, `[~]` (SQL LIKE; `%` / `_`), `[IN]` (value must be array); `AND` / `OR` groups; `ORDER` => `['field' => 'ASC'|'DESC']` or a single field name (ASC); `LIMIT` => `int` or `[offset, length]`.

Unsupported operators always fail that clause as a non-match (row excluded); they do not throw, even if `useException` is on.
