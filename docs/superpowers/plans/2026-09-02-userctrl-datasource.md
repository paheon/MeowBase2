# UserCtrl DataSource Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Route `User` / `UserGroup` / `UserPerm` mapped CRUD through one `DataSource` per table while callers still pass `CachedDBInterface`, and require `MeowBase` as the first constructor argument.

**Architecture:** Keep field maps and `get*Field()`. Generate DataSource schema from those maps (`CachedDBSourceAdapter` + table name). Public constructors still take CachedDB; DataSource is internal. `UserCtrlTrait` keeps `$db` for cache bypass, CSV PK sync, and SQL error suffix. `UserManager::create()` takes `MeowBase` first; optional extra CachedDBs coalesce with `??` (null → `$db` / sibling).

**Tech Stack:** PHP 8.2, PHPUnit 11 (`php vendor/bin/phpunit`), `Paheon\MeowBase2\DataSource\DataSource`, `CachedDBSourceAdapter`.

**Spec:** `docs/superpowers/specs/2026-09-02-userctrl-datasource-design.md`

## Global Constraints

- Public constructors stay on `CachedDBInterface`; DataSource is not a public UserCtrl type.
- `MeowBase` is the first argument on `UserManager::create` and on `User` / `UserGroup` / `UserPerm`.
- Record shape: camelCase app keys; `userID` / `status` / `groupID` / `value` as `int`; dates as Unix timestamps.
- One DataSource per table; keep `config['userFields']` and the other `*Fields` / `*Table` keys; keep `get*Field()`.
- Do not put `csvRowID` in any DataSource schema.
- Date inbound: DataSource `transform` only (not `type` `int` or `datetime`). Date outbound stays in UserCtrl before write.
- DataSource `skipInvalid` stays default `true`. Do not set `useException` on DataSource.
- After DataSource failure: UserCtrl message first, then ` [DataSource: …]`, then `appendDbError()`.
- `UserManager::__construct(User $userObj, …)` signature does not change.
- Do not add write-side `transform` to DataSource. Do not mix unrelated Router / Mail / Controller dirty files into commits.
- PHPUnit: `php vendor/bin/phpunit tests/UserCtrlTest.php` (from repo root). `docs/superpowers/` is gitignored; `git add -f` plan/spec files only when committing those paths.

## File structure

| Path | Responsibility |
| --- | --- |
| `meowbase/UserCtrl/UserCtrlTrait.php` | Schema helper, inbound date transform, outbound dates, DataSource factory, error suffix, `withCacheBypass` optional db |
| `meowbase/UserCtrl/User.php` | `$users` DataSource; user table CRUD in app names |
| `meowbase/UserCtrl/UserGroup.php` | `$groups` + `$groupLinks`; group and membership CRUD |
| `meowbase/UserCtrl/UserPerm.php` | `$userPerms` + `$groupPerms`; permission CRUD |
| `meowbase/UserCtrl/UserManager.php` | `create(MeowBase $meow, CachedDBInterface $db, …)` |
| `tests/UserCtrlTest.php` | `meow()` helper; pass `$meow`; mapping / date / CSV PK / `forceLoad` / `create()` extras |
| `example/demo.php` | Pass `$meow` into UserCtrl stack helpers |
| `docs/user-guide/en/UserCtrl.md` | `create($meow, $db, …)` |
| `docs/user-guide/zh-Hant/UserCtrl.md` | Same |

No new classes. No composer / PSR-4 change.

---

### Task 1: Trait helpers, MeowBase constructors, test harness

**Files:**
- Modify: `meowbase/UserCtrl/UserCtrlTrait.php`
- Modify: `meowbase/UserCtrl/User.php` (constructor + property only; CRUD still on `$this->db`)
- Modify: `meowbase/UserCtrl/UserGroup.php` (constructor + properties only)
- Modify: `meowbase/UserCtrl/UserPerm.php` (constructor + properties only)
- Modify: `tests/UserCtrlTest.php` (helpers + `createUserCtrlStack`)

**Interfaces:**
- Consumes: `DataSource::__construct(MeowBase $meow, SourceAdapterInterface $adapter, array $schema = [])`, `CachedDBSourceAdapter::__construct(CachedDBInterface $db, string $table)`
- Produces:
  - `User::__construct(MeowBase $meow, CachedDBInterface $db, array $config = [])`
  - `UserGroup::__construct(MeowBase $meow, CachedDBInterface $db, array $config = [], ?CachedDBInterface $linkDb = null)`
  - `UserPerm::__construct(MeowBase $meow, CachedDBInterface $db, array $config = [], ?CachedDBInterface $groupPermDb = null)`
  - Trait: `schemaFromFieldMap`, `inboundUnixTime`, `applyOutboundDates`, `makeCachedDbDataSource`, `appendDataSourceError`, `withCacheBypass(bool $forceLoad, callable $callback, ?CachedDBInterface $db = null)`
  - Properties: `User::$users`, `UserGroup::$groups`, `UserGroup::$groupLinks`, `UserPerm::$userPerms`, `UserPerm::$groupPerms` (all `DataSource`, deny-write)

