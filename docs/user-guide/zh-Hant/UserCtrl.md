# UserCtrl — 登入、權限與群組管理

[English](../en/UserCtrl.md)

## 設計理念 (Design Philosophy)

UserCtrl 負責管理使用者認證 (Authentication)、授權 (Authorization) 以及群組歸屬。儲存層與引擎無關：先設定好 [`DataSource`](DataSource.md)（通常是包著 SQL 或 CSV 的 `CachedDBSourceAdapter`），再建立 `User` / `UserGroup` / `UserPerm`，最後交給 `UserManager` 協調。權限檢查不區分該授與來自使用者或群組。

## 運作原理及應用場景 (How it works & when to use)

- **UserManager**: 您主要互動的介面。它負責管理 Session 狀態（支援 CLI 與 Web 環境）、處理登入、驗證密碼、執行權限檢查，並作為操作底層物件的 CRUD 代理。
- **Storage Layer (儲存層)**:
  - **User**: 處理使用者帳號、狀態與密碼雜湊。
  - **UserGroup**: 管理群組，以及連結使用者與群組的中介表 (junction table)。
  - **UserPerm**: 處理細粒度權限，涵蓋使用者層級與群組層級針對特定項目設定的權限值。
- **應用場景 (When to use)**: 當您的應用程式需要使用者認證、強制單一登入控制，或實施細緻的基於角色之存取控制 (RBAC) 時，即可引入此元件。

`User`、`UserGroup`、`UserPerm` 共用 `UserCtrlTrait`（日期轉換、CachedDB cache bypass、insert id 還原）。日常只需操作 `UserManager`。

## 生命週期概覽 (Lifecycle)

先設定 DataSource，再建立儲存物件，最後傳入 `UserManager`。

```text
DataSource（adapter + 可選 schema）
    → new User / UserGroup / UserPerm
        → new UserManager($meow, $user, $password, $group, $perm, $localConfig)
    │
    ├─ createUser / createUserGroup / addUserToGroup
    ├─ setUserPermission / setGroupPermission
    │
login($loginName, $password)
    → 驗證雜湊 → $_SESSION[$sessionVarName]
    → updateUserStatus(login)
    │
isLoggedIn() / continueLogin() / touchSession()
    │
checkUserPermission($item, $permission, $level)
    → 使用者權限 ∪ 群組權限；當 value > $level 時通過
    │
logout() → 清除 session → updateUserStatus(logout)
```

| 步驟 | 誰做 | 做什麼 |
|------|------|--------|
| 組裝 | 呼叫端 | 每個資料表一個 DataSource，再建立 `User` / `UserGroup` / `UserPerm`，最後 `UserManager` |
| 佈建 | `createUser` / `createUserGroup` / `addUserToGroup` | 帳號、群組、成員關係 |
| 授權資料 | `setUserPermission` / `setGroupPermission` | 直接與群組層級的 `(item, permission, value)` |
| 登入 | `login` | 驗證密碼 → session；可選 `singleLogin` 使舊工作階段失效 |
| Session | `isLoggedIn` / `continueLogin` / `touchSession` | 驗證／還原／延長存活時間 |
| 檢查 | `checkUserPermission` | 有效值**嚴格大於** `$level` 時為 true |
| 登出 | `logout` | 結束 session 並更新登出狀態。不會撤銷 API key 或 JWT。 |

預設值在 `meow-data/config/UserCtrl/000-UserCtrl.php`，對應 `Config::$data['UserCtrl']['system']`。建構子 `$localConfig` 會蓋上去（見 Config Reference）。

## API key、JWT 與 authenticate

`UserManager` 也可以接受 API key 或 HS256 JWT。把 `UserApiKey` 和 `UserJwt` 放在建構子最後兩個參數。網站允許的方法是 `auth.methods`（預設 `['session']`）。`auth.require` 預設 false：沒有憑證就略過；已啟用的方法若憑證不正確則回 401，不會改試下一種。

憑證順序：`Authorization: Bearer` 是 JWT，`X-Api-Key` 是 API key，否則是帶有 `login` 與 `userID` 的 session。提交的方法若不在允許清單中，回 401。

