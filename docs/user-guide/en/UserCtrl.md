# UserCtrl — Login, permissions and groups

[正體中文](../zh-Hant/UserCtrl.md)

## Design Philosophy

UserCtrl manages user authentication, authorization, and group memberships. Storage is engine-agnostic: each `User` / `UserGroup` / `UserPerm` object is constructed with already-configured [`DataSource`](DataSource.md) instances (typically `CachedDBSourceAdapter` over SQL or CSV). `UserManager` is the orchestrator over those objects, so permission checks do not care whether a grant came from the user or a group.

## How it works & when to use

- **UserManager**: The main interface you will interact with. It manages session state (with support for both CLI and Web environments), handles logins, checks passwords, issues permission checks, and manages CRUD proxies to the underlying objects.
- **Storage Layer**:
  - **User**: Handles user accounts, statuses, and password hashes.
  - **UserGroup**: Manages groups and the junction table linking users to groups.
  - **UserPerm**: Handles fine-grained permissions for specific items at both the user level and group level.
- **When to use**: Use this component whenever your application needs authentication, single-login enforcement, or fine-grained role-based access control (RBAC).

`User`, `UserGroup`, and `UserPerm` share `UserCtrlTrait` (date transforms, CachedDB cache-bypass, insert id recovery). Application code normally talks only to `UserManager`.

## Lifecycle

Configure DataSources first, construct storage objects, then pass them into `UserManager`.

```text
DataSource (adapter + optional schema)
    → new User / UserGroup / UserPerm
        → new UserManager($meow, $user, $password, $group, $perm, $localConfig)
    │
    ├─ createUser / createUserGroup / addUserToGroup
    ├─ setUserPermission / setGroupPermission
    │
login($loginName, $password)
    → verify hash → $_SESSION[$sessionVarName]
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
| Wire | Caller | Build one DataSource per table, then `User` / `UserGroup` / `UserPerm`, then `UserManager` |
| Provision | `createUser` / `createUserGroup` / `addUserToGroup` | Accounts, groups, membership |
| Authorize data | `setUserPermission` / `setGroupPermission` | Direct and group-level `(item, permission, value)` |
| Login | `login` | Password check → session; optional `singleLogin` invalidates older sessions |
| Session | `isLoggedIn` / `continueLogin` / `touchSession` | Validate / restore / extend lifetime |
| Check | `checkUserPermission` | True when effective value is **strictly greater than** `$level` |
| Logout | `logout` | End session and patch logout status. Does not revoke API keys or JWTs. |

Defaults live in `meow-data/config/UserCtrl/000-UserCtrl.php` under `Config::$data['UserCtrl']['system']`. Constructor `$localConfig` merges on top (see Config Reference).

## API key, JWT, and authenticate

`UserManager` can also accept an API key or an HS256 JWT. Pass `UserApiKey` and `UserJwt` as the last two constructor arguments. The site method list is `auth.methods` (default `['session']`). `auth.require` defaults to false: no credential skips, and a bad credential for an enabled method is 401 with no fall-through.

Credential order: `Authorization: Bearer` is a JWT, `X-Api-Key` is an API key, otherwise a session with `login` and `userID`. A presented method that is not in the allowed list is 401.

```php
$keys = new UserApiKey($meow, $keySource);
$jwt = new UserJwt($meow, $revokeSource, $secret); // secret must be at least 32 bytes
$manager = new UserManager($meow, $user, null, null, null, [
    'auth' => ['methods' => ['session', 'apiKey', 'jwt'], 'require' => false],
], 'system', $keys, $jwt);

