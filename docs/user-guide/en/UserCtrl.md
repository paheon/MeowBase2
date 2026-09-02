# UserCtrl — Login, permissions and groups

[正體中文](../zh-Hant/UserCtrl.md)

## Design Philosophy

UserCtrl manages user authentication, authorization, and group memberships. Designed to be engine-agnostic, it can be backed by either an SQL database or local CSV files via the `CachedDB` layer. `UserManager` acts as the primary orchestrator, unifying operations across the underlying `User`, `UserGroup`, and `UserPerm` storage components. This design allows permissions to be checked uniformly, abstracting away whether they come from the user's direct assignment or inherited from their group memberships.

## How it works & when to use

- **UserManager**: The main interface you will interact with. It manages session state (with support for both CLI and Web environments), handles logins, checks passwords, issues permission checks, and manages CRUD proxies to the underlying objects.
- **Storage Layer**:
  - **User**: Handles user accounts, statuses, and password hashes.
  - **UserGroup**: Manages groups and the junction table linking users to groups.
  - **UserPerm**: Handles fine-grained permissions for specific items at both the user level and group level.
- **When to use**: Use this component whenever your application needs authentication, single-login enforcement, or fine-grained role-based access control (RBAC).

`User`, `UserGroup`, and `UserPerm` share `UserCtrlTrait` for CachedDB error surfacing and cache-bypass helpers — you normally talk only to `UserManager`.

## Lifecycle

Auth and permission flow through `UserManager` over CachedDB-backed storage.

```text
UserManager::create($meow, $db, $config, $password[, group/link/perm DBs])
    │
    ├─ createUser / createUserGroup / addUserToGroup
    ├─ setUserPermission / setGroupPermission
    │
login($loginName, $password)
    → verify hash → session (web $_SESSION or CLI local store)
    → updateUserStatus(login)
    │
isLoggedIn() / continueLogin() / touchSession()
    │
checkUserPermission($item, $permission, $level)
    → user perms ∪ group perms; grant if value > $level
    │
logout() → clear session → updateUserStatus(logout)
```

| Step | Who | What |
|------|-----|------|
| Wire | `UserManager::create` | Build `User` + `UserGroup` + `UserPerm` on CachedDB; mapping is DataSource internally. Optional extra CachedDBs; `null` uses `$db`. |
| Provision | `createUser` / `createUserGroup` / `addUserToGroup` | Accounts, groups, membership |
| Authorize data | `setUserPermission` / `setGroupPermission` | Direct and group-level `(item, permission, value)` |
| Login | `login` | Password check → session; optional `singleLogin` invalidates older sessions |
| Session | `isLoggedIn` / `continueLogin` / `touchSession` | Validate / restore / extend lifetime |
| Check | `checkUserPermission` | True when effective value is **strictly greater than** `$level` |
| Logout | `logout` | End session and patch logout status |

There is no dedicated UserCtrl config file — pass a `$config` array (see Config Reference).

Storage constructors are `new User($meow, $db, $config)` (and the matching `UserGroup` / `UserPerm` forms); do not pass DataSource.

## Usage

```php
use Paheon\MeowBase2\CachedDB\CachedDBFactory;
use Paheon\MeowBase2\UserCtrl\UserManager;
use Paheon\MeowBase2\Tools\Password;

// 1. Prepare your CachedDB storage (e.g. SQL or CSV)
// $db = CachedDBFactory::create(...);

// 2. Prepare password hasher
$password = new Password(['algorithm' => 'sha256']);

// 3. Create the UserManager orchestrator
$config = [
    'sessionVarName' => 'meow_userctrl',
    'singleLogin' => false,
    'password' => ['type' => UserManager::PASSWORD_ENCRYPTED]
];
$userManager = UserManager::create($meow, $db, $config, $password);

// 4. Check if user is logged in
if (!$userManager->isLoggedIn()) {
    $userManager->login('demo_tester', 'Demo#UserCtrl2026');
}
```

## Examples

### 1. Create account, group membership, permissions

```php
$userID = $userManager->createUser('demo_tester', 'Demo#UserCtrl2026', [
    'userName' => 'Demo Tester',
    'email' => 'demo@test.local',
]);

$groupID = $userManager->createUserGroup('demo_testers', ['groupDesc' => 'Test group']);
$userManager->addUserToGroup($userID, $groupID);

$userManager->setUserPermission($userID, 'articles', 'read', 2);
$userManager->setGroupPermission($groupID, 'articles', 'publish', 7);
```

