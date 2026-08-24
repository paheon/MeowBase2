# CsvDB — CSV as lightweight table storage

[正體中文](../zh-Hant/CsvDB.md)

## Design Philosophy

The `CsvDB` component treats a standard CSV file as an in-memory, table-like database. It offers basic querying (search, custom search, getting rows), mutability (setting rows, queuing inserts, updates, and deletes), and iteration over records. To maintain data integrity during concurrent accesses, it provides a queuing mechanism paired with file locking (`runQueue`) to batch write changes safely. It also serves as the underlying storage engine for `CachedDBCSV` in the [CachedDB](CachedDB.md) component.

## How it works & when to use

When instantiated, `CsvDB` maps a CSV file to an array-based memory structure. It handles headers natively and tracks built-in system fields like row ID, creation date, and update date (`csvRowID`, `csvCreate`, `csvUpdate`). You can load an entire file into memory using `load()`, modify it using `setRow()`, and persist it using `save()`.

For concurrent environments or typical web requests, instead of mutating in-memory structures and saving them blindly (which can overwrite other requests' data), use the queue methods (`queueAppend`, `queueUpdate`, `queueDelete`) followed by `runQueue()`. This reads the latest CSV, applies the queued mutations in memory using an exclusive file lock, and overwrites the CSV file, avoiding race conditions.

**When to use:**
- When you need a lightweight, file-based database without the overhead of setting up a SQL server.
- When working with small to medium-sized datasets that fit in memory.
- As the underlying engine for `CachedDB` operations via `CachedDBCSV`.
- When programmatically manipulating configuration files or logs stored in CSV format.

*Note: The component utilizes `PropertyCtrl` for read-only access to protected properties, and `ErrorCtrl` to manage error states (`$csv->lastError`).*

## Lifecycle

Two write styles: **in-memory** (`load` / `setRow` / `save`) vs **queued** (`queue*` / `runQueue`) for concurrent-safe batch updates. Files commonly live under `MEOWBASE_DATA_PATH . '/db/'` (e.g. `meowbase-data/db/…csv`).

```text
new CsvDB($path, $header)
    │  creates empty CSV + system columns if missing
    │  (csvRowID, csvCreate, csvUpdate + your header)
    ▼
┌─── read / mutate in memory ───┐     ┌─── concurrent-safe writes ───┐
│ load()                        │     │ queueAppend / queueUpdate    │
│ setRow() / search / orderBy   │     │ / queueDelete                │
│ save()                        │     │ runQueue()  (exclusive lock) │
└───────────────────────────────┘     │ clearQueue() when reusing    │
                                      └──────────────────────────────┘
```

| Step | Who | What |
|------|-----|------|
| Open / schema | `new CsvDB($file, $header)` | Set path; prepend system fields; create file with headers if absent |
| Load | `load()` | Read entire CSV into memory (iterator-ready) |
| Mutate (solo) | `setRow` → `save` | Edit memory; overwrite file (lock during write) |
| Query | `search` / `customSearch` / `getRow` | Filter in memory; optional sort field |
| Sort | `orderBy` / `orderByRowID` | Medoo-style `ORDER` on in-memory rows |
| Queue | `queueAppend` / `queueUpdate` / `queueDelete` | Stage mutations without touching the file yet |
| Commit queue | `runQueue()` | Relock file, apply queues, rewrite CSV; **does not** auto-`clearQueue()` |
| Clear | `clearQueue()` / `clearRec()` | Reset queue or in-memory records |

Prefer `runQueue()` under web concurrency. Prefer `load`/`save` for scripts or single-writer demos.

## Usage

```php
use Paheon\MeowBase2\CsvDB\CsvDB;

$csvFile = MEOWBASE_DATA_PATH . '/db/demo_users.csv';
$header = ['name', 'age', 'email', 'status'];

// Instantiation (creates an empty file with headers if it does not exist)
$csv = new CsvDB($csvFile, $header);
```

## Examples

### 1. Create under `meowbase-data/db`, setRow, save

```php
use Paheon\MeowBase2\CsvDB\CsvDB;

$path = MEOWBASE_DATA_PATH . '/db/demo_users.csv';
$header = ['name', 'age', 'email', 'status'];
$csv = new CsvDB($path, $header);

$csv->setRow([
    'name' => 'Alice',
    'age' => 25,
    'email' => 'alice@test.com',
    'status' => 'active',
]);
$exit = $csv->save(); // 0 on success
```

### 2. Load, iterate, search, orderBy

```php
$csv = new CsvDB($path, $header);
$csv->load();

foreach ($csv as $index => $row) {
    echo $row['name'] . ' - ' . $row['status'] . "\n";
}

$activeUsers = $csv->search([
    'AND' => [
        'status' => 'active',
        'age[>=]' => 18,
        'name[~]' => 'John', // contains
    ],
], 'name', true);

$maxAge = $csv->getMax('age');

// Medoo-style ORDER on in-memory data
$csv->orderBy(['status' => 'DESC', 'name' => 'ASC']);
```

### 3. Concurrent-safe queued CRUD

```php
$csv = new CsvDB($path, $header);

$csv->queueAppend([
    'name' => 'Bob',
    'age' => 30,
    'email' => 'bob@test.com',
    'status' => 'pending',
]);
$csv->queueUpdate(['status' => 'pending'], ['status' => 'active']);
$csv->queueDelete(['status' => 'banned']);

$result = $csv->runQueue();
// ['add' => [...], 'update' => [...], 'del' => [...], 'exitCode' => 0, 'lineCount' => …]

// Queue is NOT cleared automatically
$csv->clearQueue();
```

### 4. Schema tweak: append / remove header labels

```php
$csv = new CsvDB($path, ['name', 'age']);
$csv->appendHeader('email');
$csv->appendHeader('status');
// System fields stay first: csvRowID, csvCreate, csvUpdate, …

$csv->setRow(['name' => 'Cid', 'age' => 40, 'email' => 'c@x.com', 'status' => 'active']);
$csv->save();
```

### 5. customSearch callback

```php
$csv->load();
$matches = $csv->customSearch(static function (array $row): bool {
    return isset($row['email']) && str_ends_with((string)$row['email'], '@example.com');
});
```

## Common members (concise)

- `load()`: Reads the CSV file into memory. Returns exit code.
- `save()`: Writes the in-memory data to the CSV file. Returns exit code.
- `search($criteria, $field, $asc)`: Searches records matching specific criteria.
- `orderBy($column)`: Sorts in-memory data.
- `queueAppend($rowRec)`: Queues a new record for batch insertion.
- `runQueue($forceUseHeader)`: Applies queued mutations to the file with a lock.

## Public API Reference

### `Paheon\MeowBase2\CsvDB\CsvDB`

| Type | Member | Description |
| ---- | ------ | ----------- |
| `const` | `REC_ROW_ID` | System field name for row ID (`csvRowID`). |
| `const` | `REC_CREATE_DATE` | System field name for creation date (`csvCreate`). |
| `const` | `REC_UPDATE_DATE` | System field name for update date (`csvUpdate`). |
| `const` | `HEADER_UTF8_BOM` | UTF-8 BOM sequence. |
| `method` | `__construct(string $csvFile, ?array $header = null)` | Initializes the CsvDB object and creates the file if missing. |
| `method` | `current(): mixed` | Returns the current element in iterator. |
| `method` | `key(): mixed` | Returns the key of the current element in iterator. |
| `method` | `next(): void` | Moves forward to next element in iterator. |
| `method` | `rewind(): void` | Rewinds the iterator to the first element. |
| `method` | `valid(): bool` | Checks if current position is valid in iterator. |
| `method` | `getRow(int $rowID = 0): array\|false` | Gets a row by its row ID. |
| `method` | `setSeperator(string $seperator): void` | Sets the CSV separator character (default `,`). |
| `method` | `setEnclosure(string $enclosure): void` | Sets the CSV enclosure character (default `"`). |
| `method` | `setEscape(string $escape): void` | Sets the CSV escape character (default `\`). |
| `method` | `setTerminator(string $terminator): void` | Sets the CSV termination character (default `\n`). |
| `method` | `setCsvFile(string $fileName): void` | Sets the CSV file path, appending `.csv` if missing. |
| `method` | `setHeader(?array $header = null): void` | Sets the CSV field headers. Automatically prepends system fields (`csvRowID`, `csvCreate`, `csvUpdate`). |
| `method` | `setRow(array $rowRec, ?int $rowID = null): int` | Adds or updates a row in memory, returning the row ID. |
| `method` | `genEmptyRec(mixed $value = ""): array` | Generates an empty record with header keys. |
| `method` | `createCSVFile(bool $overwrite = false): bool` | Creates an empty CSV file writing only headers. |
| `method` | `appendHeader(string $label): void` | Appends a label to the header. |
| `method` | `removeHeader(string $label): void` | Removes a label from the header. |
| `method` | `clearRec(): void` | Clears all data records in memory. |
| `method` | `clearQueue(): void` | Clears the process queue. |
| `method` | `queueAppend(array $rowRec): void` | Queues a record to be appended. |
| `method` | `queueDelete(array $criteria): void` | Queues deletion for records matching criteria. |
| `method` | `queueUpdate(array $criteria, array $rowRec): void` | Queues an update for records matching criteria. |
| `method` | `runQueue(bool $forceUseHeader = false): array` | Processes the queue with file lock. Returns operation array with `add`, `update`, `del`, `exitCode`, and `lineCount`. If `$forceUseHeader` is true, it forces writing the current class header to the file instead of preserving the existing file header. |
| `method` | `load(?string $fileName = null): int` | Reads all data from the CSV file into memory. Returns exit code (0 for success). |
| `method` | `save(?string $fileName = null): int` | Writes all in-memory data to the CSV file. Returns exit code (0 for success). |
| `method` | `search(array $criteria = [], ?string $field = null, bool $asc = true): array\|false` | Searches by criteria, with optional field sorting. In practice, always returns an `array` (empty if no matches). |
| `method` | `getMin(string $field): mixed` | Gets the minimum value of a specific field. |
| `method` | `getMax(string $field): mixed` | Gets the maximum value of a specific field. |
| `method` | `customSearch(callable $function): array\|false` | Searches using a custom callback function. In practice, always returns an `array` (empty if no matches). |
| `method` | `orderByRowID(bool $asc = true): void` | Sorts in-memory data by row ID. |
| `method` | `orderBy(string\|array $column): void` | Sorts in-memory data by one or more columns (Medoo-style `ORDER`). |

#### Inherited from traits (see [`Trait.md`](Trait.md))

| Trait | Inherited Members |
| :--- | :--- |
| `PropertyCtrl` | `__get(string $prop): mixed` (includes `$lastError`)<br>`__set(string $prop, mixed $value): void`<br>`massGetter(array $propList): mixed`<br>`massSetter(array $propList): array`<br>`getElemByPath(string $prop, string $path = ""): mixed`<br>`setElemByPath(string $prop, string $path, mixed $value): bool`<br>`isTrue(mixed $value, mixed $matchValue = null): bool` |
| `ErrorCtrl` | `throwException(string $message, int $code = 0, ?\Throwable $previous = null): void` |

## Config Reference

There is no dedicated configuration file for `CsvDB`. 

To use it as part of the unified database abstraction layer and take advantage of dependency injection, refer to the [CachedDB](CachedDB.md) configuration. Otherwise, `CsvDB` can be instantiated and managed directly via its constructor parameters (a file path and header array).
