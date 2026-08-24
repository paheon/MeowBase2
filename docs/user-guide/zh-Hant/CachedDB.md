# CachedDB — 緩存資料庫層

[English](../en/CachedDB.md)

## 設計理念 (Design Philosophy)

`CachedDB` 元件提供了一個統一且支援快取的資料庫存取層，同時支援 SQL 資料庫（透過 Medoo）與純 CSV 檔案（透過 [CsvDB](CsvDB.md)）。它將底層儲存機制抽象化，讓應用程式能在輕量級的 CSV 後端與強大的 SQL 引擎間切換，而不需修改資料存取程式碼。它與 [Cache](Cache.md) 元件原生整合，能自動快取查詢結果，並在資料異動（如 insert、update、delete）時自動讓快取失效。

## 運作原理及應用場景 (How it works & when to use)

`CachedDB` 實作了 `CachedDBInterface`，並提供兩種主要引擎：`CachedDBSQL`（封裝 Medoo）以及 `CachedDBCSV`（封裝 `CsvDB`）。

當執行讀取操作（`select()`、`get()`、`has()`、`count()` 等）時，系統會根據查詢參數產生一個確定的快取鍵值 (cache key)。如果 `enableCache` 設為 true 且命中快取，系統會立即回傳快取的資料。如果未命中，則會向底層引擎進行查詢，快取該結果，並用資料表名稱 (table name) 為快取加上標籤 (tag)。

當執行異動操作（`insert()`、`update()`、`delete()`、`replace()` 等）且 `$autoClear = true` 時，系統會自動讓所有帶有該異動資料表名稱標籤的快取項目失效。

**應用場景：**
- 當你需要一套能同時適用於 SQL 資料庫和 CSV 檔案的統一查詢語法（類似 Medoo 的風格）。
- 想要透過自動快取資料庫查詢來大幅提升讀取效能時。
- 希望在資料異動時能不費力地自動清除相關快取時。
- 作為 model 或 controller 主要的資料庫互動層。

*注意：兩種實作皆使用了 `PropertyCtrl` trait，用以防止動態建立屬性。*

## 生命週期概覽 (Lifecycle)

讀取採 **cache-aside**；寫入在 `$autoClear = true` 時依資料表標籤失效快取。

```text
CachedDBFactory::create / createFromConfig / Container
        │
        ▼
CachedDBSQL  或  CachedDBCSV   (+ Cache + SysLog)
        │
        ├─ 讀取  (select / get / has / count / …)
        │     1. 依查詢參數產生確定快取鍵
        │     2. 若 enableCache 且命中 → 直接回傳
        │     3. 否則查詢引擎 → 寫入 Cache（含資料表標籤）→ 回傳
        │
        └─ 寫入 (insert / update / delete / replace / drop，autoClear)
              1. 異動底層引擎
              2. delTableCache(table) / 依標籤失效
```

| 步驟 | 誰做 | 做什麼 |
|------|------|--------|
| 建立 | `CachedDBFactory` / DI | 選擇 `ENGINE_SQL` 或 `ENGINE_CSV`；注入 `Cache` + `SysLog` |
| 讀取未命中 | `CachedDB*` | 查詢 Medoo / CsvDB；寫入快取並以資料表名標籤 |
| 讀取命中 | `Cache` | 回傳快取內容，不打資料庫 |
| 寫入 | `CachedDB*` | 異動儲存；`$autoClear=true` 時清除該表標籤快取 |
| 手動清除 | 應用程式 | `delTableCache($table)`、`delTagCache($tag)`、`delQueryCache()` |

可用 `$db->enableCache = false` 做冷查詢比較（見 `demo.php` CachedDB）。設定檔位於 `meowbase-data/config/CachedDB/`。

## 使用說明 (Usage)

```php
use Paheon\MeowBase2\CachedDB\CachedDBInterface;
use Paheon\MeowBase2\CachedDB\CachedDBFactory;

// 方法 1：透過 DI Container（建議 — 需 Factory 形狀的 Config）
$db = $container->get(CachedDBInterface::class);

// 方法 2：透過 Factory 手動建立（demo.php 風格）
$db = CachedDBFactory::create([
    'engine' => CachedDBFactory::ENGINE_SQL,
    'sql' => [
        'type' => 'mysql',
        'database' => 'mydb',
        'server' => 'localhost',
        'username' => 'user',
        'password' => 'pass'
    ]
], $cache, $log);
```

## 應用例子 (Examples)

### 1. 從隨附 `localDB` 區塊建立 CSV 引擎

