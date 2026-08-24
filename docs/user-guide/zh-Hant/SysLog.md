# SysLog — 系統日誌

[English](../en/SysLog.md)

## 設計理念 (Design Philosophy)

SysLog 模組提供了一個穩健且符合 PSR-3 標準的日誌機制，並具備可配置的追蹤 (backtrace) 功能。它建構於 `Katzgrau\KLogger` 之上，並將追蹤資訊無縫整合，讓你能夠輕鬆定位日誌產生的確切位置。`SysLogFactory` 會透過應用程式的配置系統來讀取設定，自動構建日誌物件實例，因此在一般開發時不需要手動實例化它。

## 運作原理及應用場景 (How it works & when to use)

- **SysLog**：負責實際的檔案寫入工作。它提供所有標準的 PSR-3 日誌方法（如 `info()`、`debug()`、`error()` 等，這些方法會直接記錄訊息而不附加追蹤資訊），以及特別設計的 `sysLog()`、`sysLogContext()` 和通用的 `log()` 方法。這些方法會根據追蹤設定，在你的日誌訊息前後附加執行時的堆疊追蹤資料 (stack trace)。門檻 (Threshold) 檢查機制能確保只有達到指定嚴重級別的日誌才會寫入硬碟。
- **SysLogFactory**：被依賴注入 `Container` 所使用，負責建立 `SysLog` 實例。它會從配置檔案的 `Log` 區塊讀取設定值（例如日誌路徑、門檻級別以及追蹤選項）。

當你需要記錄除錯資訊、系統錯誤或是應用程式的重大事件時，就會使用到這個類別。你可以直接透過 `MeowBase` 實例來取得它（例如 `$meow->log`）。

## 生命週期概覽 (Lifecycle)

```text
Container 啟動
        │
SysLogFactory::createFromConfig(Config)
        │   讀取 getConfigByName("Log")   ← 見下方注意事項
        │
MeowBase → $meow->log = SysLog
        │
PSR-3 / sysLog() → 設定路徑下的每日 KLogger 檔案
```

| 步驟 | 誰做 | 做什麼 |
|------|------|--------|
| 載入設定 | `Config::loadConfig()` | 將 `meowbase-data/config/SysLog/*.php` 合併進 `$config->data['SysLog']` |
| 工廠 | `SysLogFactory` | 從 **`Log`** 區段建立 `SysLog`（`path`、`level`、`enable`、backtrace 選項） |
| 暴露 | `MeowBase` | 應用程式其餘部分使用 `$meow->log` |
| 寫入 | `SysLog`／KLogger | PSR-3 方法或 `sysLog()`／`sysLogContext()` 寫入日誌目錄 |

**設定鍵注意（目前仍成立）：** 預設檔在 `meowbase-data/config/SysLog/000-SysLog.php`，因此 `Config` 會存成 **`SysLog`**。但 `SysLogFactory::createFromConfig()` 呼叫的是 `$config->getConfigByName("Log")`。若設定只放在 `SysLog`，工廠會拿到空陣列並改用預設值（`MEOWBASE_DATA_PATH.'/log'`、`DEBUG` 等）。請在解析前把資料別名／複製到 `$config->data['Log']`，或讓兩邊鍵名一致。

## 使用說明 (Usage)

1. **透過 MeowBase 存取**：從已經初始化好的 `MeowBase` 物件直接取得 logger 實例。
2. **記錄日誌**：使用 PSR-3 方法（`$log->info()`、`$log->error()`），或是使用內建帶有追蹤資訊的方法（`$log->sysLog()`、`$log->sysLogContext()`）。
3. **控制輸出**：在程式執行期間，可以使用 `$log->setThreshold()` 來改變記錄層級，或是透過 `$log->enable` 來開啟或關閉所有的日誌記錄。
4. **設定追蹤**：調整如 `$log->depth`、`$log->fullStack` 與 `$log->msgFirst` 等屬性，以控制追蹤資訊與日誌訊息的組合方式。