- [ ] **Step 1: Write the failing harness change**

In `tests/UserCtrlTest.php` add imports and helpers, then pass `MeowBase` into storage constructors. Do not change production constructors yet.

Add these `use` lines:

```php
use Paheon\MeowBase2\Config;
use Paheon\MeowBase2\Container;
use Paheon\MeowBase2\MeowBase;
```

Add methods on `UserCtrlTest` (same pattern as `tests/DataSourceTest.php`):

```php
private function meow(): MeowBase {
    $container = new Container();
    return new MeowBase($container, $container->get(Config::class), [], false);
}
```

In `createUserCtrlStack`, after `$config = [...]`:

```php
$meow = $this->meow();
$user = new User($meow, $userDb, $config);
$group = new UserGroup($meow, $groupDb, $config, $linkDb);
$perm = new UserPerm($meow, $permDb, $config, $groupPermDb);
$manager = new UserManager($user, $config, $password, $group, $perm);
```

- [ ] **Step 2: Run test to verify it fails**

Run: `php vendor/bin/phpunit tests/UserCtrlTest.php --filter testUserStorageCrud`

Expected: FAIL `TypeError` / `ArgumentCountError` — `User::__construct(): Argument #1 ($db) must be of type CachedDBInterface, MeowBase given` (or extra argument).

- [ ] **Step 3: Implement trait helpers**

Replace `withCacheBypass` and add helpers on `UserCtrlTrait`. Add:

```php
use Paheon\MeowBase2\DataSource\Adapter\CachedDBSourceAdapter;
use Paheon\MeowBase2\DataSource\DataSource;
use Paheon\MeowBase2\MeowBase;
```

Keep existing `$db`, `appendDbError`, `syncPrimaryKeyAfterInsert`, `resolveRecordPrimaryKey`.

```php
/**
 * @param array<string, string> $map app => source
 * @param list<string> $intFields
 * @param list<string> $dateFields
 * @return array<string, array<string, mixed>>
 */
protected function schemaFromFieldMap(array $map, array $intFields = [], array $dateFields = []): array {
    $schema = [];
    foreach ($map as $app => $source) {
        $spec = ['source' => $source];
        if (in_array($app, $intFields, true)) {
            $spec['type'] = 'int';
        } elseif (in_array($app, $dateFields, true)) {
            $spec['transform'] = fn (mixed $v, array $row): int => $this->inboundUnixTime($v, $row);
        } else {
            $spec['type'] = 'string';
        }
        $schema[$app] = $spec;
    }
    return $schema;
}

protected function inboundUnixTime(mixed $value, array $row = []): int {
    if ($value === null || $value === '' || $value === '0000-00-00 00:00:00') {
        return 0;
    }
    $ts = strtotime((string) $value);
    return $ts === false ? 0 : $ts;
}

/**
 * @param array<string, mixed> $record
 * @param list<string> $dateFields
 * @return array<string, mixed>
 */
protected function applyOutboundDates(array $record, array $dateFields): array {
    foreach ($dateFields as $field) {
        if (!array_key_exists($field, $record)) {
            continue;
        }
        $value = $record[$field];
        $record[$field] = ($value === null || $value === '' || $value === 0 || $value === '0')
            ? '0000-00-00 00:00:00'
            : date('Y-m-d H:i:s', (int) $value);
    }
    return $record;
}

/**
 * @param array<string, array<string, mixed>> $schema
 */
protected function makeCachedDbDataSource(MeowBase $meow, CachedDBInterface $db, string $table, array $schema): DataSource {
    return new DataSource($meow, new CachedDBSourceAdapter($db, $table), $schema);
}

protected function appendDataSourceError(DataSource $ds): void {
    $dsError = (string) $ds->lastError;
    if ($dsError !== '') {
        $this->lastError .= ' [DataSource: ' . $dsError . ']';
    }
}

/**
 * @param callable(): mixed $callback
 */
protected function withCacheBypass(bool $forceLoad, callable $callback, ?CachedDBInterface $db = null): mixed {
    if (!$forceLoad) {
        return $callback();
    }

    $cacheDb = $db ?? $this->db;
    if (!$cacheDb instanceof CachedDBCSV && !$cacheDb instanceof CachedDBSQL) {
        return $callback();
    }

    $original = $cacheDb->enableCache;
    $cacheDb->enableCache = false;
    try {
        return $callback();
    } finally {
        $cacheDb->enableCache = $original;
    }
}
```

Do **not** add `csvRowID` to `schemaFromFieldMap`.

- [ ] **Step 4: Implement constructors (CRUD still uses `$this->db`)**

`User.php` — add uses, property, constructor. Leave `normUserRec` and CRUD on CachedDB for this task so existing tests pass.

