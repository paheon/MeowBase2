# CsvDB orderBy Implementation Plan

> **Superseded:** Medoo-style `orderBy` implemented per `docs/superpowers/specs/2026-07-21-csvdb-orderby-medoo-design.md`. This plan documents the original `bool $asc` API only.

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Add `CsvDB::orderBy(string|array $column, bool $asc = true): void` that reorders `$keyList` via PHP `array_multisort` (SQL-style multi-column).

**Architecture:** Normalize column names, validate against `$header`, build parallel value arrays from `$data[$rowID]`, call `array_multisort(...$args, $this->keyList)`, then `rewind()`. Same in-memory iteration model as `orderByRowID()`.

**Tech Stack:** PHP 8.2+, PHPUnit 11, `Paheon\MeowBase2\CsvDB\CsvDB`

## Global Constraints

- Signature: `orderBy(string|array $column, bool $asc = true): void`
- Reorder `$keyList` only; do not rebuild `$data` keys
- Use `array_multisort` with `SORT_ASC`/`SORT_DESC` and `SORT_REGULAR`
- One shared `$asc` for all columns
- Invalid field: set `lastError` to `Field '{name}' not found in header`, `throwException(..., 9)` (may not throw if `useException` is false)
- No per-column direction; no stable rowID tie-breaker

## File Structure

| File | Responsibility |
|------|----------------|
| `tests/CsvDBTest.php` | PHPUnit coverage for `orderBy` / `orderByRowID` |
| `meowbase/CsvDB/CsvDB.php` | Implement `orderBy` next to `orderByRowID` |

---

### Task 1: Failing tests for orderBy

**Files:**
- Create: `tests/CsvDBTest.php`
- Modify: (none yet)
- Test: `tests/CsvDBTest.php`

**Interfaces:**
- Consumes: `CsvDB::__construct`, `setRow`, iteration / collecting names
- Produces: failing tests that call `orderBy`

- [ ] **Step 1: Write the failing test file**

```php
<?php
declare(strict_types=1);

use Paheon\MeowBase2\CsvDB\CsvDB;
use PHPUnit\Framework\TestCase;

final class CsvDBTest extends TestCase {
    private array $tempPaths = [];

    protected function tearDown(): void {
        foreach ($this->tempPaths as $path) {
            if (is_file($path)) {
                @unlink($path);
            }
        }
        $this->tempPaths = [];
        parent::tearDown();
    }

    private function createDb(array $header = ['name', 'age', 'dept']): CsvDB {
        $path = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'csvdb-orderby-' . uniqid('', true) . '.csv';
        $this->tempPaths[] = $path;
        return new CsvDB($path, $header);
    }

    /** @return list<string> */
    private function names(CsvDB $csv): array {
        $out = [];
        foreach ($csv as $row) {
            $out[] = $row['name'];
        }
        return $out;
    }

    public function testOrderBySingleColumnAscAndDesc(): void {
        $csv = $this->createDb();
        $csv->setRow(['name' => 'Bob', 'age' => '30', 'dept' => 'A']);
        $csv->setRow(['name' => 'Amy', 'age' => '20', 'dept' => 'B']);
        $csv->setRow(['name' => 'Cid', 'age' => '25', 'dept' => 'A']);

        $csv->orderBy('name', true);
        self::assertSame(['Amy', 'Bob', 'Cid'], $this->names($csv));

        $csv->orderBy('name', false);
        self::assertSame(['Cid', 'Bob', 'Amy'], $this->names($csv));
    }

    public function testOrderByMultiColumnTieBreak(): void {
        $csv = $this->createDb();
        $csv->setRow(['name' => 'Bob', 'age' => '30', 'dept' => 'B']);
        $csv->setRow(['name' => 'Amy', 'age' => '20', 'dept' => 'A']);
        $csv->setRow(['name' => 'Cid', 'age' => '25', 'dept' => 'A']);

        $csv->orderBy(['dept', 'name'], true);
        self::assertSame(['Amy', 'Cid', 'Bob'], $this->names($csv));
    }

    public function testOrderByInvalidColumnSetsLastError(): void {
        $csv = $this->createDb();
        $csv->setRow(['name' => 'Amy', 'age' => '20', 'dept' => 'A']);
        $csv->orderBy('nope');
        self::assertStringContainsString("Field 'nope' not found", $csv->lastError);
    }

    public function testorderByRowIDStillWorks(): void {
        $csv = $this->createDb();
        $csv->setRow(['name' => 'A', 'age' => '1', 'dept' => 'X'], 2);
        $csv->setRow(['name' => 'B', 'age' => '2', 'dept' => 'Y'], 0);
        $csv->setRow(['name' => 'C', 'age' => '3', 'dept' => 'Z'], 1);

        $csv->orderBy('name', false);
        $csv->orderByRowID(true);
        $ids = [];
        foreach ($csv as $row) {
            $ids[] = $row[CsvDB::REC_ROW_ID];
        }
        self::assertSame([0, 1, 2], $ids);
    }
}
```