## 應用例子 (Examples)

### 1. 經 `$meow->log` 使用 PSR-3

```php
use Paheon\MeowBase2\SysLog\SysLog;

$log = $meow->log;

$log->info('User logged in successfully.', ['user_id' => 123]);
$log->error('Database connection failed.');
$log->debug('Cache miss', ['key' => 'app_settings']);
```

### 2. 帶 backtrace 的 `sysLog`

```php
use Paheon\MeowBase2\SysLog\SysLog;

$meow->log->depth = 3;
$meow->log->backTrace = true;
$meow->log->lineBreak = true;

// 訊息 + 堆疊幀（有 Xdebug 時可能非常大）
$meow->log->sysLog('Payment gateway timeout', SysLog::WARNING);
$meow->log->sysLogContext('Order processing', ['order_id' => 456], SysLog::DEBUG);
```

### 3. 正式環境關閉 backTrace

```php
// 避免 Xdebug／深堆疊產生巨大 dump
$meow->log->backTrace = false;
$meow->log->fullStack = false;

// 或在 meowbase-data/config/SysLog/000-SysLog.php（並修正 Log 鍵對應後）：
// "backTrace" => false,
// "fullStack" => false,

$meow->log->sysLog('Job finished', SysLog::INFO); // 僅訊息
```

### 4. 門檻與 enable

```php
use Paheon\MeowBase2\SysLog\SysLog;

$meow->log->setThreshold(SysLog::WARNING);
$meow->log->debug('This will NOT be written');
$meow->log->warning('This will be written');

$meow->log->setThreshold(SysLog::DEBUG);
$meow->log->enable = false; // 關閉全部日誌
```

### 5. Factory + `SysLog` → `Log` 別名

```php
use Paheon\MeowBase2\SysLog\SysLogFactory;

// 資料夾 SysLog → data['SysLog']；工廠期待 data['Log']
$config->data['Log'] = $config->data['SysLog'] ?? [];
$log = SysLogFactory::createFromConfig($config);
```

## 常用 members（精簡）

- **SysLog**: `sysLog()`、`sysLogContext()`、`log()`、`setThreshold()`、`getThreshold()`、`$enable`、`$backTrace`、`$depth`、`$fullStack`、`$msgFirst`、`$lineBreak`
- **SysLogFactory**: `createFromConfig()`
- **級別 (Levels)**: `SysLog::DEBUG`、`SysLog::INFO`、`SysLog::WARNING`、`SysLog::ERROR`、`SysLog::CRITICAL`、`SysLog::ALERT`、`SysLog::EMERGENCY`

## Public API Reference

### `SysLog`