```php
$local = $config->getConfigByPath('CachedDB/localDB');
$db = CachedDBFactory::create([
    'engine' => CachedDBFactory::ENGINE_CSV,
    'enableCache' => true,
    'csv' => [
        'path' => $local['path'] . '/users.csv',
    ],
], $cache, $log);

// CSV 使用明確的 join=null 風格
$user = $db->get('users', null, '*', ['id' => 123]);
$rows = $db->select('users', null, ['id', 'name'], ['status' => 'active']);
```

### 2. SQL 引擎（Medoo 參數風格）與快取命中

```php
$mysql = $config->getConfigByPath('CachedDB/mysql');
$db = CachedDBFactory::create([
    'engine' => CachedDBFactory::ENGINE_SQL,
    'enableCache' => true,
    'sql' => $mysql,
], $cache, $log);

$user = $db->get('users', '*', ['id' => 123]);          // 未命中 → DB + 快取
$userAgain = $db->get('users', '*', ['id' => 123]);     // 命中 → 僅 Cache
$exists = $db->has('users', ['email' => 'test@example.com']);
```

### 3. 異動使資料表快取失效

```php
$db->insert('users', ['name' => 'Alice', 'status' => 'active']);
$db->update('users', ['status' => 'inactive'], ['id' => 123]);
$db->delete('users', ['status' => 'banned']);
// 以上預設 $autoClear = true → delTableCache('users')

// 大量匯入時可先關閉 auto-clear，結束後清一次：
$db->insert('users', $batch, null, $n, false);
$db->delTableCache('users');
```

### 4. 聚合與手動快取控制

```php
$total = $db->count('users', null, '*', ['status' => 'active']);
$maxAge = $db->max('users', null, 'age');

$db->enableCache = false;   // 強制即時查詢
$db->enableCache = true;
$db->delQueryCache();       // 清除所有 CachedDB 查詢快取
```

### 5. Factory / DI 根層結構（覆寫具名區塊）

```php
// CachedDBFactory::createFromConfig() / Container 所需結構
$config->data['CachedDB'] = [
    'engine' => CachedDBFactory::ENGINE_CSV,
    'enableCache' => true,
    'enableLog' => false,
    'csv' => ['path' => MEOWBASE_DATA_PATH . '/db/app.csv'],
];
$db = $container->get(CachedDBInterface::class);
```

## 常用 members（精簡）

- `select($table, $join, $columns, $where)`: 讀取多筆資料，支援快取。
- `get($table, $join, $columns, $where)`: 讀取單筆資料，支援快取。
- `has($table, $join, $where)`: 檢查紀錄是否存在，支援快取。
- `insert($table, $values, $primaryKey, &$rowInsert, $autoClear)`: 新增資料，預設會清除快取。
- `update($table, $data, $where, &$rowUpdate, $autoClear)`: 更新資料，預設會清除快取。
- `delete($table, $where, &$rowDelete, $autoClear)`: 刪除資料，預設會清除快取。
- `count($table, $join, $column, $where)`: 回傳紀錄數量，支援快取。

## Public API Reference

### `Paheon\MeowBase2\CachedDB\CachedDBInterface`

