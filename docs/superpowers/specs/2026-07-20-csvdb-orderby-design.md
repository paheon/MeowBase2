# CsvDB `orderBy` Design

**Date:** 2026-07-20  
**Status:** Superseded by `2026-07-21-csvdb-orderby-medoo-design.md`  
**Scope:** Add `orderBy` to `Paheon\MeowBase2\CsvDB\CsvDB`

## Problem

`CsvDB` can reorder iteration via `orderByRowID()`, but cannot sort the in-memory record order by one or more data columns. Callers need SQL-style column ordering without rewriting `$data` keys.

## Goals

- Add `orderBy(string|array $column, bool $asc = true): void`
- Single-column sort when `$column` is a string
- Multi-column SQL-style sort when `$column` is an array (later columns are tie-breakers only)
- One shared `$asc` applies to all columns for now
- Match `orderByRowID` behavior: reorder `$keyList` only, then `rewind()`

## Non-goals

- Per-column ASC/DESC maps (e.g. `['name' => 'asc', 'age' => 'desc']`) — deferred
- Concatenating column values into a single composite string key
- Changing `$data` array keys / physical row storage layout
- Changing `search()`’s existing result-array sort API

## Approach

**Reorder `$keyList` only** (same model as `orderByRowID`), using PHP built-in sort APIs — not a hand-rolled comparator loop.

- `$data` remains keyed by rowID
- Iterator / `save()` already walk `$keyList`, so sorted iteration and persisted write order follow automatically
- Prefer `array_multisort()` so single- and multi-column cases share one path (SQL-style columns as parallel arrays)
- Direction maps to `SORT_ASC` / `SORT_DESC`; value flags use `SORT_REGULAR` (closest to PHP’s default `<=>` / `search()` comparison)
- Fallback to custom `usort` only if a future requirement cannot be expressed with built-ins (not planned now)

## API

```php
public function orderBy(string|array $column, bool $asc = true): void
```

### Parameters

| Param | Behavior |
|-------|----------|
| `string $column` | Sort by that column |
| `array $column` | Ordered list of column names; compare first differing column |
| `bool $asc` | `true` ascending (default), `false` descending; applies to all columns |

### Normalization

- If `$column` is a string, treat as a one-element list after `trim`
- If `$column` is an array, `trim` each element; reject empty list
- Every column must exist in `$this->header` (including system fields such as `csvRowID`)

### Errors

Align with `search()` / `getMin()` / `getMax()`:

- Unknown field → set `lastError` to `Field '{name}' not found in header`, throw exception code `9`
- Empty array / empty string after trim → same error style (invalid field / no fields)

### Side effects

- Mutates `$this->keyList` order in place
- Calls `$this->rewind()` after sorting
- Does not clear queue, does not auto-save

## Sorting algorithm (PHP built-ins)

```
normalize columns to list C[]
validate each C[i] in header
dir = asc ? SORT_ASC : SORT_DESC

// Build parallel value arrays aligned with keyList indices
for each field in C:
  values[field] = []
  for each rowID in keyList (by index):
    values[field][index] = data[rowID][field]

// Native multi-column sort; last array is reordered in lockstep
array_multisort(
  values[C0], dir, SORT_REGULAR,
  values[C1], dir, SORT_REGULAR,
  ...
  keyList
)
rewind()
```

Example shape for `orderBy(['lastName', 'firstName'], true)`:

```php
array_multisort($lastName, SORT_ASC, SORT_REGULAR, $firstName, SORT_ASC, SORT_REGULAR, $this->keyList);
```

This mirrors `orderByRowID()`’s use of `sort()` / `rsort()`: rely on PHP’s sort engine; only extract column vectors ourselves.

Tie on all sort columns: relative order among equal keys is not guaranteed (`array_multisort` is not documented as stable). Do not add a hidden rowID tie-breaker unless a later requirement asks for it.

`array_multisort` reindexes numeric keys on `$keyList` — acceptable and consistent with `sort($this->keyList)` in `orderByRowID()`.

## Related updates

- `CsvDB::orderBy(string|array)` — Medoo-style ORDER (see `2026-07-21-csvdb-orderby-medoo-design.md`)
- `CsvDB::search($criteria, $field, $asc)` uses `array_multisort` for the optional result sort
- `CachedDBCSV::applyOrderLimit()` uses `array_multisort` + `normalizeOrder()` for Medoo-style `ORDER` (`string`, list, or `field => ASC|DESC` map) and `LIMIT`
- Demo section 8.6 covers `orderBy`; CachedDB demo 9.5 checks `ORDER`/`LIMIT`
- PHPUnit: `tests/CsvDBTest.php`, `tests/CachedDBCSVTest.php`

## Testing

1. Single-column ASC / DESC (`orderBy`)
2. Multi-column tie-break
3. Invalid / empty column sets `lastError`
4. `orderByRowID` regression
5. `search()` field sort via `array_multisort`
6. CachedDBCSV `ORDER` string / list / map + `LIMIT`

## Alternatives considered

1. **Rebuild `$data` physically** — more invasive; risks breaking rowID-as-key assumptions  
2. **Concatenate columns into one string** — rejected; user chose SQL-style multi-key  
3. **Per-column direction now** — deferred; keep signature simple  
4. **Custom `usort` with `<=>` loop** — works, but reinventing multi-key sort; prefer `array_multisort`  
5. **`SORT_STRING` / `SORT_NUMERIC` flags** — deferred; `SORT_REGULAR` matches current `search()` comparison style

## Open follow-ups (out of scope)

- Per-column direction syntax
- Stable sort via rowID tie-breaker
- Fluent chaining (`return $this`) — current signature is `void` like `orderByRowID`