```php
$keys = new UserApiKey($meow, $keySource);
$jwt = new UserJwt($meow, $revokeSource, $secret); // secret 至少 32 位元組
$manager = new UserManager($meow, $user, null, null, null, [
    'auth' => ['methods' => ['session', 'apiKey', 'jwt'], 'require' => false],
], 'system', $keys, $jwt);

$token = $manager->issueApiKey($userID, 'ci'); // 明文只回傳一次；儲存的是前綴加上雜湊
$code = $manager->authenticate($request);      // SKIP 或 ROUTE_EXP_UNAUTHORIZED
```

| 憑證 | 儲存 | 成功時 |
|---|---|---|
| API key | 文字是 `mbk_`、8 字元前綴、`_`、再加 32 個隨機位元組的十六進位。資料列儲存 `password_hash(hash('sha256', $token))`。`ttl` 為 0 表示不過期。 | `resolveUserID()` 回傳該使用者。API 身分請讀 `resolveUserID()`，不要用 `isLoggedIn()`。 |
| JWT | 聲明為 `iss`、`sub`（使用者 ID 字串）、`iat`、`exp`、`jti`。預設 ttl 900、發行者 `meowbase`、演算法 HS256。撤銷時儲存 `jti`。 | 與 API key 相同。空的或短於 32 位元組的 secret 會拋出 `UserManager::ERR_JWT`（14）。 |
| Session | 既有的 `login()` session。 | 另外檢查 `loginLifeTime`；`singleLogin` 為 true 時也檢查 `sessionID`。失敗是 401，而且不會呼叫 `logout()`。 |

`authenticate()` 不呼叫 `updateUserStatus()`，也不改寫 `sessionID`。公開路徑（`auth.publicPaths`，完全相符，或以 `/` 結尾的前綴）會在檢查憑證前回傳 SKIP。`/login/` 能對上公開路徑 `/login`。

`Router::buildSecurityChain($manager)` 會註冊全站認證。路由級 `AuthMiddleware` 若自帶方法清單，就一定要有憑證，並與網站清單取交集。權限失敗維持 `ROUTE_EXP_PROHITBITED`（403）。

## 使用說明 (Usage)

```php
use Paheon\MeowBase2\CachedDB\CachedDBFactory;
use Paheon\MeowBase2\DataSource\Adapter\CachedDBSourceAdapter;
use Paheon\MeowBase2\DataSource\DataSource;
use Paheon\MeowBase2\UserCtrl\User;
use Paheon\MeowBase2\UserCtrl\UserGroup;
use Paheon\MeowBase2\UserCtrl\UserManager;
use Paheon\MeowBase2\UserCtrl\UserPerm;
use Paheon\MeowBase2\Tools\Password;

// 1. 準備 CachedDB（SQL 或 CSV），每個資料表包成 DataSource
// $db = CachedDBFactory::create(...);
$users = new DataSource($meow, new CachedDBSourceAdapter($db, 'users'));
$groups = new DataSource($meow, new CachedDBSourceAdapter($db, 'users_groups'));
$links = new DataSource($meow, new CachedDBSourceAdapter($db, 'users_groups_link'));
$perms = new DataSource($meow, new CachedDBSourceAdapter($db, 'users_perm'));
$groupPerms = new DataSource($meow, new CachedDBSourceAdapter($db, 'users_groups_perm'));

$user = new User($meow, $users);
$group = new UserGroup($meow, $groups, $links);
$perm = new UserPerm($meow, $perms, $groupPerms);

// 2. 密碼工具
$password = new Password(['algorithm' => 'sha256']);

// 3. UserManager — $localConfig 會蓋過 meow-data/config/UserCtrl
$localConfig = [
    'sessionVarName' => 'meow_userctrl',
    'singleLogin' => false,
    'passwordType' => UserManager::PASSWORD_ENCRYPTED,
];
$userManager = new UserManager($meow, $user, $password, $group, $perm, $localConfig);

// 4. 檢查使用者是否已登入
if (!$userManager->isLoggedIn()) {
    $userManager->login('demo_tester', 'Demo#UserCtrl2026');
}
```

## 應用例子 (Examples)