$token = $manager->issueApiKey($userID, 'ci'); // plaintext once; store is a prefix plus a hash
$code = $manager->authenticate($request);      // SKIP or ROUTE_EXP_UNAUTHORIZED
```

| Credential | Storage | Success |
|---|---|---|
| API key | Token text is `mbk_`, an 8-character prefix, `_`, and 32 random bytes as hex. The row stores `password_hash()` of `hash('sha256', $token)`. `ttl` 0 does not expire. | `resolveUserID()` returns that user. Read the API identity from `resolveUserID()`, not from `isLoggedIn()`. |
| JWT | Claims `iss`, `sub` (user id string), `iat`, `exp`, `jti`. Default ttl 900, issuer `meowbase`, algorithm HS256. Revoke stores `jti`. | Same as an API key. An empty or short secret throws `UserManager::ERR_JWT` (14). |
| Session | Existing `login()` session. | Also checks `loginLifeTime` and, when `singleLogin` is true, `sessionID`. Failure is 401 and does not call `logout()`. |

`authenticate()` does not call `updateUserStatus()` and does not rewrite `sessionID`. A public path (`auth.publicPaths`, exact, or a prefix when the entry ends with `/`) returns SKIP before credentials. `/login/` matches public `/login`.

`Router::buildSecurityChain($manager)` registers the site-wide auth hop. A route-level `AuthMiddleware` with its own method list requires a credential and intersects that list with the site list. Permission failure stays `ROUTE_EXP_PROHITBITED` (403).

## Usage

```php
use Paheon\MeowBase2\CachedDB\CachedDBFactory;
use Paheon\MeowBase2\DataSource\Adapter\CachedDBSourceAdapter;
use Paheon\MeowBase2\DataSource\DataSource;
use Paheon\MeowBase2\UserCtrl\User;
use Paheon\MeowBase2\UserCtrl\UserGroup;
use Paheon\MeowBase2\UserCtrl\UserManager;
use Paheon\MeowBase2\UserCtrl\UserPerm;
use Paheon\MeowBase2\Tools\Password;

// 1. Prepare CachedDB (SQL or CSV) and wrap each table as a DataSource
// $db = CachedDBFactory::create(...);
$users = new DataSource($meow, new CachedDBSourceAdapter($db, 'users'));
$groups = new DataSource($meow, new CachedDBSourceAdapter($db, 'users_groups'));
$links = new DataSource($meow, new CachedDBSourceAdapter($db, 'users_groups_link'));
$perms = new DataSource($meow, new CachedDBSourceAdapter($db, 'users_perm'));
$groupPerms = new DataSource($meow, new CachedDBSourceAdapter($db, 'users_groups_perm'));

$user = new User($meow, $users);
$group = new UserGroup($meow, $groups, $links);
$perm = new UserPerm($meow, $perms, $groupPerms);

// 2. Password hasher
$password = new Password(['algorithm' => 'sha256']);

// 3. UserManager — localConfig overlays meow-data/config/UserCtrl
$localConfig = [
    'sessionVarName' => 'meow_userctrl',
    'singleLogin' => false,
    'passwordType' => UserManager::PASSWORD_ENCRYPTED,
];
$userManager = new UserManager($meow, $user, $password, $group, $perm, $localConfig);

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

- **UserManager**: `login()`, `logout()`, `isLoggedIn()`, `authenticate()`, `issueApiKey()`, `issueJwt()`, `checkUserPermission()`, `createUser()`, `addUserToGroup()`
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
| `method` | `static resetSharedLocalSessions(): void` | Clears `$_SESSION` keys used by UserCtrl demos/tests (`meow_user*` / `userctrl_*`). |
| `method` | `__construct(MeowBase $meow, User $userObj, ?Password $pwdObj = null, ?UserGroup $userGroupObj = null, ?UserPerm $userPermObj = null, array $localConfig = [], string $configName = 'system', ?UserApiKey $apiKey = null, ?UserJwt $jwt = null)` | Builds the manager from pre-constructed storage objects. `$localConfig` merges over `Config::$data['UserCtrl'][$configName]`. The two credential stores are optional and last. |
| `method` | `authenticate(Request $request, ?array $methods = null, ?bool $require = null): int` | Returns `ROUTE_EXP_SKIP` or `ROUTE_EXP_UNAUTHORIZED`. Does not start or end a browser session. |
| `method` | `issueApiKey(int $userID, string $name = ''): string` | Returns the plaintext API key once. Throws `ERR_API_KEY` (13) when no `UserApiKey` was passed. |
| `method` | `revokeApiKey(string $token): bool` | Revokes the key after the SHA-256 digest matches. A wrong secret returns false. |
| `method` | `issueJwt(int $userID): string` | Returns an HS256 JWT. Throws `ERR_JWT` (14) when no `UserJwt` was passed. |
| `method` | `revokeJwt(string $token): bool` | Stores the token's `jti`. A token that does not decode returns false. |
| `method` | `login(string $loginName, string $password, ?bool $forceLogin = null): bool` | Authenticates a user and starts a session. |
| `method` | `logout(): void` | Terminates the user's session and updates their status. |
| `method` | `continueLogin(): bool` | Validates and restores an existing session. |
| `method` | `isLoggedIn(bool $forceLogout = true): bool` | Checks if the current session is active and valid. |
| `method` | `resolveUserID(?int $userID = null): ?int` | Returns the provided ID. After an API key or JWT success, returns that user before `isLoggedIn()`. A session user still goes through `isLoggedIn()`. |
| `method` | `touchSession(?int $currTime = null): bool` | Extends the active session's lifetime. |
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
| `method` | `__construct(MeowBase $meow, DataSource $dataSource, array $localConfig = [], string $configName = 'system')` | Binds a pre-configured DataSource; merges schema from class defaults, `UserCtrl.{configName}.user`, and `$localConfig`. |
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
| `method` | `__construct(MeowBase $meow, DataSource $groups, DataSource $groupLinks, array $localConfig = [], string $configName = 'system')` | Binds group and link DataSources. |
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
| `method` | `__construct(MeowBase $meow, DataSource $userPerms, DataSource $groupPerms, array $localConfig = [], string $configName = 'system')` | Binds user-permission and group-permission DataSources. |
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