| Type | Member | Description |
| ---- | ------ | ----------- |
| `method` | `delQueryCache(): ?bool` | 刪除所有資料表的查詢快取。 |
| `method` | `delTableCache(string $table): ?bool` | 刪除指定資料表的快取。 |
| `method` | `delTagCache(string $tag): ?bool` | 依據指定的標籤刪除快取。 |
| `method` | `select(string $table, array\|string\|null $join, array\|string\|callable\|null $columns = null, array\|callable\|null $where = null, ?callable $fetchFunc = null, ?array $extraTags = null, ?int $expire = null): ?array` | 查詢多筆資料。 |
| `method` | `get(string $table, array\|string\|null $join, array\|string\|null $columns, ?array $where = null, ?array $extraTags = null, ?int $expire = null): ?array` | 查詢單筆資料。 |
| `method` | `has(string $table, array\|string\|null $join = null, ?array $where = null, ?array $extraTags = null, ?int $expire = null): bool` | 檢查紀錄是否存在。 |
| `method` | `count(string $table, array\|string\|null $join = null, array\|string\|null $column = null, ?array $where = null, ?array $extraTags = null, ?int $expire = null): ?int` | 計算列數。 |
| `method` | `avg(string $table, array\|string\|null $join, array\|string\|null $columns = null, ?array $where = null, ?array $extraTags = null, ?int $expire = null): ?string` | 計算某欄位的平均值。 |
| `method` | `max(string $table, array\|string\|null $join, array\|string\|null $columns = null, ?array $where = null, ?array $extraTags = null, ?int $expire = null): ?string` | 找出某欄位的最大值。 |
| `method` | `min(string $table, array\|string\|null $join, array\|string\|null $columns = null, ?array $where = null, ?array $extraTags = null, ?int $expire = null): ?string` | 找出某欄位的最小值。 |
| `method` | `sum(string $table, array\|string\|null $join, array\|string\|null $columns = null, ?array $where = null, ?array $extraTags = null, ?int $expire = null): ?string` | 計算某欄位的總和。 |
| `method` | `insert(string $table, array $values, ?string $primaryKey = null, ?int &$rowInsert = null, bool $autoClear = true): ?PDOStatement` | 新增紀錄至資料表。 |
| `method` | `update(string $table, array $data, ?array $where = null, ?int &$rowUpdate = null, bool $autoClear = true): ?PDOStatement` | 更新資料表中的紀錄。 |
| `method` | `delete(string $table, mixed $where, ?int &$rowDelete = null, bool $autoClear = true): ?PDOStatement` | 刪除資料表中的紀錄。 |
| `method` | `replace(string $table, array $columns, ?array $where = null, ?int &$rowReplace = null, bool $autoClear = true): ?PDOStatement` | 替換資料表中的紀錄。 |
| `method` | `create(string $table, array $columns, array\|string\|null $options = null): ?PDOStatement` | 建立新資料表。 |
| `method` | `drop(string $table, bool $autoClear = true): ?PDOStatement` | 刪除資料表。 |
| `method` | `query(string $statement, array $map = []): ?PDOStatement` | 執行原生的 SQL/CSV 查詢。 |
| `method` | `rand(string $table, array\|string\|null $join = null, array\|string\|null $columns = null, ?array $where = null): array` | 隨機取得資料列。 |
| `method` | `id(?string $name = null): ?string` | 取得最後一筆新增的 ID。 |

### `Paheon\MeowBase2\CachedDB\CachedDBSQL`

*實作類別專屬的公開成員。*

| Type | Member | Description |
| ---- | ------ | ----------- |
| `bool` | `$enableCache` | 開關快取功能（預設為 `true`）。 |
| `bool` | `$enableLog` | 開關資料庫日誌功能。 |
| `bool` | `$enableTrace` | 在日誌中記錄詳細的查詢資料與快取鍵值。 |
| `method` | `getSQLError(): ?array` | 取得 PDO 的 SQL 錯誤訊息。 |
| `method` | `getCacheKey(string $method, string $table, string\|array\|null $join = null, string\|array\|null $columns = null, ?array $where = null): string` | 產生確定的快取鍵值。 |
| `method` | `query(string $statement, array $map = [], ?array &$data = null): ?PDOStatement` | 執行原生的 SQL 查詢，並可選擇將結果寫入 `$data`。 |
| `method` | `static raw(string $string, array $map = []): Medoo\Raw` | 建立 Medoo 的 raw 物件以執行複雜查詢。 |
| `method` | `quote(string $string): string` | 對字串進行引號跳脫。 |
| `method` | `action(callable $actions): void` | 執行資料庫交易 (Transaction)。 |

### `Paheon\MeowBase2\CachedDB\CachedDBCSV`

*實作類別專屬的公開成員。*

| Type | Member | Description |
| ---- | ------ | ----------- |
| `bool` | `$enableCache` | 開關快取功能（預設為 `true`）。 |
| `bool` | `$enableLog` | 開關資料庫日誌功能。 |
| `bool` | `$enableTrace` | 在日誌中記錄詳細的查詢資料與快取鍵值。 |
| `method` | `getCacheKey(string $method, string $table, string\|array\|null $join = null, array\|string\|callable\|null $columns = null, array\|callable\|null $where = null): string` | 產生確定的快取鍵值。 |

### `Paheon\MeowBase2\CachedDB\CachedDB`

| Type | Member | Description |
| ---- | ------ | ----------- |
| `method` | `static createFromConfig(Config $config, Cache $cache, SysLog $log): CachedDBInterface` | `CachedDBFactory::createFromConfig` 的 Facade 方法。 |
| `method` | `static create(array $settings, Cache $cache, SysLog $log): CachedDBInterface` | `CachedDBFactory::create` 的 Facade 方法。 |

### `Paheon\MeowBase2\CachedDB\CachedDBFactory`

| Type | Member | Description |
| ---- | ------ | ----------- |
| `const` | `ENGINE_SQL` | SQL 引擎識別碼 (`'sql'`)。 |
| `const` | `ENGINE_CSV` | CSV 引擎識別碼 (`'csv'`)。 |
| `method` | `static createFromConfig(Config $config, Cache $cache, SysLog $log): CachedDBInterface` | 使用主要的 `Config` 建立 `CachedDBInterface` 實例。 |
| `method` | `static create(array $settings, Cache $cache, SysLog $log): CachedDBInterface` | 透過特定的設定陣列建立 `CachedDBInterface` 實例。 |
| `method` | `static registerContainerBindings(Container $container): void` | 在 DI 容器中註冊 `CachedDBInterface::class` 為 singleton。 |
| `method` | `static getDefinitionsFromContainer(): array` | 回傳供 PHP-DI builder 使用的 DI 定義。 |