### 1. 建立帳號、群組成員與權限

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

### 2. 登入檢查

```php
if (!$userManager->isLoggedIn()) {
    if (!$userManager->login('demo_tester', 'Demo#UserCtrl2026')) {
        echo $userManager->lastError; // 例如找不到使用者／密碼錯誤
        return;
    }
}

echo 'Logged in as user #' . $userManager->resolveUserID();
$userManager->touchSession(); // 活動中延長存活時間
```

### 3. 權限檢查（使用者 ∪ 群組）

```php
// 要求 'articles' 上有效 'read' 值嚴格大於 1
if ($userManager->checkUserPermission('articles', 'read', 1)) {
    echo "Access granted.\n";
}

// 從群組繼承的 publish（值 7 > 0）
if ($userManager->checkUserPermission('articles', 'publish', 0)) {
    echo "Can publish.\n";
}

$values = $userManager->getUserPermissionValue('articles', 'read');
```

### 4. 群組成員查詢

```php
$groups = $userManager->getGroupsByUser($userID, true); // 群組 ID 列表
$members = $userManager->getUsersInGroup($groupID, true);

// 若直接持有 UserGroup：
// $userGroup->isUserInGroup($userID, $groupID);
```

### 5. Session 與登出

```php
// 若 config 設 singleLogin=true，新登入會使該使用者舊 Session 失效
if ($userManager->isLoggedIn()) {
    $userManager->logout();
}
```

## 常用 members（精簡）

- **UserManager**: `login()`, `logout()`, `isLoggedIn()`, `authenticate()`, `issueApiKey()`, `issueJwt()`, `checkUserPermission()`, `createUser()`, `addUserToGroup()`
- **User**: `getUserByID()`, `getUserByLoginName()`
- **UserGroup**: `getUserGroupByID()`, `getGroupsByUser()`
- **UserPerm**: `getUserPerm()`, `getGroupPerm()`

## Public API Reference

### `Paheon\MeowBase2\UserCtrl\UserManager`

