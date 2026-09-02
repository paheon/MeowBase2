# UserCtrl storage via DataSource

Date: 2026-09-02  
Status: draft for user review (not yet implemented)

## Goal

`User`, `UserGroup`, and `UserPerm` keep talking to callers in **application field names** (`userID`, `loginTime`, …) and keep the same record shape, error codes, and CachedDB public constructors. Internally they stop calling `CachedDBInterface` for mapped CRUD and use **one `DataSource` per table** (`CachedDBSourceAdapter` + a schema generated from the existing field maps).

Callers still pass SQL or CSV `CachedDBInterface` instances. `DataSource` is not a public UserCtrl type.

## Decisions (locked)

| Topic | Choice |
| --- | --- |
| Public constructors | Option A: still take `CachedDBInterface`. DataSource is constructed inside UserCtrl. |
| `MeowBase` | Option B: required **first** argument on `UserManager::create` and on `User` / `UserGroup` / `UserPerm`. |
| Record shape | Option A: camelCase app keys; `userID` / `status` / `groupID` / `value` as `int`; date fields as Unix timestamps. |
| Approach | Approach 1: one DataSource per table; keep field-map config and `get*Field()`; generate schema from maps; keep `$db` on the trait. |
| Date writes | Outbound conversion stays in UserCtrl. DataSource `transform` is read-only; `type` `datetime` would turn `0` into `1970-01-01`. |
| DataSource `skipInvalid` | Leave default `true`. Do not set `useException` on DataSource. UserCtrl interprets empty `get()` / `insert() === false` / `update() === 0` itself. |
| Field-map config | Keep `config['userFields']` and the other `*Fields` / `*Table` keys. Do not replace them. |
| `UserManager::create` DBs | Keep optional `$groupDb` / `$linkDb` / `$permDb` / `$groupPermDb` for CSV (separate files). If `$db` is SQL (`CachedDBSQL`), ignore those four arguments and wire every table on `$db`. |

## Current code this design fixes

Today every storage method reverse-maps through `getUserField()` / `norm*Rec()` and calls `$this->db->get/select/has/insert/update/delete` with **source** column names. `norm*Rec($record, true)` maps source → app, casts ints, and converts SQL datetime strings to Unix time. `norm*Rec($record, false)` maps app → source and converts `0` to `0000-00-00 00:00:00`.

That mapping is the job DataSource already does (except write-side date transform, which DataSource cannot do). UserCtrl should stop duplicating inbound map/type work.

`getMultiUserByID` uses a CachedDB row callback to accumulate normalized rows. After this work it uses `DataSource::select` with an IN list on `userID`.

## Architecture

```text
UserManager::create($meow, $db, $config, $password[, $groupDb, $linkDb, $permDb, $groupPermDb])
  ├─ new User($meow, $db, $config)
  │     └─ DataSource $users          (CachedDBSourceAdapter + $userFields schema)
  ├─ new UserGroup($meow, $groupDb, $config, $linkDb)
  │     ├─ DataSource $groups
  │     └─ DataSource $groupLinks     (link table on $linkDb)
  └─ new UserPerm($meow, $permDb, $config, $groupPermDb)
        ├─ DataSource $userPerms
        └─ DataSource $groupPerms
```

`create()` keeps the four optional CachedDB arguments so CSV callers can point each table at its own file. SQL callers pass only `$db` (or may pass extras that are ignored).

Resolution inside `create()`:

- If `$db instanceof CachedDBSQL`: ignore `$groupDb` / `$linkDb` / `$permDb` / `$groupPermDb` even when non-null. Wire `User`, `UserGroup`, and `UserPerm` all on `$db` (`$linkDb` / `$groupPermDb` default to `$db` as well).
- Otherwise (CSV): same coalescing as today: `$groupDb ?? $db`, `$linkDb ?? $groupDb`, `$permDb ?? $db`, `$groupPermDb ?? $permDb`.

`UserGroup` still accepts optional `$linkDb` and `UserPerm` still accepts optional `$groupPermDb` on their own constructors (CSV / pre-built objects). Omitted, they default to that object’s `$db`. `UserManager::__construct` is unchanged.