```php
use Paheon\MeowBase2\DataSource\DataSource;
use Paheon\MeowBase2\MeowBase;

protected DataSource $users;

public function __construct(MeowBase $meow, CachedDBInterface $db, array $config = []) {
    $this->db = $db;
    $this->denyWrite = array_merge($this->denyWrite, ['db', 'userTable', 'userFields', 'users']);

    if (isset($config['userTable'])) {
        $this->userTable = (string)$config['userTable'];
    }
    if (isset($config['userFields']) && is_array($config['userFields'])) {
        $this->userFields = array_merge($this->userFields, $config['userFields']);
    }

    $this->users = $this->makeCachedDbDataSource(
        $meow,
        $db,
        $this->userTable,
        $this->schemaFromFieldMap(
            $this->userFields,
            ['userID', 'status'],
            ['loginTime', 'logoutTime', 'lastActive']
        )
    );
}
```

Do not set `$this->users->useException` or `$this->users->skipInvalid`.

`UserGroup.php` — same pattern:

```php
protected DataSource $groups;
protected DataSource $groupLinks;

public function __construct(MeowBase $meow, CachedDBInterface $db, array $config = [], ?CachedDBInterface $linkDb = null) {
    $this->db = $db;
    $this->linkDb = $linkDb ?? $db;
    $this->denyWrite = array_merge($this->denyWrite, [
        'db', 'linkDb', 'userGroupFields', 'userGroupTable', 'userGroupLinkTable', 'userGroupLinkFields',
        'groups', 'groupLinks',
    ]);
    // existing config merges for tables/fields, then:
    $this->groups = $this->makeCachedDbDataSource(
        $meow,
        $this->db,
        $this->userGroupTable,
        $this->schemaFromFieldMap($this->userGroupFields, ['groupID'])
    );
    $this->groupLinks = $this->makeCachedDbDataSource(
        $meow,
        $this->linkDb,
        $this->userGroupLinkTable,
        $this->schemaFromFieldMap($this->userGroupLinkFields, ['userID', 'groupID'])
    );
}
```

`UserPerm.php`:

```php
protected DataSource $userPerms;
protected DataSource $groupPerms;

public function __construct(MeowBase $meow, CachedDBInterface $db, array $config = [], ?CachedDBInterface $groupPermDb = null) {
    $this->db = $db;
    $this->groupPermDb = $groupPermDb ?? $db;
    $this->denyWrite = array_merge($this->denyWrite, [
        'db', 'groupPermDb', 'userPermTable', 'userGroupPermTable', 'userPermFields', 'userGroupPermFields',
        'userPerms', 'groupPerms',
    ]);
    // existing config merges, then:
    $this->userPerms = $this->makeCachedDbDataSource(
        $meow,
        $this->db,
        $this->userPermTable,
        $this->schemaFromFieldMap($this->userPermFields, ['userID', 'value'])
    );
    $this->groupPerms = $this->makeCachedDbDataSource(
        $meow,
        $this->groupPermDb,
        $this->userGroupPermTable,
        $this->schemaFromFieldMap($this->userGroupPermFields, ['groupID', 'value'])
    );
}
```

- [ ] **Step 5: Run tests and make sure they pass**

Run: `php vendor/bin/phpunit tests/UserCtrlTest.php`

Expected: PASS (CRUD still on CachedDB).

- [ ] **Step 6: Commit**

```bash
git add meowbase/UserCtrl/UserCtrlTrait.php meowbase/UserCtrl/User.php meowbase/UserCtrl/UserGroup.php meowbase/UserCtrl/UserPerm.php tests/UserCtrlTest.php
git commit -m "feat(UserCtrl): require MeowBase and build per-table DataSources"
```

---

### Task 2: User CRUD via DataSource

**Files:**
- Modify: `meowbase/UserCtrl/User.php`
- Modify: `tests/UserCtrlTest.php`

**Interfaces:**
- Consumes: Task 1 `$users`, `applyOutboundDates`, `appendDataSourceError`, `withCacheBypass`, `$this->db` PK helpers
- Produces: `getUserByID` / `getMultiUserByID` / `getUserByLoginName` / `createUser` / `updateUser` / `delUser` using app-name DataSource API; `normUserRec` removed

- [ ] **Step 1: Write the failing tests**

Append to `tests/UserCtrlTest.php`:

```php
public function testUserRecordUsesAppKeysAndUnixDates(): void {
    $stack = $this->createUserCtrlStack();
    $user = $stack['user'];
    $hash = $stack['password']->getPasswordHash('Date#Pass1');
    $loginTs = (int) strtotime('2026-01-15 12:00:00');

    $userID = $user->createUser('dater', $hash, [
        'userName' => 'Dater',
        'email' => 'dater@example.com',
        'loginTime' => 0,
    ]);
    self::assertGreaterThanOrEqual(0, $userID);

    $rec = $user->getUserByID($userID, true);
    self::assertIsArray($rec);
    self::assertArrayHasKey('userID', $rec);
    self::assertArrayNotHasKey('user_id', $rec);
    self::assertArrayNotHasKey('csvRowID', $rec);
    self::assertSame(0, $rec['loginTime']);
    self::assertSame(0, $rec['logoutTime']);
    self::assertSame(0, $rec['lastActive']);

    self::assertTrue($user->updateUser(['loginTime' => $loginTs], $userID));
    $rec2 = $user->getUserByID($userID, true);
    self::assertSame($loginTs, $rec2['loginTime'] ?? null);

    $raw = $stack['user']->db->get('users', null, '*', ['user_id' => $userID]);
    self::assertIsArray($raw);
    self::assertSame('2026-01-15 12:00:00', $raw['login_time'] ?? null);
}

public function testGetMultiUserByIDSelectsByAppUserID(): void {
    $stack = $this->createUserCtrlStack();
    $user = $stack['user'];
    $hash = $stack['password']->getPasswordHash('x');
    $id1 = $user->createUser('multi_a', $hash, ['userName' => 'A']);
    $id2 = $user->createUser('multi_b', $hash, ['userName' => 'B']);
    $rows = $user->getMultiUserByID([$id1, $id2]);
    self::assertCount(2, $rows);
    $ids = array_column($rows, 'userID');
    self::assertContains($id1, $ids);
    self::assertContains($id2, $ids);
}

public function testForceLoadRestoresCachedDbEnableCache(): void {
    $stack = $this->createUserCtrlStack();
    $user = $stack['user'];
    $user->db->enableCache = true;
    $hash = $stack['password']->getPasswordHash('x');
    $id = $user->createUser('cache_user', $hash, ['userName' => 'C']);
    $user->getUserByID($id, true);
    self::assertTrue($user->db->enableCache);
}
```

`User::$db` is deny-write but readable via PropertyCtrl (`$user->db`). If `__get` blocks it, use `ReflectionObject` to read `db` in the date test instead of `$stack['user']->db`.

- [ ] **Step 2: Run tests to verify they fail**

Run: `php vendor/bin/phpunit tests/UserCtrlTest.php --filter testUserRecordUsesAppKeysAndUnixDates`

Expected: FAIL — returned record still has `csvRowID` and/or `login_time` source keys (current `normUserRec` keeps unmapped fields). After DataSource they must be gone and `loginTime` must be `0`.

- [ ] **Step 3: Convert User CRUD**

Delete `normUserRec`. Keep `getUserField`. Replace methods as follows.

`getUserByID`:

```php
$result = $this->withCacheBypass($forceLoad, fn () => $this->users->get(null, ['userID' => $userID]));
if (!$result) {
    $this->lastError = 'User ID not found';
    $this->throwException($this->lastError, 2);
    return null;
}
return $result;
```

Keep the `$userID < 0` check and codes unchanged. `$checkExists` stays unused (same as today).

`getMultiUserByID`:

```php
$where = $userID === [] ? null : ['userID' => $userID];
$rows = $this->withCacheBypass($forceLoad, fn () => $this->users->select(null, $where));
if ($rows === []) {
    $this->lastError = 'User ID not found';
    $this->throwException($this->lastError, 2);
    return [];
}
return $rows;
```

No CachedDB row callback.

`getUserByLoginName`: empty login → code 3; then:

```php
$result = $this->withCacheBypass($forceLoad, fn () => $this->users->get(null, ['loginName' => $loginName]));
if (!$result) {
    $this->lastError = 'Login name not found';
    $this->throwException($this->lastError, 4);
    return null;
}
return $result;
```

`createUser`: empty login → -3. Duplicate:

```php
if ($this->users->has(['loginName' => $loginName])) {
    $this->lastError = 'Login name already exists';
    $this->throwException($this->lastError, 4);
    return -4;
}
```

Payload stays **app** keys (do not run `getUserField` on `fieldList`):

```php
$payload = array_merge($fieldList, [
    'loginName' => $loginName,
    'password' => $passwordHash,
]);
$payload = $this->applyOutboundDates($payload, ['loginTime', 'logoutTime', 'lastActive']);
if ($this->users->insert($payload) === false) {
    $this->lastError = 'Failed to create user record';
    $this->appendDataSourceError($this->users);
    $this->appendDbError();
    $this->throwException($this->lastError, 5);
    return -5;
}
```

CSV PK still on `$this->db` with **source** names:

```php
$loginNameField = $this->getUserField('loginName', 'login_name');
$userIDField = $this->getUserField('userID', 'user_id');
$rec = $this->db->get($this->userTable, null, '*', [$loginNameField => $loginName]);
if (!$rec) {
    $this->lastError = 'Failed to get new user record';
    $this->throwException($this->lastError, 6);
    return -6;
}
$userID = $this->resolveRecordPrimaryKey($rec, $userIDField);
if ($userID < 0) {
    $this->lastError = 'Failed to get new user record';
    $this->throwException($this->lastError, 6);
    return -6;
}
if (!array_key_exists($userIDField, $rec) || $rec[$userIDField] === '' || $rec[$userIDField] === null) {
    $this->syncPrimaryKeyAfterInsert($this->userTable, $userIDField, $userID);
}
return $userID;
```

`updateUser`: empty `$fieldList` → `true`; null `$userID` → code 8; missing user via `getUserByID($userID, true, true)` → false. Then:

```php
$payload = $this->applyOutboundDates($fieldList, ['loginTime', 'logoutTime', 'lastActive']);
$n = $this->users->update($payload, ['userID' => $userID]);
if ($n === 0) {
    $this->lastError = 'Failed to update user record';
    $this->appendDataSourceError($this->users);
    $this->appendDbError();
    $this->throwException($this->lastError, 7);
    return false;
}
return true;
```

`delUser`: same validation as today, then `$this->users->delete(['userID' => $userID])`; `0` → message `Failed to delete user record`, codes 9.

`updatePassword` / `updateUserStatus` stay as wrappers that pass app keys into `updateUser` (they already use `loginTime` / `status` app names).

- [ ] **Step 4: Run tests**

Run: `php vendor/bin/phpunit tests/UserCtrlTest.php --filter "testUserStorageCrud|testUserRecordUsesAppKeysAndUnixDates|testGetMultiUserByIDSelectsByAppUserID|testForceLoadRestoresCachedDbEnableCache|testLoginSuccessAndPostLoginVerification"`

Expected: PASS.

If `testUserRecordUsesAppKeysAndUnixDates` cannot read `$user->db`, switch that assertion to Reflection:

```php
$ref = new ReflectionObject($user);
$prop = $ref->getProperty('db');
$prop->setAccessible(true);
$raw = $prop->getValue($user)->get('users', null, '*', ['user_id' => $userID]);
```

- [ ] **Step 5: Commit**

```bash
git add meowbase/UserCtrl/User.php tests/UserCtrlTest.php
git commit -m "feat(UserCtrl): map User CRUD through DataSource"
```

---

### Task 3: UserGroup CRUD via DataSource

**Files:**
- Modify: `meowbase/UserCtrl/UserGroup.php`
- Test: `tests/UserCtrlTest.php` (`testUserGroupStorageMembership` already exists)

**Interfaces:**
- Consumes: Task 1 `$groups`, `$groupLinks`, `withCacheBypass(..., $this->linkDb)`
- Produces: group and link methods in app names; `normUserGroupRec` / `normUserGroupLinkRecord` removed

- [ ] **Step 1: Write a failing CSV PK / app-key assertion**

Add:

```php
public function testUserGroupRecordUsesAppKeys(): void {
    $stack = $this->createUserCtrlStack();
    $group = $stack['group'];
    $groupID = $group->createUserGroup('mapped_group', ['groupDesc' => 'Mapped']);
    self::assertGreaterThanOrEqual(0, $groupID);
    $rec = $group->getUserGroupByID($groupID, true);
    self::assertIsArray($rec);
    self::assertArrayHasKey('groupID', $rec);
    self::assertArrayNotHasKey('group_id', $rec);
    self::assertArrayNotHasKey('csvRowID', $rec);
    self::assertSame('mapped_group', $rec['groupName'] ?? null);
}
```

- [ ] **Step 2: Run test to verify it fails**

Run: `php vendor/bin/phpunit tests/UserCtrlTest.php --filter testUserGroupRecordUsesAppKeys`

Expected: FAIL on `csvRowID` or `group_id` still present.

- [ ] **Step 3: Convert UserGroup CRUD**

Delete `normUserGroupRec` and `normUserGroupLinkRecord`. Keep `getUserGroupField` / `getUserGroupLinkField`.

Reads (cache bypass default `$this->db`):

- `getUserGroupByID`: `$this->groups->get(null, ['groupID' => $userGroupID])`
- `getUserGroupByName`: `$this->groups->get(null, ['groupName' => $userGroupName])`

Keep the same `lastError` strings and exception codes as today.

`createUserGroup`: keep empty-name / already-exists checks (`getUserGroupByName($name, true)`). Insert app payload:

```php
$payload = array_merge($fieldList, ['groupName' => $userGroupName]);
if ($this->groups->insert($payload) === false) {
    $this->lastError = 'Failed to create user group record';
    $this->appendDataSourceError($this->groups);
    $this->appendDbError();
    $this->throwException($this->lastError, 5);
    return -5;
}
```

Then PK via `$this->db->get($this->userGroupTable, null, '*', [$this->getUserGroupField('groupName', 'group_name') => $userGroupName])` + `resolveRecordPrimaryKey` + `syncPrimaryKeyAfterInsert` (same as today’s steps 2–4, source column names).

`updateUserGroup`: `$this->groups->update($fieldList, ['groupID' => $userGroupID])`; `0` → `Failed to update user group` code 9.

`delUserGroup`: `$this->groups->delete(['groupID' => $userGroupID])`; on success also `$this->groupLinks->delete(['groupID' => $userGroupID])` (today’s link cleanup does not require a non-zero link count).

Link methods — pass `$this->linkDb` into `withCacheBypass`:

```php
return (bool) $this->withCacheBypass(
    $forceLoad,
    fn () => $this->groupLinks->has(['userID' => $userID, 'groupID' => $userGroupID]),
    $this->linkDb
);
```

`getUsersInGroup`:

```php
$linkRecords = $this->withCacheBypass(
    $forceLoad,
    fn () => $this->groupLinks->select(null, ['groupID' => $userGroupID]),
    $this->linkDb
);
if ($linkRecords === []) {
    return [];
}
$userIDs = [];
foreach ($linkRecords as $record) {
    if (isset($record['userID'])) {
        $userIDs[] = (int) $record['userID'];
    }
}
return array_values(array_unique($userIDs));
```

`getGroupsByUser`: `select(['groupID'], ['userID' => $userID])` with `$this->linkDb` bypass; collect `groupID` ints.

`addUserToGroup`: if already in group, `true`. Else `$this->groupLinks->insert(['userID' => $userID, 'groupID' => $userGroupID]) === false` → `Failed to add user to group` code 11 + `appendDataSourceError($this->groupLinks)` + `appendDbError()`.

`delUserFromGroup`: missing group ID code 7; not in group → `true`; else `$this->groupLinks->delete(['userID' => $userID, 'groupID' => $userGroupID]) === 0` → `Failed to remove user from group` code 12.

- [ ] **Step 4: Run tests**

Run: `php vendor/bin/phpunit tests/UserCtrlTest.php --filter "testUserGroupStorageMembership|testUserGroupRecordUsesAppKeys|testManagerGroupAndPermissionIntegration"`

Expected: PASS.

- [ ] **Step 5: Commit**

```bash
git add meowbase/UserCtrl/UserGroup.php tests/UserCtrlTest.php
git commit -m "feat(UserCtrl): map UserGroup CRUD through DataSource"
```

---

### Task 4: UserPerm CRUD via DataSource

**Files:**
- Modify: `meowbase/UserCtrl/UserPerm.php`
- Test: `tests/UserCtrlTest.php` (`testUserPermStorageRoundTrip`)

**Interfaces:**
- Consumes: Task 1 `$userPerms`, `$groupPerms`; `withCacheBypass(..., $this->groupPermDb)` for group-perm reads/writes that go through `$groupPerms`
- Produces: `getUserPerm` still returns `array<string,int>` permission => value (not full rows); same for `getGroupPerm`; `normUserPermRec` / `normGroupPermRec` removed

- [ ] **Step 1: Write a failing type assertion**

Add:

```php
public function testUserPermValueIsIntAndUsesAppKeys(): void {
    $stack = $this->createUserCtrlStack();
    $perm = $stack['perm'];
    $userID = $stack['user']->createUser('perm_keys', 'hash', ['userName' => 'PK']);
    self::assertTrue($perm->setUserPerm($userID, 'box', 'open', 3));
    $map = $perm->getUserPerm($userID, 'box');
    self::assertSame(3, $map['open'] ?? null);
    self::assertIsInt($map['open']);
}
```

This may already pass today. Keep it as the regression lock for the DataSource conversion. If it passes before the conversion, still convert production code in Step 3; the round-trip test is the real gate.

- [ ] **Step 2: Run existing perm test (baseline)**

Run: `php vendor/bin/phpunit tests/UserCtrlTest.php --filter testUserPermStorageRoundTrip`

Expected: PASS on current CachedDB implementation. After Step 3 it must still pass.

- [ ] **Step 3: Convert UserPerm CRUD**

Delete `normUserPermRec` and `normGroupPermRec`. Keep `getUserPermField` / `getUserGroupPermField`.

`getUserPerm`:

```php
$rows = $this->userPerms->select(
    ['permission', 'value'],
    ['userID' => $userID, 'item' => $item]
);
if ($rows === []) {
    return [];
}
$permissions = [];
foreach ($rows as $row) {
    $permName = (string) ($row['permission'] ?? '');
    if ($permName !== '') {
        $permissions[$permName] = (int) ($row['value'] ?? 0);
    }
}
return $permissions;
```

`setUserPerm`:

```php
$where = ['userID' => $userID, 'item' => $item, 'permission' => $permission];
$existing = $this->userPerms->get(['value'], $where);
if ($existing !== null) {
    $n = $this->userPerms->update(['value' => $value], $where);
    if ($n === 0) {
        $this->lastError = 'Failed to update user permission';
        $this->appendDataSourceError($this->userPerms);
        $this->appendDbError();
        $this->throwException($this->lastError, 2);
        return false;
    }
} else {
    $ok = $this->userPerms->insert([
        'userID' => $userID,
        'item' => $item,
        'permission' => $permission,
        'value' => $value,
    ]);
    if ($ok === false) {
        $this->lastError = 'Failed to insert user permission';
        $this->appendDataSourceError($this->userPerms);
        $this->appendDbError();
        $this->throwException($this->lastError, 1);
        return false;
    }
}
return true;
```

`delUserPerm`: `$where = ['userID' => $userID, 'item' => $item]` plus `permission` if not null; `delete` returning `0` → `Failed to remove user permission` code 3.

`getGroupPerm` / `setGroupPerm` / `delGroupPerm`: same shape on `$this->groupPerms` with `groupID` instead of `userID`. For any `withCacheBypass` you add around group-perm DataSource calls, pass `$this->groupPermDb` as the third argument. Keep messages/codes: update 5, insert 4, delete 6.

- [ ] **Step 4: Run tests**