| Type | Member | Description |
| ---- | ------ | ----------- |
| `const` | `PASSWORD_PLAIN` | 標示密碼以明文儲存 (`plain`)。 |
| `const` | `PASSWORD_ENCRYPTED` | 標示密碼會進行雜湊處理 (`encrypted`)。 |
| `const` | `LOGIN_LIFE_TIME` | 預設登入的有效存活時間 (秒) (3600)。 |
| `method` | `static resetSharedLocalSessions(): void` | 清除 UserCtrl demo/測試使用的 `$_SESSION` 鍵（`meow_user*` / `userctrl_*`）。 |
| `method` | `__construct(MeowBase $meow, User $userObj, ?Password $pwdObj = null, ?UserGroup $userGroupObj = null, ?UserPerm $userPermObj = null, array $localConfig = [], string $configName = 'system', ?UserApiKey $apiKey = null, ?UserJwt $jwt = null)` | 以已建構的儲存物件建立管理員。`$localConfig` 會蓋過 `Config::$data['UserCtrl'][$configName]`。兩個憑證儲存是最後的可選參數。 |
| `method` | `authenticate(Request $request, ?array $methods = null, ?bool $require = null): int` | 回傳 `ROUTE_EXP_SKIP` 或 `ROUTE_EXP_UNAUTHORIZED`。不會開始或結束瀏覽器 session。 |
| `method` | `issueApiKey(int $userID, string $name = ''): string` | 明文 API key 只回傳一次。沒有傳入 `UserApiKey` 時拋出 `ERR_API_KEY`（13）。 |
| `method` | `revokeApiKey(string $token): bool` | SHA-256 摘要相符才撤銷。錯誤密鑰回傳 false。 |
| `method` | `issueJwt(int $userID): string` | 回傳 HS256 JWT。沒有傳入 `UserJwt` 時拋出 `ERR_JWT`（14）。 |
| `method` | `revokeJwt(string $token): bool` | 儲存令牌的 `jti`。無法解碼時回傳 false。 |
| `method` | `login(string $loginName, string $password, ?bool $forceLogin = null): bool` | 驗證使用者並啟動 Session 登入。 |
| `method` | `logout(): void` | 終止使用者 Session 並更新其登出狀態。 |
| `method` | `continueLogin(): bool` | 驗證並恢復現有 Session。 |
| `method` | `isLoggedIn(bool $forceLogout = true): bool` | 檢查當前 Session 是否處於活躍及有效狀態。 |
| `method` | `resolveUserID(?int $userID = null): ?int` | 回傳傳入的 ID。API key 或 JWT 成功後，會在 `isLoggedIn()` 之前回傳該使用者。Session 使用者仍走 `isLoggedIn()`。 |
| `method` | `touchSession(?int $currTime = null): bool` | 延長當前 Session 的有效存活時間。 |
| `method` | `getSessionID(): ?string` | 獲取當前 Session 的 ID。 |
| `method` | `changePassword(?string $newPassword = null, ?string $oldPassword = null): string\|false` | 變更當前使用者的密碼。 |
| `method` | `checkPassword(string $password, string $hash): bool` | 驗證明文密碼是否與資料庫雜湊相符。 |
| `method` | `getPasswordHash(string $password): string` | 利用注入的 `Password` 物件產生密碼雜湊。 |
| `method` | `genPassword(): string` | 產生符合安全性要求的隨機密碼。 |
| `method` | `getUserByID(int $userID, bool $forceLoad = false, bool $checkExists = false): ?array` | 依 ID 讀取使用者資料。 |
| `method` | `getUserByLoginName(string $loginName, bool $forceLoad = false): ?array` | 依登入名稱讀取使用者資料。 |
| `method` | `updateUserStatus(bool $login, int $lastActiveTime, ?string $sessionID = null, ?int $loginTime = null, ?int $userID = null): bool` | 更新資料庫中的登入狀態與時間戳記。 |
| `method` | `updatePassword(string $passwordHash, ?int $userID = null): bool` | 專用以更新使用者密碼欄位。 |
| `method` | `createUser(string $loginName, string $password, array $fieldList = []): int` | 建立新使用者。 |
| `method` | `updateUser(array $fieldList, ?int $userID = null): bool` | 編輯現有使用者欄位。 |
| `method` | `delUser(?int $userID = null): bool` | 刪除使用者（若欲刪除的是當前使用者將會強制登出）。 |
| `method` | `createUserGroup(string $userGroupName, array $fieldList = []): int` | 建立新的使用者群組。 |
| `method` | `getUserGroupByID(int $userGroupID, bool $forceLoad = false, bool $checkExists = false): ?array` | 依 ID 讀取群組資料。 |
| `method` | `getUserGroupByName(string $userGroupName, bool $forceLoad = false): ?array` | 依名稱讀取群組資料。 |
| `method` | `updateUserGroup(array $fieldList, ?int $userGroupID = null): bool` | 編輯現有群組欄位。 |
| `method` | `delUserGroup(?int $userGroupID = null): bool` | 刪除指定群組。 |
| `method` | `addUserToGroup(int $userID, int $userGroupID): bool` | 將使用者分派至群組。 |
| `method` | `delUserFromGroup(int $userID, ?int $userGroupID = null): bool` | 將使用者自指定群組（或所有群組）中移除。 |
| `method` | `getUsersInGroup(?int $userGroupID = null, bool $forceLoad = false): ?array` | 條列屬於某群組的所有使用者 ID。 |
| `method` | `getGroupsByUser(int $userID, bool $forceLoad = false): ?array` | 條列某使用者所屬的所有群組 ID。 |
| `method` | `getUserPermission(int $userID, string $item): ?array` | 擷取特定項目下指派給使用者的所有權限。 |
| `method` | `setUserPermission(int $userID, string $item, string $permission, int $value): bool` | 分派特定項目的權限層級給使用者。 |
| `method` | `delUserPermission(int $userID, string $item, ?string $permission = null): bool` | 移除使用者的直接權限。 |
| `method` | `getGroupPermission(int $userGroupID, string $item, ?int $userID = null): ?array` | 擷取分派給群組的特定項目權限。 |
| `method` | `setGroupPermission(int $userGroupID, string $item, string $permission, int $value): bool` | 分派特定項目的權限層級給群組。 |
| `method` | `delGroupPermission(int $userGroupID, string $item, ?string $permission = null): bool` | 移除群組的權限。 |
| `method` | `checkUserPermission(string $item, string $permission, string\|int $level = 0, ?int $userID = null): bool` | 驗證使用者是否具備大於 `$level` 值的權限（同時評估使用者與其所屬群組）。 |
| `method` | `getUserPermissionValue(string $item, string $permission, ?int $userID = null): array` | 取得使用者從各指派來源與群組所得出的所有對應權限值。 |