## Config Reference

獨立設定檔：`meowbase-data/config/CachedDB/000-CachedDB.php`。該檔案會合併到 `Config::$data['CachedDB']`。 (若找不到，則退而使用 `Config::$data['db']`)。

> **警告 — 兩種設定結構**
>
> 隨附的 `000-CachedDB.php` 與 `CachedDBFactory::createFromConfig()` / DI 所期望的結構 **並不相同**。請勿默默將其中一種直接替換成另一種。
>
> | 結構 | 用途 | 頂層鍵名 |
> | --- | --- | --- |
> | **具名區塊**（隨附設定檔） | 手動 / demo 風格：以 `Config::getConfigByPath('CachedDB/mysql')`（或 `localDB`、`pgsql`）讀取區塊，再包上 `engine` + `csv` / `sql` 傳入 `CachedDBFactory::create()`。 | `localDB`, `mysql`, `pgsql` |
> | **Factory / DI** | `CachedDBFactory::createFromConfig()`、`$container->get(CachedDBInterface::class)` | `engine`, `enableCache`, `enableLog`, `enableTrace`, `csv`, `sql` |
>
> 隨附設定檔定義的是 **具名連線設定檔**，而非可直接給 Factory/DI 使用的根層設定。若要用容器解析，請以 Factory 結構覆寫 `Config::$data['CachedDB']`（見 `demo.php` subtest 9.6）。

### Factory / DI 鍵名（根層）

以下鍵名由 `CachedDBFactory::createFromConfig()` 與 `CachedDBFactory::create()` 直接讀取：

| Key | Type | Default | Description |
| --- | ---- | ------- | ----------- |
| `engine` | `string` | `'sql'` | 欲使用的引擎 (`'sql'` 或 `'csv'`)。 |
| `enableCache` | `bool` | `true` | 開關查詢快取功能。 |
| `enableLog` | `bool` | `false` | 開關資料庫日誌。 |
| `enableTrace` | `bool` | `false` | 開關是否在日誌中記錄查詢細節及快取鍵值。 |
| `csv` | `array` | `null` | CSV 引擎的設定區塊。 |
| `sql` | `array` | `null` | SQL 引擎的設定區塊（採用 Medoo 格式）。 |

### `csv` sub-keys:

- `path` 或 `file`: CSV 檔案的絕對路徑 (預設為 `MEOWBASE_DATA_PATH . '/db/default.csv'`)。
- `header`: 選擇性的標頭定義陣列。

### `sql` (或 `medoo`) sub-keys:

接收標準的 Medoo 連線選項，例如：
- `type`: 資料庫類型 (如 `'mysql'`, `'pgsql'`)。
- `database`: 資料庫名稱。
- `server`: 伺服器主機。
- `username`: 資料庫帳號。
- `password`: 資料庫密碼。
- `charset`: 字元編碼 (如 `'utf8mb4'`)。
- `prefix`: 資料表前綴 (如 `'meow_'`)。
- `port`: 資料庫埠號。

### 隨附具名區塊（`000-CachedDB.php`）

預設設定檔使用 **具名區塊**，供手動建立實例（如 `demo.php`），而非直接供 DI 使用：

| 區塊 | `type` | 鍵名 |
| --- | --- | --- |
| `localDB` | `'csv'` | `path`（CSV 目錄）, `prefix` |
| `mysql` | `'mysql'` | `database`, `server`, `username`, `password`, `prefix`, `charset`, `collation`, `port` |
| `pgsql` | `'pgsql'` | `database`, `server`, `username`, `password`, `prefix`, `charset`, `collation`, `port` |

範例 — 解析具名區塊並包裝後傳入 Factory（SQL，`demo.php` 風格）：

```php
$mysql = $config->getConfigByPath('CachedDB/mysql');
$db = CachedDBFactory::create([
    'engine' => CachedDBFactory::ENGINE_SQL,
    'sql' => $mysql,
], $cache, $log);
```

範例 — 從 `localDB` 區塊建立 CSV：

```php
$local = $config->getConfigByPath('CachedDB/localDB');
$db = CachedDBFactory::create([
    'engine' => CachedDBFactory::ENGINE_CSV,
    'csv' => [
        'path' => $local['path'] . '/example.csv',
    ],
], $cache, $log);
```