- Callers still pass SQL or CSV CachedDB. DataSource is **not** returned, type-hinted, or documented as a UserCtrl public dependency beyond “storage is CachedDB; mapping is DataSource internally.”
- `UserManager::__construct(User $userObj, …)` stays. Only `create()` and the three storage constructors change.
- `UserCtrlTrait` still holds `$db` for:
  - `withCacheBypass($forceLoad)` (`enableCache = false` around a DataSource call)
  - `syncPrimaryKeyAfterInsert` (CSV `csvRowID` → primary key column)
  - `appendDbError()` (SQL error suffix)
- CRUD uses **app** names: `$this->users->get(null, ['userID' => $id])`.

### Files

| Path | Change |
| --- | --- |
| `meowbase/UserCtrl/User.php` | First arg `MeowBase`; build `$users`; replace `normUserRec` inbound with DataSource; outbound dates stay in UserCtrl |
| `meowbase/UserCtrl/UserGroup.php` | Same for `$groups` and `$groupLinks` |
| `meowbase/UserCtrl/UserPerm.php` | Same for `$userPerms` and `$groupPerms` |
| `meowbase/UserCtrl/UserCtrlTrait.php` | Schema helper; optional db on `withCacheBypass`; PK helpers stay on `$db` |
| `meowbase/UserCtrl/UserManager.php` | `create(MeowBase $meow, CachedDBInterface $db, …, ?CachedDBInterface $groupDb, $linkDb, $permDb, $groupPermDb)`; SQL ignores the four extras |
| `tests/UserCtrlTest.php` | Pass `MeowBase`; add mapping / date / CSV PK / `forceLoad` cases |
| `example/demo.php` | Pass `$meow` into CSV and SQL UserCtrl stacks |
| `docs/user-guide/en/UserCtrl.md` | Constructors take `MeowBase` first |
| `docs/user-guide/zh-Hant/UserCtrl.md` | Same |

No new public classes. No composer / PSR-4 change. Do not mix unrelated Router / Mail / Controller work into this change.

### Construction

```php
UserManager::create(
    MeowBase $meow,
    CachedDBInterface $db,
    array $config = [],
    ?Password $pwdObj = null,
    ?CachedDBInterface $groupDb = null,
    ?CachedDBInterface $linkDb = null,
    ?CachedDBInterface $permDb = null,
    ?CachedDBInterface $groupPermDb = null,
): self

User::__construct(MeowBase $meow, CachedDBInterface $db, array $config = [])
UserGroup::__construct(MeowBase $meow, CachedDBInterface $db, array $config = [], ?CachedDBInterface $linkDb = null)
UserPerm::__construct(MeowBase $meow, CachedDBInterface $db, array $config = [], ?CachedDBInterface $groupPermDb = null)
```

`$meow` is used only to construct DataSource (`new DataSource($meow, $adapter, $schema)`). UserManager does not store `$meow`.

SQL:

```php
new User($meow, $db, $config)
new UserGroup($meow, $db, $config)       // extras ignored
new UserPerm($meow, $db, $config)
```

CSV (after coalescing nulls):

```php
new User($meow, $db, $config)
new UserGroup($meow, $groupDb, $config, $linkDb)
new UserPerm($meow, $permDb, $config, $groupPermDb)
```

User-guide: `UserManager::create($meow, $db, $config, $password[, group/link/perm DBs])`. Note that SQL ignores the extra DBs.

Deny-write on each storage object adds the DataSource properties (`users`, `groups`, `groupLinks`, `userPerms`, `groupPerms`). They are not part of the public UserCtrl API.

Config merge order is unchanged: construct defaults, then `array_merge` from `$config['userFields']` (and the other maps / table names), **then** build adapters and schemas from the final maps and table names.

## Schema generation

Keep the field maps and `getUserField()` / `getUserGroupField()` / `getUserGroupLinkField()` / `getUserPermField()` / `getUserGroupPermField()`. They remain the config surface and are the source of schema `source` names.