| Method / Property | Description |
| :--- | :--- |
| `__construct(string $logDirectory, string $logLevelThreshold = self::DEBUG, array $options = [])` | 初始化日誌物件，並透過 `denyWrite` 鎖定部分屬性。 |
| `sysLog(string $msg, string $level = LogLevel::DEBUG): void` | 記錄日誌訊息，並可選擇性附加追蹤資訊。 |
| `sysLogContext(string $msg, ?array $context = null, string $level = LogLevel::DEBUG): void` | 記錄日誌訊息與情境變數，並可選擇性附加追蹤資訊。 |
| `emergency($msg, array $context = []): void` | 用於記錄 EMERGENCY 級別的 PSR-3 方法。 |
| `alert($msg, array $context = []): void` | 用於記錄 ALERT 級別的 PSR-3 方法。 |
| `critical($msg, array $context = []): void` | 用於記錄 CRITICAL 級別的 PSR-3 方法。 |
| `error($msg, array $context = []): void` | 用於記錄 ERROR 級別的 PSR-3 方法。 |
| `warning($msg, array $context = []): void` | 用於記錄 WARNING 級別的 PSR-3 方法。 |
| `notice($msg, array $context = []): void` | 用於記錄 NOTICE 級別的 PSR-3 方法。 |
| `info($msg, array $context = []): void` | 用於記錄 INFO 級別的 PSR-3 方法。 |
| `debug($msg, array $context = []): void` | 用於記錄 DEBUG 級別的 PSR-3 方法。 |
| `log($level, $msg, array $context = []): void` | 允許指定級別的通用 PSR-3 日誌方法。與 `sysLog()` 一樣會附加追蹤資訊。 |
| `setThreshold(string $level): void` | 設定可寫入日誌的最低級別門檻。 |
| `getThreshold(): string` | 取得目前設定的日誌門檻級別。 |
| `DEBUG`, `INFO`, `WARNING`, `ERROR`, `CRITICAL`, `ALERT`, `EMERGENCY` (const) | 對應 `Psr\Log\LogLevel` 的日誌級別常數。 |
| `$enable` (bool) | 全域控制是否開啟日誌記錄。預設為 `true`。 |
| `$fullStack` (bool) | 附加追蹤資訊時，是否包含完整的堆疊。預設為 `false`。 |
| `$depth` (int) | 設定追蹤堆疊的層數。預設為 `0` (無限制)。 |
| `$backTrace` (bool) | 控制是否開啟追蹤資訊。預設為 `true`。 |
| `$msgFirst` (bool) | 控制是否將日誌訊息放置於追蹤資訊之前。預設為 `false`。 |
| `$lineBreak` (bool) | 於追蹤資訊與日誌訊息之間加入換行符號。預設為 `false`。 |

#### Inherited from traits (see [`Trait.md`](Trait.md))

| Trait | Inherited Members |
| :--- | :--- |
| `PropertyCtrl` | `__get(string $prop): mixed`<br>`__set(string $prop, mixed $value): void`<br>`massGetter(array $propList): mixed`<br>`massSetter(array $propList): array`<br>`getElemByPath(string $prop, string $path = ""): mixed`<br>`setElemByPath(string $prop, string $path, mixed $value): bool`<br>`isTrue(mixed $value, mixed $matchValue = null): bool` |

### `SysLogFactory`

| Method | Description |
| :--- | :--- |
| `static createFromConfig(Config $config): SysLog` | 讀取 `Log` 設定陣列來實例化 `SysLog` 物件。 |
| `static registerContainerBindings(Container $container): void` | 將 `SysLog` 實例綁定至 DI 容器。 |
| `static getDefinitionsFromContainer(): array` | 傳回能在執行時解析出 `SysLog` 的容器定義。 |

## Config Reference

SysLog 模組依賴 `Log` 設定陣列。

**重要的設定鍵值差異 (Wiring Discrepancy)：** 預設的設定檔位於 `meowbase-data/config/SysLog/000-SysLog.php`，`Config::loadConfig()` 會根據資料夾名稱自動將其載入至 `$config->data['SysLog']` 中。然而，`SysLogFactory::createFromConfig()` 卻是尋找 `Log` 這個設定鍵值（`$config->getConfigByName('Log')`）。使用者在設定日誌時必須注意這個差異。

### `000-SysLog.php`

| Key | Type | Default | Purpose |
| :--- | :--- | :--- | :--- |
| `path` | string | `MEOWBASE_DATA_PATH."/log/".MEOWBASE_CONFIG_NAME.".log"` | 指定日誌存放的目錄或檔案路徑。 |
| `level` | string | `SysLog::DEBUG` | 設定日誌寫入的最低嚴重級別門檻。 |
| `enable` | bool | `true` | 全域開啟或關閉所有的日誌寫入。 |
| `lineBreak` | bool | `false` | 讓追蹤資訊與訊息之間隔開一行。 |
| `fullStack` | bool | `false` | 讓追蹤資訊包含完整的呼叫堆疊。 |
| `backTrace` | bool | `true` | 全域開關：控制訊息是否帶有追蹤資訊。 |
| `depth` | int | `0` | *(選填，預設不在設定檔內)* 限制追蹤堆疊的層數。 |
| `option` (或 `options`) | array | `[]` | 直接傳遞給 `KLogger` 的額外選項。 |