Run: `php vendor/bin/phpunit tests/UserCtrlTest.php --filter "testUserPermStorageRoundTrip|testUserPermValueIsIntAndUsesAppKeys|testLoginSuccessAndPostLoginVerification|testManagerGroupAndPermissionIntegration"`

Expected: PASS.

- [ ] **Step 5: Commit**

```bash
git add meowbase/UserCtrl/UserPerm.php tests/UserCtrlTest.php
git commit -m "feat(UserCtrl): map UserPerm CRUD through DataSource"
```

---

### Task 5: `UserManager::create` MeowBase + extra DB coalescing

**Files:**
- Modify: `meowbase/UserCtrl/UserManager.php` (`create` only; `__construct` unchanged)
- Modify: `tests/UserCtrlTest.php`

**Interfaces:**
- Consumes: Task 1 constructors
- Produces:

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
```

Coalesce (SQL and CSV, same):

```php
$groupDb = $groupDb ?? $db;
$linkDb = $linkDb ?? $groupDb;
$permDb = $permDb ?? $db;
$groupPermDb = $groupPermDb ?? $permDb;
```

Then `new User($meow, $db, $config)`, `new UserGroup($meow, $groupDb, $config, $linkDb)`, `new UserPerm($meow, $permDb, $config, $groupPermDb)`.

- [ ] **Step 1: Write the failing tests**

```php
public function testCreateCoalescesNullExtraDbsAndHonorsNonNull(): void {
    $stack = $this->createUserCtrlStack();
    $meow = $this->meow();
    $config = [
        'sessionVarName' => 'userctrl_create_session',
        'singleLogin' => false,
        'lifeTime' => 3600,
        'password' => ['type' => UserManager::PASSWORD_ENCRYPTED],
    ];

    $managerSame = UserManager::create($meow, $stack['user']->db, $config, $stack['password']);
    self::assertSame($stack['user']->db, $this->storageDb($managerSame->userObj));
    self::assertSame($stack['user']->db, $this->storageDb($managerSame->userGroupObj));
    self::assertSame($stack['user']->db, $this->storageDb($managerSame->userPermObj));

    $paths = $stack['paths'];
    $groupDb = $this->createCsvDb(['group_id', 'group_name', 'group_desc'], 'g2', $paths[1]);
    $linkDb = $this->createCsvDb(['user_id', 'group_id'], 'l2', $paths[2]);
    $permDb = $this->createCsvDb(['user_id', 'item', 'permission', 'value'], 'p2', $paths[3]);
    $groupPermDb = $this->createCsvDb(['group_id', 'item', 'permission', 'value'], 'gp2', $paths[4]);

    $managerSplit = UserManager::create(
        $meow,
        $stack['user']->db,
        $config,
        $stack['password'],
        $groupDb,
        $linkDb,
        $permDb,
        $groupPermDb
    );
    self::assertSame($this->storageDb($stack['group']), $this->storageDb($managerSplit->userGroupObj));
    self::assertNotSame($this->storageDb($managerSplit->userObj), $this->storageDb($managerSplit->userGroupObj));
}

private function storageDb(object $storage): CachedDBInterface {
    $ref = new ReflectionObject($storage);
    $prop = $ref->getProperty('db');
    $prop->setAccessible(true);
    return $prop->getValue($storage);
}
```

If PropertyCtrl already exposes `db` / `userObj`, you may drop `storageDb` and use those getters. `userObj` / `userGroupObj` / `userPermObj` are on UserManager deny-write; read via `__get` if available, otherwise Reflection on UserManager too.

**Note:** `UserManager::create($meow, $stack['user']->db, …)` with all extras null will point groups/perms at the **users** CSV file. That is intentional for the coalesce assertion. Do not call `createUserGroup` on `$managerSame`. The split manager reuses the already-created CSV paths from `$stack`.

- [ ] **Step 2: Run test to verify it fails**

Run: `php vendor/bin/phpunit tests/UserCtrlTest.php --filter testCreateCoalescesNullExtraDbsAndHonorsNonNull`

Expected: FAIL — `UserManager::create(): Argument #1 ($db) must be of type CachedDBInterface, MeowBase given`.

- [ ] **Step 3: Implement `create()`**

In `meowbase/UserCtrl/UserManager.php` add `use Paheon\MeowBase2\MeowBase;` and replace `create()`:

```php
public static function create(
    MeowBase $meow,
    CachedDBInterface $db,
    array $config = [],
    ?Password $pwdObj = null,
    ?CachedDBInterface $groupDb = null,
    ?CachedDBInterface $linkDb = null,
    ?CachedDBInterface $permDb = null,
    ?CachedDBInterface $groupPermDb = null,
): self {
    $groupDb = $groupDb ?? $db;
    $linkDb = $linkDb ?? $groupDb;
    $permDb = $permDb ?? $db;
    $groupPermDb = $groupPermDb ?? $permDb;

    return new self(
        new User($meow, $db, $config),
        $config,
        $pwdObj,
        new UserGroup($meow, $groupDb, $config, $linkDb),
        new UserPerm($meow, $permDb, $config, $groupPermDb),
    );
}
```