Add a trait helper (name may vary) that turns a map into a DataSource schema:

```text
foreach $map as $app => $source:
  spec = ['source' => $source]
  if $app in $intFields     → spec['type'] = 'int'
  else if $app in $dateFields → spec['transform'] = inbound Unix-time callable
  else                      → spec['type'] = 'string'
```

Do **not** put `csvRowID` in the schema. DataSource with a non-empty schema requests every schema `source` as a column. On SQL, `SELECT csvRowID` would fail.

| Table DataSource | Int fields | Date fields (inbound transform only) |
| --- | --- | --- |
| users | `userID`, `status` | `loginTime`, `logoutTime`, `lastActive` |
| users_groups | `groupID` | none |
| users_groups_link | `userID`, `groupID` | none |
| users_perm | `userID`, `value` | none |
| users_groups_perm | `groupID`, `value` | none |

All other mapped fields are `type` `string`.

### Date inbound transform

Not `type` `int` (a datetime string would coerce to a truncated integer). Not `type` `datetime` (that formats timestamps as `Y-m-d H:i:s`, and `0` becomes `1970-01-01`).

Callable (shared on the trait):

- `null`, `''`, or `'0000-00-00 00:00:00'` → `0`
- otherwise `(int) strtotime((string) $value)`; if `strtotime` fails, `0`

`$row` in the transform is unused.

### Date outbound (UserCtrl, before write)

Before `insert` / `update`, convert app date fields in the payload:

- empty / `0` → `'0000-00-00 00:00:00'`
- otherwise `date('Y-m-d H:i:s', (int) $value)`

Then pass **app** keys to DataSource. DataSource reverse-maps to source columns. No other write-side renaming.

## Data flow

### Read

```text
validate args (same error codes as today)
withCacheBypass($forceLoad) around DataSource get/select/has
  → app names in $where / $columns
  → adapter uses source names
  → map / type / inbound date transform
if row missing → same lastError / throwException / return as today
return app-keyed record
(CSV PK fallback is not applied on this path; see after insert below.)
```

`getMultiUserByID(array $userID = [], bool $forceLoad = false)`:

- `$userID === []` → `select(null, null)` (all rows), same as today’s `criteria = null`
- otherwise `select(null, ['userID' => $userID])` (Medoo IN)
- if the result is empty → `lastError = 'User ID not found'`, throw code 2, return `[]` (same as today)

Do not use a CachedDB row callback.

Unmapped extra source keys are dropped by DataSource (strict schema). Returned records therefore contain **only schema app fields**. They do not include `csvRowID`. That is acceptable: callers already consume camelCase app keys; `csvRowID` was an engine leftover, not part of the locked record shape.

### Write

```text
existing validation (empty login, duplicate login, …)
build app-keyed payload (createUser fieldList keys stay app names: userName, email, …)
apply outbound dates
DataSource insert / update / delete
on insert failure (`false`) or update/delete returning `0` (same methods that treat `0` as failure today, e.g. `updateUser` / `delUser`)
  → set lastError to the same UserCtrl message as today, append DataSource lastError, appendDbError(), throwException
after successful user/group insert → CSV PK sync via $db (below)
```

`createUser` / `createUserGroup` no longer pre-map `fieldList` through `get*Field()` into source names. Pass app names into DataSource.

`has()` checks (duplicate login name, group membership, …) use the matching DataSource: `$this->users->has(['loginName' => $loginName])`.

### CSV primary key after insert

CSV rows often insert with an empty `user_id` / `group_id`. CsvDB then exposes `csvRowID`. Today `createUser` / `createUserGroup`:

1. insert
2. `$this->db->get($table, null, '*', $sourceWhere)` so `csvRowID` is in the raw row
3. `resolveRecordPrimaryKey($rec, $dbPrimaryKey)`
4. if the PK column is empty, `syncPrimaryKeyAfterInsert($table, $pkField, $id)` which updates via `$this->db` on `['csvRowID' => $id]`

Keep steps 2–4 on **`$this->db`**, not DataSource. After DataSource `insert()` succeeds, load the new row with source column names (`*` / login-name or group-name where). `resolveRecordPrimaryKey` and `syncPrimaryKeyAfterInsert` stay as they are.

