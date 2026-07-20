# CsvDB `orderBy` Design

**Date:** 2026-07-20  
**Status:** Approved for planning  
**Scope:** Add `orderBy` to `Paheon\MeowBase2\CsvDB\CsvDB`

## Problem

`CsvDB` can reorder iteration via `sortByRowID()`, but cannot sort the in-memory record order by one or more data columns. Callers need SQL-style column ordering without rewriting `$data` keys.

## Goals

- Add `orderBy(string|array $column, bool $asc = true): void`
- Single-column sort when `$column` is a string
- Multi-column SQL-style sort when `$column` is an array (later columns are tie-breakers only)
- One shared `$asc` applies to all columns for now
- Match `sortByRowID` behavior: reorder `$keyList` only, then `rewind()`

## Non-goals

- Per-column ASC/DESC maps (e.g. `['name' => 'asc', 'age' => 'desc']`) — deferred
- Concatenating column values into a single composite string key
- Changing `$data` array keys / physical row storage layout
- Changing `search()`’s existing result-array sort API

## Approach

**Reorder `$keyList` only** (same model as `sortByRowID`).

- `$data` remains keyed by rowID
- Iterator / `save()` already walk `$keyList`, so sorted iteration and persisted write order follow automatically
- Comparison uses spaceship (`<=>`) against `$this->data[$rowID][$field]`, consistent with `search()`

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

## Comparison algorithm

```
normalize columns to list C[]
validate each C[i] in header
usort/uasort keyList by:
  for each field in C:
    cmp = data[a][field] <=> data[b][field]
    if cmp != 0: return asc ? cmp : -cmp
  return 0
rewind()
```

Tie on all sort columns: relative order among equal keys is not guaranteed (PHP `usort` is not stable across all versions/engines). Document this; do not add a hidden rowID tie-breaker unless a later requirement asks for it.

## Testing

Add focused PHPUnit coverage (new or existing CsvDB test harness):

1. Single-column ASC / DESC
2. Multi-column: primary equal, secondary decides order
3. Invalid column throws / sets `lastError`
4. After `orderBy`, foreach iteration order matches expected column order
5. `sortByRowID` still works independently (no regression)

Optional: small demo subtest next to existing `sortByRowID` demo section.

## Alternatives considered

1. **Rebuild `$data` physically** — more invasive; risks breaking rowID-as-key assumptions  
2. **Concatenate columns into one string** — rejected; user chose SQL-style multi-key  
3. **Per-column direction now** — deferred; keep signature simple

## Open follow-ups (out of scope)

- Per-column direction syntax
- Stable sort via rowID tie-breaker
- Fluent chaining (`return $this`) — current signature is `void` like `sortByRowID`