#### 繼承自 traits (參考 [`Trait.md`](Trait.md))

| Trait | Inherited Members |
| :--- | :--- |
| `PropertyCtrl` | `__get(string $prop): mixed`<br>`__set(string $prop, mixed $value): void`<br>`massGetter(array $propList): mixed`<br>`massSetter(array $propList): array`<br>`getElemByPath(string $prop, string $path = ""): mixed`<br>`setElemByPath(string $prop, string $path, mixed $value): bool`<br>`isTrue(mixed $value, mixed $matchValue = null): bool` |
| `ErrorCtrl` | `throwException(string $message = "", int $code = 0, ?\Throwable $previous = null): void`<br>`$exceptionClass` (string) |

*備註: 可透過 `PropertyCtrl` 讀取 `$lastError` (例如 `$userManager->lastError`)。*

### `Paheon\MeowBase2\UserCtrl\User`

| Type | Member | Description |
| ---- | ------ | ----------- |
| `const` | `USER_STATUS_ACTIVE` | Active 狀態 (0)。 |
| `const` | `USER_STATUS_LOGIN` | 登入狀態 (1)。 |
| `const` | `USER_STATUS_LOGOUT` | 登出狀態 (2)。 |
| `const` | `USER_STATUS_EXPIRED` | 逾期狀態 (3)。 |
| `const` | `USER_STATUS_DISABLED` | 停用狀態 (4)。 |
| `const` | `USER_STATUS_DELETED` | 刪除狀態 (5)。 |
| `method` | `__construct(MeowBase $meow, DataSource $dataSource, array $localConfig = [], string $configName = 'system')` | 綁定已設定好的 DataSource；schema 由類別預設、`UserCtrl.{configName}.user` 與 `$localConfig` 合併。 |
| `method` | `getUserField(string $fieldName, ?string $default = null): string` | 讀取 DB 對應欄位設定。 |
| `method` | `reset(): void` | 內部狀態重設，主要受 UserManager 控制。 |
| `method` | `getUserByID(int $userID, bool $forceLoad = false, bool $checkExists = false): ?array` | 依 ID 讀取原始陣列資料。 |
| `method` | `getMultiUserByID(array $userID = [], bool $forceLoad = false): ?array` | 透過 ID 陣列一次讀取多筆使用者資料。 |
| `method` | `getUserByLoginName(string $loginName, bool $forceLoad = false): ?array` | 依登入名稱讀取原始陣列資料。 |
| `method` | `createUser(string $loginName, string $passwordHash, array $fieldList = []): int` | 寫入新的使用者資料紀錄。 |
| `method` | `updateUser(array $fieldList, ?int $userID = null): bool` | 編輯現有資料。 |
| `method` | `delUser(?int $userID = null): bool` | 刪除使用者。 |
| `method` | `updatePassword(string $passwordHash, ?int $userID = null): bool` | 專用修補密碼雜湊。 |
| `method` | `updateUserStatus(bool $login, int $lastActiveTime, ?string $sessionID = null, ?int $loginTime = null, ?int $userID = null): bool` | 修補登入中繼資料與狀態。 |

#### 繼承自 traits (參考 [`Trait.md`](Trait.md))

| Trait | Inherited Members |
| :--- | :--- |
| `PropertyCtrl` | `__get(string $prop): mixed`<br>`__set(string $prop, mixed $value): void`<br>`massGetter(array $propList): mixed`<br>`massSetter(array $propList): array`<br>`getElemByPath(string $prop, string $path = ""): mixed`<br>`setElemByPath(string $prop, string $path, mixed $value): bool`<br>`isTrue(mixed $value, mixed $matchValue = null): bool` |
| `ErrorCtrl` | `throwException(string $message = "", int $code = 0, ?\Throwable $previous = null): void`<br>`$exceptionClass` (string) |