File: `meow-data/config/UserCtrl/000-UserCtrl.php`, merged into `Config::$data['UserCtrl']`. The default profile key is `system`. `UserManager` constructor `$localConfig` is merged on top of that profile. `User` / `UserGroup` / `UserPerm` read the matching `user` / `userGroup` / `userGroupLink` / `userPerm` / `userGroupPerm` sections for schema.

Date `transform` closures are **not** stored in the config file (it is serialized). `UserCtrlTrait` attaches inbound unix-time transforms when binding a DataSource.

| Key | Type | Default | Purpose |
| :--- | :--- | :--- | :--- |
| `sessionVarName` | string | `meow_user` | `$_SESSION` key used for login state. |
| `singleLogin` | bool | `true` | When true, a new login invalidates older sessions for that user. |
| `forceLogin` | bool | `false` | When true, skips the local already-logged-in short-circuit. |
| `lifeTime` | int | `3600` | Login lifetime in seconds. |
| `passwordType` | string | `encrypted` | `UserManager::PASSWORD_ENCRYPTED` or `PASSWORD_PLAIN`. (`password.type` is still accepted.) |
| `enableLog` | bool | `true` | Login/logout SysLog lines (passwords are never logged). |
| `cliSessionID` | string | *(see file)* | Used if PHP session is not already started in CLI. |
| `user.table` | string | `users` | Documented table name; the CachedDB adapter is bound to the real table when you construct DataSource. |
| `user.schema` | array | *See file* | DataSource schema (app field → `source` / `type` / `required` / `readonly`). |
| `userGroup.table` / `userGroup.schema` | | `users_groups` | Group resource. |
| `userGroupLink.table` / `userGroupLink.schema` | | `users_groups_link` | User–group link resource. |
| `userPerm.table` / `userPerm.schema` | | `users_perm` | Direct user permissions. |
| `userGroupPerm.table` / `userGroupPerm.schema` | | `users_groups_perm` | Group permissions. |
| `userApiKey.table` / `userApiKey.schema` | | `user_api_key` | API key prefix, hash, expiry, and revoked flag. |
| `userJwtRevoke.table` / `userJwtRevoke.schema` | | `user_jwt_revoke` | Revoked JWT `jti` values. |
| `auth.methods` | list | `['session']` | Enabled credential methods. A route list is intersected with this. |
| `auth.require` | bool | `false` | `false`: no credential skips auth. A bad credential for an enabled method is 401. |
| `auth.publicPaths` | list | `[]` | Exact path, or a prefix when the entry ends with `/`. Checked before methods and `require`. |
| `auth.jwt.secret` / `ttl` / `issuer` | | `''` / `900` / `meowbase` | HS256 secret must be at least 32 bytes. `ttl` is seconds. |
| `auth.apiKey.ttl` / `prefixLength` | | `0` / `8` | `ttl` 0 means no expiry until revoked. |