### 2. Login check

```php
if (!$userManager->isLoggedIn()) {
    if (!$userManager->login('demo_tester', 'Demo#UserCtrl2026')) {
        echo $userManager->lastError; // e.g. user not found / bad password
        return;
    }
}

echo 'Logged in as user #' . $userManager->resolveUserID();
$userManager->touchSession(); // extend lifetime while active
```

### 3. Permission check (user ∪ group)

```php
// Requires effective 'read' on 'articles' with value strictly > 1
if ($userManager->checkUserPermission('articles', 'read', 1)) {
    echo "Access granted.\n";
}

// Group-inherited publish (value 7 > 0)
if ($userManager->checkUserPermission('articles', 'publish', 0)) {
    echo "Can publish.\n";
}

$values = $userManager->getUserPermissionValue('articles', 'read');
```

### 4. Group membership queries

```php
$groups = $userManager->getGroupsByUser($userID, true); // list of group IDs
$members = $userManager->getUsersInGroup($groupID, true);

// Via storage object when you hold UserGroup directly:
// $userGroup->isUserInGroup($userID, $groupID);
```

### 5. Session and logout

```php
// With singleLogin=true in config, a new login invalidates older sessions for that user
if ($userManager->isLoggedIn()) {
    $userManager->logout();
}
```

## Common members (concise)

- **UserManager**: `login()`, `logout()`, `isLoggedIn()`, `checkUserPermission()`, `createUser()`, `addUserToGroup()`
- **User**: `getUserByID()`, `getUserByLoginName()`
- **UserGroup**: `getUserGroupByID()`, `getGroupsByUser()`
- **UserPerm**: `getUserPerm()`, `getGroupPerm()`

## Public API Reference

### `Paheon\MeowBase2\UserCtrl\UserManager`