### `Paheon\MeowBase2\UserCtrl\UserGroup`

| Type | Member | Description |
| ---- | ------ | ----------- |
| `method` | `__construct(MeowBase $meow, DataSource $groups, DataSource $groupLinks, array $localConfig = [], string $configName = 'system')` | 綁定群組與關聯 DataSource。 |
| `method` | `getUserGroupField(string $fieldName, ?string $default = null): string` | 讀取群組 DB 對應欄位設定。 |
| `method` | `getUserGroupLinkField(string $fieldName, ?string $default = null): string` | 讀取中介關聯 DB 對應欄位設定。 |
| `method` | `getUserGroupByID(int $userGroupID, bool $forceLoad = false, bool $checkExists = false): ?array` | 讀取群組資料紀錄。 |
| `method` | `getUserGroupByName(string $userGroupName, bool $forceLoad = false): ?array` | 依名稱讀取群組。 |
| `method` | `createUserGroup(string $userGroupName, array $fieldList = []): int` | 建立新群組。 |
| `method` | `updateUserGroup(array $fieldList, ?int $userGroupID = null): bool` | 更新現有群組。 |
| `method` | `delUserGroup(?int $userGroupID = null): bool` | 刪除群組，並清除相關的使用者連結。 |
| `method` | `isUserInGroup(int $userID, int $userGroupID, bool $forceLoad = false): bool` | 檢查群組關聯是否存在。 |
| `method` | `getUsersInGroup(int $userGroupID, bool $forceLoad = false): ?array` | 回傳屬於指定群組的所有使用者 ID。 |
| `method` | `getGroupsByUser(int $userID, bool $forceLoad = false): ?array` | 回傳該使用者所加入的所有群組 ID。 |
| `method` | `addUserToGroup(int $userID, int $userGroupID): bool` | 新增使用者與群組之間的連結。 |
| `method` | `delUserFromGroup(int $userID, ?int $userGroupID = null): bool` | 刪除使用者與群組之間的連結。 |

#### 繼承自 traits (參考 [`Trait.md`](Trait.md))

| Trait | Inherited Members |
| :--- | :--- |
| `PropertyCtrl` | `__get(string $prop): mixed`<br>`__set(string $prop, mixed $value): void`<br>`massGetter(array $propList): mixed`<br>`massSetter(array $propList): array`<br>`getElemByPath(string $prop, string $path = ""): mixed`<br>`setElemByPath(string $prop, string $path, mixed $value): bool`<br>`isTrue(mixed $value, mixed $matchValue = null): bool` |
| `ErrorCtrl` | `throwException(string $message = "", int $code = 0, ?\Throwable $previous = null): void`<br>`$exceptionClass` (string) |

### `Paheon\MeowBase2\UserCtrl\UserPerm`

| Type | Member | Description |
| ---- | ------ | ----------- |
| `method` | `__construct(MeowBase $meow, DataSource $userPerms, DataSource $groupPerms, array $localConfig = [], string $configName = 'system')` | 綁定使用者權限與群組權限 DataSource。 |
| `method` | `getUserPermField(string $fieldName, ?string $default = null): string` | 讀取使用者權限欄位對應。 |
| `method` | `getUserGroupPermField(string $fieldName, ?string $default = null): string` | 讀取群組權限欄位對應。 |
| `method` | `reset(): void` | 內部狀態重設。 |
| `method` | `getUserPerm(int $userID, string $item): ?array` | 擷取該項目之原始使用者權限陣列。 |
| `method` | `setUserPerm(int $userID, string $item, string $permission, int $value): bool` | 新增或覆寫某個使用者權限。 |
| `method` | `delUserPerm(int $userID, string $item, ?string $permission = null): bool` | 刪除特定使用者權限。 |
| `method` | `getGroupPerm(int $userGroupID, string $item): ?array` | 擷取該項目之原始群組權限陣列。 |
| `method` | `setGroupPerm(int $userGroupID, string $item, string $permission, int $value): bool` | 新增或覆寫某個群組權限。 |
| `method` | `delGroupPerm(int $userGroupID, string $item, ?string $permission = null): bool` | 刪除特定群組權限。 |