- [ ] **Step 2: Run tests to verify they fail**

Run: `vendor/bin/phpunit tests/CsvDBTest.php --filter OrderBy`
Expected: FAIL — `Call to undefined method ...::orderBy()`

---

### Task 2: Implement orderBy with array_multisort

**Files:**
- Modify: `meowbase/CsvDB/CsvDB.php` (after `orderByRowID`, ~line 959)
- Test: `tests/CsvDBTest.php`

**Interfaces:**
- Consumes: `$this->header`, `$this->data`, `$this->keyList`, `throwException`, `rewind`
- Produces: `public function orderBy(string|array $column, bool $asc = true): void`

- [ ] **Step 1: Add method**

```php
// Sort data by one or more columns (SQL-style; reorders keyList) //
public function orderBy(string|array $column, bool $asc = true): void {
    $columns = is_array($column) ? $column : [$column];
    $fields = [];
    foreach ($columns as $col) {
        $field = trim((string)$col);
        if ($field === '' || !in_array($field, $this->header, true)) {
            $label = $field === '' ? (string)$col : $field;
            $this->lastError = "Field '$label' not found in header";
            $this->throwException($this->lastError, 9);
            return;
        }
        $fields[] = $field;
    }
    if (count($fields) === 0) {
        $this->lastError = "Field '' not found in header";
        $this->throwException($this->lastError, 9);
        return;
    }

    $dir = $asc ? SORT_ASC : SORT_DESC;
    $args = [];
    foreach ($fields as $field) {
        $values = [];
        foreach ($this->keyList as $rowID) {
            $values[] = $this->data[$rowID][$field] ?? null;
        }
        $args[] = $values;
        $args[] = $dir;
        $args[] = SORT_REGULAR;
    }
    $args[] = &$this->keyList;
    array_multisort(...$args);
    $this->rewind();
}
```

Note: `array_multisort` needs the last array passed by reference. Building `$args` with `&$this->keyList` then spreading works in PHP 8.2 when the reference is in the array before unpack.

If unpack-by-ref is awkward, use:

```php
$keyList = $this->keyList;
// build $cols as list of value arrays
array_multisort(...$packed, $keyList);
$this->keyList = $keyList;
$this->rewind();
```

Prefer the copy-then-assign form if reference unpack is fragile.

- [ ] **Step 2: Run full CsvDBTest**

Run: `vendor/bin/phpunit tests/CsvDBTest.php`
Expected: PASS all tests

- [ ] **Step 3: Commit** (only if user requested commits)

```bash
git add meowbase/CsvDB/CsvDB.php tests/CsvDBTest.php docs/superpowers/specs/2026-07-20-csvdb-orderby-design.md docs/superpowers/plans/2026-07-20-csvdb-orderby.md
git commit -m "feat(CsvDB): add orderBy via array_multisort"
```

---

## Spec coverage check

| Spec item | Task |
|-----------|------|
| string / array columns | Task 1 + 2 |
| shared `$asc` | Task 1 + 2 |
| `array_multisort` | Task 2 |
| keyList + rewind | Task 2 |
| invalid field lastError | Task 1 + 2 |
| orderByRowID regression | Task 1 |