Leave `__construct` unchanged. Update the docblock: extras are optional; null falls back as above for SQL and CSV.

- [ ] **Step 4: Run tests**

Run: `php vendor/bin/phpunit tests/UserCtrlTest.php`

Expected: PASS (entire UserCtrl suite).

- [ ] **Step 5: Commit**

```bash
git add meowbase/UserCtrl/UserManager.php tests/UserCtrlTest.php
git commit -m "feat(UserCtrl): pass MeowBase into UserManager::create"
```

---

### Task 6: Demo and user-guide

**Files:**
- Modify: `example/demo.php` (`createDemoUserCtrlCsvStack`, `createDemoUserCtrlSqlStack`, `createDemoUserCtrlStackByEngine`, call sites ~4740–4959)
- Modify: `docs/user-guide/en/UserCtrl.md`
- Modify: `docs/user-guide/zh-Hant/UserCtrl.md`

**Interfaces:**
- Consumes: Task 1 constructors; Task 5 `UserManager::create`
- Produces: demo stacks compile; docs show `$meow` first; extras documented as optional (`null` → `$db`)

- [ ] **Step 1: Update demo helpers**

`createDemoUserCtrlCsvStack(MeowBase $meow, Cache $cache, SysLog $log, ?array $reusePaths = null)`:

```php
$user = new User($meow, $userDb, $config);
$group = new UserGroup($meow, $groupDb, $config, $linkDb);
$perm = new UserPerm($meow, $permDb, $config, $groupPermDb);
```

`createDemoUserCtrlSqlStack(MeowBase $meow, Config $config, …)`: `new User($meow, $db, $ucConfig)` and the matching UserGroup / UserPerm lines (they already pass `$db` for link/groupPerm).

`createDemoUserCtrlStackByEngine(MeowBase $meow, string $engine, Cache $cache, SysLog $log, Config $config, ?array $reuseKey = null)`:

```php
return createDemoUserCtrlCsvStack($meow, $cache, $log, $reuseKey['paths'] ?? null);
return createDemoUserCtrlSqlStack($meow, $config, $cache, $log, $reuseKey);
```

Every call site that currently does `createDemoUserCtrlStackByEngine($engine, $cache, $log, $meow->config)` becomes `createDemoUserCtrlStackByEngine($meow, $engine, $cache, $log, $meow->config)` (including the `$reuseKey` overload). Update nearby demo comment strings that show the old helper signature.

- [ ] **Step 2: Update user-guide**

`docs/user-guide/en/UserCtrl.md`:

- Lifecycle line: `UserManager::create($meow, $db, $config, $password[, group/link/perm DBs])`
- Wire row: Build `User` + `UserGroup` + `UserPerm` on CachedDB; mapping is DataSource internally. Optional extra CachedDBs; `null` uses `$db`.
- Usage snippet: add `use Paheon\MeowBase2\MeowBase;` only if the snippet already has `$meow`; otherwise keep constructing from the app’s `$meow` and change the call to:

```php
$userManager = UserManager::create($meow, $db, $config, $password);
```

Add one sentence: storage constructors are `new User($meow, $db, $config)`; do not pass DataSource. Do not document DataSource as a UserCtrl constructor argument.

`docs/user-guide/zh-Hant/UserCtrl.md`: same signature and meaning (`null` 則用 `$db`；對應到 DataSource 是內部實作).

- [ ] **Step 3: Run the UserCtrl suite again**

Run: `php vendor/bin/phpunit tests/UserCtrlTest.php`

Expected: PASS.

Demo is not PHPUnit. After the signature change, `php -l example/demo.php` must succeed:

Run: `php -l example/demo.php`

Expected: `No syntax errors detected`.

- [ ] **Step 4: Commit**

```bash
git add example/demo.php docs/user-guide/en/UserCtrl.md docs/user-guide/zh-Hant/UserCtrl.md
git commit -m "docs(UserCtrl): pass MeowBase into create() examples"
```

Do not stage other dirty demo / Router / Mail files.

---

## Self-review (spec coverage)

| Spec item | Task |
| --- | --- |
| MeowBase first on create + storage constructors | 1, 5 |
| CachedDB public constructors; DataSource internal | 1 |
| One DataSource per table; schema from field maps | 1 |
| No csvRowID in schema; CSV PK via `$db` after insert | 1, 2, 3 |
| App-name CRUD; ints; Unix dates | 2–4 |
| Inbound transform; outbound in UserCtrl | 1, 2 |
| `getMultiUserByID` DataSource IN / all rows | 2 |
| `withCacheBypass` optional db | 1, 3, 4 |
| Error: UserCtrl message + `[DataSource: …]` + `appendDbError` | 2–4 |
| `skipInvalid` default; no DataSource `useException` | 1 |
| `create()` extras `??` coalesce for SQL and CSV | 5 |
| `UserManager::__construct` unchanged | 5 |
| Tests + demo + user-guide | 1–2, 5–6 |
| Out of scope (DataSource write transform, session logic, unrelated dirty files) | not scheduled |