#### 繼承自 traits (參考 [`Trait.md`](Trait.md))

| Trait | Inherited Members |
| :--- | :--- |
| `PropertyCtrl` | `__get(string $prop): mixed`<br>`__set(string $prop, mixed $value): void`<br>`massGetter(array $propList): mixed`<br>`massSetter(array $propList): array`<br>`getElemByPath(string $prop, string $path = ""): mixed`<br>`setElemByPath(string $prop, string $path, mixed $value): bool`<br>`isTrue(mixed $value, mixed $matchValue = null): bool` |
| `ErrorCtrl` | `throwException(string $message = "", int $code = 0, ?\Throwable $previous = null): void`<br>`$exceptionClass` (string) |

## Config Reference

設定檔：`meow-data/config/UserCtrl/000-UserCtrl.php`，合併進 `Config::$data['UserCtrl']`。預設 profile 為 `system`。`UserManager` 建構子的 `$localConfig` 會蓋過該 profile。`User` / `UserGroup` / `UserPerm` 分別讀取 `user` / `userGroup` / `userGroupLink` / `userPerm` / `userGroupPerm` 的 schema。

日期 `transform` 閉包**不能**寫在設定檔（設定會 serialize）。`UserCtrlTrait` 在綁定 DataSource 時會自行加上 inbound unix-time 轉換。

| Key | Type | Default | Purpose |
| :--- | :--- | :--- | :--- |
| `sessionVarName` | string | `meow_user` | 用來存放登入狀態的 `$_SESSION` 鍵。 |
| `singleLogin` | bool | `true` | 為 true 時，新登入會讓該使用者的舊 session 失效。 |
| `forceLogin` | bool | `false` | 為 true 時略過「本地已登入」短路。 |
| `lifeTime` | int | `3600` | 登入存活秒數。 |
| `passwordType` | string | `encrypted` | `UserManager::PASSWORD_ENCRYPTED` 或 `PASSWORD_PLAIN`（仍接受 `password.type`）。 |
| `enableLog` | bool | `true` | 登入／登出 SysLog（絕不記錄密碼）。 |
| `cliSessionID` | string | *(見檔案)* | CLI 尚未啟動 PHP session 時使用。 |
| `user.table` | string | `users` | 說明用表名；實際表名在建立 DataSource 時綁到 adapter。 |
| `user.schema` | array | *見檔案* | DataSource schema（應用欄位 → `source` / `type` / `required` / `readonly`）。 |
| `userGroup.table` / `userGroup.schema` | | `users_groups` | 群組資源。 |
| `userGroupLink.table` / `userGroupLink.schema` | | `users_groups_link` | 使用者–群組關聯。 |
| `userPerm.table` / `userPerm.schema` | | `users_perm` | 使用者直接權限。 |
| `userGroupPerm.table` / `userGroupPerm.schema` | | `users_groups_perm` | 群組權限。 |
| `userApiKey.table` / `userApiKey.schema` | | `user_api_key` | API key 的 prefix、雜湊、到期與撤銷。 |
| `userJwtRevoke.table` / `userJwtRevoke.schema` | | `user_jwt_revoke` | 已撤銷的 JWT `jti`。 |
| `auth.methods` | list | `['session']` | 啟用的認證方法。路由上的清單會和這個取交集。 |
| `auth.require` | bool | `false` | `false`：沒有憑證就略過。已啟用方法的錯誤憑證是 401。 |
| `auth.publicPaths` | list | `[]` | 精確路徑；項目以 `/` 結尾則是前綴。在方法與 `require` 之前檢查。 |
| `auth.jwt.secret` / `ttl` / `issuer` | | `''` / `900` / `meowbase` | HS256 密鑰至少 32 bytes。`ttl` 單位是秒。 |
| `auth.apiKey.ttl` / `prefixLength` | | `0` / `8` | `ttl` 為 0 表示撤銷前不過期。 |