Do not add `csvRowID` to the DataSource schema.

Later reads go through DataSource and see a populated `user_id` / `group_id` after sync.

### `forceLoad`

`withCacheBypass` still sets `enableCache = false` on a CachedDB CSV/SQL instance around the callback, then restores it. If the instance is not CSV/SQL, the callback runs unchanged.

Extend the helper so the engine being bypassed is the one behind the DataSource in use:

```php
withCacheBypass(bool $forceLoad, callable $callback, ?CachedDBInterface $db = null)
```

`$db` defaults to `$this->db`. UserGroup link reads pass `$this->linkDb`. UserPerm group-perm reads pass `$this->groupPermDb`. Group-table / user-perm reads keep the default.

## Error handling

UserCtrl **error codes and messages stay the same** (invalid ID, not found, failed insert, empty login, …). `throwException` / `useException` on User / UserGroup / UserPerm / UserManager do not change.

- DataSource `skipInvalid` stays `true`. UserCtrl does **not** enable `useException` on DataSource.
- After a DataSource call fails (false / 0 / null when that means failure today), set the storage `lastError` to the same UserCtrl message as today, then if `$ds->lastError` is non-empty append ` [DataSource: …]` to it, then call `appendDbError()` so SQL errors from `$this->db` remain on the string.
- `appendDbError()` stays tied to `$this->db` (SQL `getSQLError()`). Link / group-perm SQL errors that only live on `$linkDb` / `$groupPermDb` are out of scope unless they already surface via DataSource `lastError`.
- Unknown `$where` fields cannot happen for UserCtrl queries: they only use keys from the field maps.

## Testing and docs

- **Call sites:** `tests/UserCtrlTest.php`, `example/demo.php` (CSV stack and SQL stack), and both UserCtrl user guides pass `MeowBase` first. Tests can build `MeowBase` the same way as `DataSourceTest::meow()` (`new MeowBase($container, $container->get(Config::class), [], false)`).
- **Existing tests** for login, session, group membership, and permissions should keep passing because the public record shape does not change.
- **New coverage:**
  - field-map → schema: a `userID` where hits source `user_id` (custom `userFields` still works)
  - date inbound: `'0000-00-00 00:00:00'` / empty → `0`; a real datetime string → Unix timestamp
  - date outbound: `0` written as `'0000-00-00 00:00:00'`
  - CSV insert: empty `user_id` still yields a positive id via `csvRowID` + `syncPrimaryKeyAfterInsert`
  - `forceLoad` still disables CachedDB cache around the DataSource call
  - CSV `create()`: optional extra CachedDBs are used (nulls coalesce to `$db` / `$groupDb` / `$permDb` as above)
  - SQL `create()`: extra CachedDBs are ignored; storage objects all wrap `$db`
- **Docs:** `docs/user-guide/en/UserCtrl.md` and `zh-Hant/UserCtrl.md` — `UserManager::create($meow, $db, $config, $password[, group/link/perm DBs])`; SQL uses `$db` only; CSV may pass per-table CachedDB. Storage still sits on CachedDB; mapping is DataSource internally. Do not document DataSource as a UserCtrl constructor argument.

## Out of scope

- Adding write-side `transform` to DataSource
- Changing UserManager session / login / permission-check logic
- Replacing `config['userFields']` (and the other maps) with a public DataSource schema
- Exposing DataSource on the UserCtrl public API
- `UserManager::__construct` signature (still takes pre-built `User` / `UserGroup` / `UserPerm`)
- Router, Mail, Controller, or other unrelated dirty files

## Implementation notes (for the plan, not extra product scope)

1. Implement schema helper and constructors first; then convert one class at a time (`User` → `UserGroup` → `UserPerm` → `UserManager::create` → tests/demo/docs).
2. Prefer TDD: adjust `UserCtrlTest` constructors, add the new mapping/date/CSV cases, then change production code until green.
3. Do not commit unrelated Router / Mail / demo WIP with this work.
)