| Type | Member | Description |
| ---- | ------ | ----------- |
| `const` | `PASSWORD_PLAIN` | Indicates passwords are stored as plain text (`plain`). |
| `const` | `PASSWORD_ENCRYPTED` | Indicates passwords are hashed (`encrypted`). |
| `const` | `LOGIN_LIFE_TIME` | Default login life time in seconds (3600). |
| `method` | `static resetSharedLocalSessions(): void` | Clears local CLI session storage. |
| `method` | `static create(MeowBase $meow, CachedDBInterface $db, array $config = [], ?Password $pwdObj = null, ?CachedDBInterface $groupDb = null, ?CachedDBInterface $linkDb = null, ?CachedDBInterface $permDb = null, ?CachedDBInterface $groupPermDb = null): self` | Factory method to build a fully wired UserManager. Optional extra CachedDBs; `null` uses `$db`. |
| `method` | `__construct(User $userObj, array $config = [], ?Password $pwdObj = null, ?UserGroup $userGroupObj = null, ?UserPerm $userPermObj = null)` | Initializes the manager with underlying storage objects. |
| `method` | `login(string $loginName, string $password, ?bool $forceLogin = null): bool` | Authenticates a user and starts a session. |
| `method` | `logout(): void` | Terminates the user's session and updates their status. |
| `method` | `continueLogin(): bool` | Validates and restores an existing session. |
| `method` | `isLoggedIn(bool $forceLogout = true): bool` | Checks if the current session is active and valid. |
| `method` | `resolveUserID(?int $userID = null): ?int` | Returns the provided ID or the current logged-in user's ID. |
| `method` | `touchSession(?int $currTime = null): void` | Extends the active session's lifetime. |
| `method` | `getSessionID(): ?string` | Returns the current database session ID. |
| `method` | `changePassword(?string $newPassword = null, ?string $oldPassword = null): string\|false` | Changes the current user's password. |
| `method` | `checkPassword(string $password, string $hash): bool` | Verifies a plain text password against a hash. |
| `method` | `getPasswordHash(string $password): string` | Hashes a plain text password using the injected `Password` tool. |
| `method` | `genPassword(): string` | Generates a strong random password. |
| `method` | `getUserByID(int $userID, bool $forceLoad = false, bool $checkExists = false): ?array` | Retrieves user data by ID. |
| `method` | `getUserByLoginName(string $loginName, bool $forceLoad = false): ?array` | Retrieves user data by login name. |
| `method` | `updateUserStatus(bool $login, int $lastActiveTime, ?string $sessionID = null, ?int $loginTime = null, ?int $userID = null): bool` | Updates the database login/logout timestamps and status. |
| `method` | `updatePassword(string $passwordHash, ?int $userID = null): bool` | Updates a user's stored password hash. |
| `method` | `createUser(string $loginName, string $password, array $fieldList = []): int` | Registers a new user. |
| `method` | `updateUser(array $fieldList, ?int $userID = null): bool` | Modifies existing user profile fields. |
| `method` | `delUser(?int $userID = null): bool` | Deletes a user (and forcefully logs them out if it's the current user). |
| `method` | `createUserGroup(string $userGroupName, array $fieldList = []): int` | Creates a new user group. |
| `method` | `getUserGroupByID(int $userGroupID, bool $forceLoad = false, bool $checkExists = false): ?array` | Retrieves group data by ID. |
| `method` | `getUserGroupByName(string $userGroupName, bool $forceLoad = false): ?array` | Retrieves group data by name. |
| `method` | `updateUserGroup(array $fieldList, ?int $userGroupID = null): bool` | Modifies an existing user group. |
| `method` | `delUserGroup(?int $userGroupID = null): bool` | Deletes a user group. |
| `method` | `addUserToGroup(int $userID, int $userGroupID): bool` | Assigns a user to a group. |
| `method` | `delUserFromGroup(int $userID, ?int $userGroupID = null): bool` | Removes a user from a specific group (or all groups if null). |
| `method` | `getUsersInGroup(?int $userGroupID = null, bool $forceLoad = false): ?array` | Lists all user IDs belonging to a group. |
| `method` | `getGroupsByUser(int $userID, bool $forceLoad = false): ?array` | Lists all group IDs a user belongs to. |
| `method` | `getUserPermission(int $userID, string $item): ?array` | Fetches direct permissions assigned to a user for an item. |
| `method` | `setUserPermission(int $userID, string $item, string $permission, int $value): bool` | Assigns a direct permission level to a user for an item. |
| `method` | `delUserPermission(int $userID, string $item, ?string $permission = null): bool` | Removes a direct permission from a user. |
| `method` | `getGroupPermission(int $userGroupID, string $item, ?int $userID = null): ?array` | Fetches permissions assigned to a group for an item. |
| `method` | `setGroupPermission(int $userGroupID, string $item, string $permission, int $value): bool` | Assigns a permission level to a group for an item. |
| `method` | `delGroupPermission(int $userGroupID, string $item, ?string $permission = null): bool` | Removes a permission from a group. |
| `method` | `checkUserPermission(string $item, string $permission, string\|int $level = 0, ?int $userID = null): bool` | Verifies if a user possesses a permission level greater than `$level` (evaluating both user and group constraints). |
| `method` | `getUserPermissionValue(string $item, string $permission, ?int $userID = null): array` | Retrieves the exact permission values configured for a user across their assignments and groups. |

#### Inherited from traits (see [`Trait.md`](Trait.md))

| Trait | Inherited Members |
| :--- | :--- |
| `PropertyCtrl` | `__get(string $prop): mixed`<br>`__set(string $prop, mixed $value): void`<br>`massGetter(array $propList): mixed`<br>`massSetter(array $propList): array`<br>`getElemByPath(string $prop, string $path = ""): mixed`<br>`setElemByPath(string $prop, string $path, mixed $value): bool`<br>`isTrue(mixed $value, mixed $matchValue = null): bool` |
| `ErrorCtrl` | `throwException(string $message = "", int $code = 0, ?\Throwable $previous = null): void`<br>`$exceptionClass` (string) |

*Note: Access `$lastError` via `PropertyCtrl` (`$userManager->lastError`).*

### `Paheon\MeowBase2\UserCtrl\User`

| Type | Member | Description |
| ---- | ------ | ----------- |
| `const` | `USER_STATUS_ACTIVE` | Active status (0). |
| `const` | `USER_STATUS_LOGIN` | Logged in status (1). |
| `const` | `USER_STATUS_LOGOUT` | Logged out status (2). |
| `const` | `USER_STATUS_EXPIRED` | Expired status (3). |
| `const` | `USER_STATUS_DISABLED` | Disabled status (4). |
| `const` | `USER_STATUS_DELETED` | Deleted status (5). |
| `method` | `__construct(MeowBase $meow, CachedDBInterface $db, array $config = [])` | Initializes storage backend. |
| `method` | `getUserField(string $fieldName, ?string $default = null): string` | Retrieves configured DB field name mapping. |
| `method` | `reset(): void` | Managed by UserManager. |
| `method` | `getUserByID(int $userID, bool $forceLoad = false, bool $checkExists = false): ?array` | Retrieves raw user array by ID. |
| `method` | `getMultiUserByID(array $userID = [], bool $forceLoad = false): ?array` | Retrieves multiple users by an array of IDs. |
| `method` | `getUserByLoginName(string $loginName, bool $forceLoad = false): ?array` | Retrieves raw user array by login name. |
| `method` | `createUser(string $loginName, string $passwordHash, array $fieldList = []): int` | Inserts a new user record. |
| `method` | `updateUser(array $fieldList, ?int $userID = null): bool` | Updates an existing user record. |
| `method` | `delUser(?int $userID = null): bool` | Deletes a user record. |
| `method` | `updatePassword(string $passwordHash, ?int $userID = null): bool` | Patches just the password hash field. |
| `method` | `updateUserStatus(bool $login, int $lastActiveTime, ?string $sessionID = null, ?int $loginTime = null, ?int $userID = null): bool` | Patches login metadata. |

#### Inherited from traits (see [`Trait.md`](Trait.md))

| Trait | Inherited Members |
| :--- | :--- |
| `PropertyCtrl` | `__get(string $prop): mixed`<br>`__set(string $prop, mixed $value): void`<br>`massGetter(array $propList): mixed`<br>`massSetter(array $propList): array`<br>`getElemByPath(string $prop, string $path = ""): mixed`<br>`setElemByPath(string $prop, string $path, mixed $value): bool`<br>`isTrue(mixed $value, mixed $matchValue = null): bool` |
| `ErrorCtrl` | `throwException(string $message = "", int $code = 0, ?\Throwable $previous = null): void`<br>`$exceptionClass` (string) |

### `Paheon\MeowBase2\UserCtrl\UserGroup`

| Type | Member | Description |
| ---- | ------ | ----------- |
| `method` | `__construct(MeowBase $meow, CachedDBInterface $db, array $config = [], ?CachedDBInterface $linkDb = null)` | Initializes group and link storage backend. |
| `method` | `getUserGroupField(string $fieldName, ?string $default = null): string` | Retrieves group field mapping. |
| `method` | `getUserGroupLinkField(string $fieldName, ?string $default = null): string` | Retrieves link field mapping. |
| `method` | `getUserGroupByID(int $userGroupID, bool $forceLoad = false, bool $checkExists = false): ?array` | Retrieves a group record by ID. |
| `method` | `getUserGroupByName(string $userGroupName, bool $forceLoad = false): ?array` | Retrieves a group record by name. |
| `method` | `createUserGroup(string $userGroupName, array $fieldList = []): int` | Creates a new group. |
| `method` | `updateUserGroup(array $fieldList, ?int $userGroupID = null): bool` | Updates an existing group. |
| `method` | `delUserGroup(?int $userGroupID = null): bool` | Deletes a group and clears its user links. |
| `method` | `isUserInGroup(int $userID, int $userGroupID, bool $forceLoad = false): bool` | Checks if a link exists. |
| `method` | `getUsersInGroup(int $userGroupID, bool $forceLoad = false): ?array` | Returns user IDs assigned to a group. |
| `method` | `getGroupsByUser(int $userID, bool $forceLoad = false): ?array` | Returns group IDs a user belongs to. |
| `method` | `addUserToGroup(int $userID, int $userGroupID): bool` | Creates a user-group link. |
| `method` | `delUserFromGroup(int $userID, ?int $userGroupID = null): bool` | Removes a user-group link. |

#### Inherited from traits (see [`Trait.md`](Trait.md))

| Trait | Inherited Members |
| :--- | :--- |
| `PropertyCtrl` | `__get(string $prop): mixed`<br>`__set(string $prop, mixed $value): void`<br>`massGetter(array $propList): mixed`<br>`massSetter(array $propList): array`<br>`getElemByPath(string $prop, string $path = ""): mixed`<br>`setElemByPath(string $prop, string $path, mixed $value): bool`<br>`isTrue(mixed $value, mixed $matchValue = null): bool` |
| `ErrorCtrl` | `throwException(string $message = "", int $code = 0, ?\Throwable $previous = null): void`<br>`$exceptionClass` (string) |

### `Paheon\MeowBase2\UserCtrl\UserPerm`

| Type | Member | Description |
| ---- | ------ | ----------- |
| `method` | `__construct(MeowBase $meow, CachedDBInterface $db, array $config = [], ?CachedDBInterface $groupPermDb = null)` | Initializes permission storage backend. |
| `method` | `getUserPermField(string $fieldName, ?string $default = null): string` | Retrieves user permission field mapping. |
| `method` | `getUserGroupPermField(string $fieldName, ?string $default = null): string` | Retrieves group permission field mapping. |
| `method` | `reset(): void` | Managed by UserManager. |
| `method` | `getUserPerm(int $userID, string $item): ?array` | Retrieves raw user permissions for an item. |
| `method` | `setUserPerm(int $userID, string $item, string $permission, int $value): bool` | Inserts or updates a user permission. |
| `method` | `delUserPerm(int $userID, string $item, ?string $permission = null): bool` | Deletes a user permission. |
| `method` | `getGroupPerm(int $userGroupID, string $item): ?array` | Retrieves raw group permissions for an item. |
| `method` | `setGroupPerm(int $userGroupID, string $item, string $permission, int $value): bool` | Inserts or updates a group permission. |
| `method` | `delGroupPerm(int $userGroupID, string $item, ?string $permission = null): bool` | Deletes a group permission. |

#### Inherited from traits (see [`Trait.md`](Trait.md))

| Trait | Inherited Members |
| :--- | :--- |
| `PropertyCtrl` | `__get(string $prop): mixed`<br>`__set(string $prop, mixed $value): void`<br>`massGetter(array $propList): mixed`<br>`massSetter(array $propList): array`<br>`getElemByPath(string $prop, string $path = ""): mixed`<br>`setElemByPath(string $prop, string $path, mixed $value): bool`<br>`isTrue(mixed $value, mixed $matchValue = null): bool` |
| `ErrorCtrl` | `throwException(string $message = "", int $code = 0, ?\Throwable $previous = null): void`<br>`$exceptionClass` (string) |

## Config Reference

There is no dedicated configuration file for UserCtrl. Instead, configuration is passed via a `$config` array injected into the storage instances and `UserManager`.

Common config array keys utilized by the system (passed via dependency injection / caller context):

| Key | Type | Default | Purpose |
| :--- | :--- | :--- | :--- |
| `sessionVarName` | string | `meow_user` | Name of the session variable array used for storage. |
| `singleLogin` | bool | `true` | When true, logs out earlier active sessions across other devices. |
| `forceLogin` | bool | `false` | When true, skips checking if the user is already logged in locally. |
| `lifeTime` | int | `3600` | Login lifetime duration in seconds. |
| `password.type` | string | `encrypted` | Uses `UserManager::PASSWORD_ENCRYPTED` or `UserManager::PASSWORD_PLAIN`. |
| `userTable` | string | `users` | The DB table used for storing users. |
| `userGroupTable` | string | `users_groups` | The DB table used for storing groups. |
| `userGroupLinkTable` | string | `users_groups_link` | The DB table mapping users to groups. |
| `userPermTable` | string | `users_perm` | The DB table storing direct user permissions. |
| `userGroupPermTable`| string | `users_groups_perm`| The DB table storing group permissions. |
| `userFields` | array | *See defaults* | Optional overrides mapping model keys to SQL/CSV columns. |
| `userGroupFields` | array | *See defaults* | Optional overrides mapping model keys to SQL/CSV columns. |
| `userGroupLinkFields`| array | *See defaults* | Optional overrides mapping model keys to SQL/CSV columns. |
| `userPermFields` | array | *See defaults* | Optional overrides mapping model keys to SQL/CSV columns. |
| `userGroupPermFields`| array | *See defaults* | Optional overrides mapping model keys to SQL/CSV columns. |
