# Profiler — 效能測量

[English](../en/Profiler.md)

## 設計理念 (Design Philosophy)

Profiler 群組提供了測量和分析應用程式效能的工具。它允許你在程式執行的各個點（標籤）記錄時間戳，並產生一份詳細的報告，顯示這些點之間所花費的時間和百分比。系統支援兩種驅動程式（driver）：一種是快速的、基於記憶體的 profiler（`Profiler`），適合對時間敏感的應用程式；另一種是基於檔案的 profiler（`ProfilerFile`），專為大型應用程式設計，以避免將所有記錄保存在記憶體中消耗過多資源。

## 運作原理及應用場景 (How it works & when to use)

- **Profiler**：將所有時間記錄儲存在記憶體中。這是預設且推薦大多數應用程式使用的驅動程式，因為它對執行時間的額外負擔最小。
- **ProfilerFile**：在記錄發生時直接將時間記錄寫入檔案，並在產生報告時從檔案重建這些記錄。僅在長時間執行或高度消耗記憶體的處理過程中使用此驅動程式，並請記住檔案 I/O 操作會稍微影響測量到的時間。
- **ProfilerFactory**：集中的工廠類別，由依賴注入 `Container` 使用，根據你的設定建立適當的 profiler 實例。

當你需要找出效能瓶頸、測量特定程式區塊的執行時間，或為整個請求產生整體的效能報告時，你會使用這個類別。

## 生命週期概覽 (Lifecycle)

```text
$prgStartTime = microtime(true);     // index.php / demo.php 第一行
        │
MeowBase 建構 → Container 解析 ProfilerInterface
        │         （ProfilerFactory + config/Profiler/000-Profiler.php）
        │
record("tag") 包住工作 …
        │
report() → 格式化的 duration／ratio 字串
```

| 步驟 | 誰做 | 做什麼 |
|------|------|--------|
| 起始標記 | 應用程式啟動 | 在 MeowBase 之前設定 `$prgStartTime`（可選 `$_SERVER['REQUEST_TIME_FLOAT']`） |
| 解析 | `ProfilerFactory` | 從 `Profiler` 設定讀取 `driver`（`memory`\|`file`）與 `enable` |
| 綁定 | `MeowBase` | `$meow->profiler` = Container 的 `ProfilerInterface` |
| 測量 | `record()` | 在昂貴工作前後打標籤（可選群組） |
| 彙總 | `report()` | 依時間排序，輸出各群組 duration 與 ratio |

`enable=false` 時 `record()` 為空操作。`ProfilerFile` 會把每次標記寫入 `recordFile`，並把 `report()` 結果存到 `reportFile`。

## 使用說明 (Usage)

1. **透過 MeowBase 存取**：直接從已初始化的 `MeowBase` 物件取得 profiler 實例。
2. **記錄時間戳**：在程式碼的各個點呼叫 `$profiler->record('tag_name')` 來標記時間。
3. **群組記錄**：使用 `$profiler->setGroup('group_name')` 來組織相關的記錄，或直接將群組名稱傳遞給 `record()`。
4. **產生報告**：在腳本結束時呼叫 `$profiler->report()`，以取得詳細說明執行時間和持續時間的格式化字串。

## 應用例子 (Examples)

### 1. 基本 record／report（經 MeowBase）

```php
// 進入腳本第一行（MeowBase 之前）：
$prgStartTime = microtime(true);

// MeowBase 啟動之後：
$profiler = $meow->profiler;

$profiler->record('Start Database Query');
// ... 執行資料庫操作 ...
$profiler->record('End Database Query');

echo $profiler->report(); // recSysTime 開啟時會含 $prgStartTime 的 Application Initialization
```

### 2. 用群組組織相關工作

```php
$profiler = $meow->profiler;

$profiler->setGroup('API_Calls');
$profiler->record('Fetch User Data');
// ... 獲取資料 ...
$profiler->record('Process User Data');

$profiler->resetGroup(); // 回到 GROUP_ALL
$profiler->record('Render Page');

// 或在呼叫時指定群組：$profiler->record('DB open', 'Database');
echo $profiler->report();
```

### 3. 長任務／高記憶體：ProfilerFile

```php
use Paheon\MeowBase2\Profiler\ProfilerFile;

// 或在 meowbase-data/config/Profiler/000-Profiler.php 設 driver => "file"
$fileProfiler = new ProfilerFile(
    MEOWBASE_DATA_PATH . '/cache/profiler/job-record.log',
    MEOWBASE_DATA_PATH . '/cache/profiler/job-report.log',
    true
);
$fileProfiler->record('Task 1 begin');
// ... 長時間批次工作 ...
$fileProfiler->record('Task 1 end');
$report = $fileProfiler->report(); // 同時寫入 reportFile
```

### 4. `enable=false` 為空操作

```php
use Paheon\MeowBase2\Profiler\Profiler;

$profiler = new Profiler(false);
$profiler->record('這不會被記錄');
echo $profiler->report(); // 仍會產生含起迄的最小報告骨架

// 設定檔等價：000-Profiler.php 中 "enable" => false
```

### 5. 從 Profiler 設定使用 Factory

```php
use Paheon\MeowBase2\Profiler\ProfilerFactory;

$settings = $config->getConfigByName('Profiler');
$factory = new ProfilerFactory($settings);

$memoryProfiler = $factory->createProfiler();
$fileProfiler = $factory->createProfilerFile();
$default = $factory->createDefaultProfiler(); // 依 driver memory|file
```

## 常用 members（精簡）

- **ProfilerInterface**: `record()`, `report()`, `setGroup()`, `resetGroup()`, `GROUP_ALL`
- **Profiler**: `$enable`, `$currGroup`, `$zeroPad`
- **ProfilerFactory**: `createDefaultProfiler()`, `createProfiler()`, `createProfilerFile()`

## Public API Reference

### `ProfilerInterface`

| Method / Constant | Description |
| :--- | :--- |
| `GROUP_ALL` (const) | 預設的群組名稱 (`'all'`)。 |
| `setGroup(string $group): void` | 為後續的記錄設定目前的群組。 |
| `resetGroup(): void` | 將目前的群組重設為 `GROUP_ALL`。 |
| `record(string $tag, ?string $group = null, ?float $forceTime = null): void` | 使用特定的標籤記錄時間戳。可選擇性地指定群組或強制使用特定的微秒時間 (microtime)。如果 `$group` 不是 null，它會更新 `$currGroup`。 |
| `report(?bool $webLayout = null): string` | 產生並回傳效能報告。如果 `$webLayout` 為 true，換行字元會被轉換為 `<br>`。 |

### `Profiler` (implements `ProfilerInterface`)

| Method / Property | Description |
| :--- | :--- |
| `__construct(bool $enable = false, bool $recSysTime = true)` | 初始化記憶體 profiler。如果 `$recSysTime` 為 true，它會嘗試記錄 PHP 請求時間和全域變數 `$prgStartTime`。 |
| `$enable` (bool) | 啟用或停用 profiler。 |
| `$currGroup` (?string) | 記錄的目前群組。預設為 `GROUP_ALL`。 |
| `$zeroPad` (int) | 報告中序號的補零位數。預設為 `5`。 |

### `ProfilerFile` (extends `Profiler`)

繼承了 `Profiler` 的 `$enable`、`$currGroup` 和 `$zeroPad` 屬性，以及 `setGroup()` 和 `resetGroup()` 方法。

| Method | Description |
| :--- | :--- |
| `__construct(string $recordFile, string $reportFile, bool $enable = false, bool $recSysTime = true)` | 初始化基於檔案的 profiler，並清除 `$recordFile` 以準備寫入新資料。 |
| `record(string $tag, ?string $group = null, ?float $forceTime = null): void` | 將時間戳寫入檔案。如果 `$group` 不是 null，會更新 `$currGroup`。 |
| `report(?bool $webLayout = null): string` | 從 `$recordFile` 重建記錄，產生報告，將其寫入 `$reportFile`，並回傳報告字串。失敗時可能會回傳錯誤字串。 |

### `ProfilerFactory`

| Method | Description |
| :--- | :--- |
| `__construct(array $setting = [])` | 使用給定的設定初始化 factory。 |
| `createProfiler(): Profiler` | 建立一個基於記憶體的 `Profiler` 實例。 |
| `createProfilerFile(): ProfilerFile` | 建立一個基於檔案的 `ProfilerFile` 實例。 |
| `createDefaultProfiler(): ProfilerInterface` | 根據 `driver` 設定 (`memory` 或 `file`) 建立預設的 profiler。 |
| `static getDefinitions(array $setting = []): array` | 使用提供的設定回傳 PHP-DI 定義。 |
| `static registerContainerBindings(Container $container): void` | 將 profiler 實例綁定到 DI 容器。 |
| `static getDefinitionsFromContainer(): array` | 回傳在執行期間解析 profiler 設定的容器定義。 |

## Config Reference

Profiler 群組會讀取 `Profiler` 設定陣列。

### `000-Profiler.php`

| Key | Type | Default | Purpose |
| :--- | :--- | :--- | :--- |
| `driver` | string | `"memory"` | 要使用的 profiler 驅動程式。可以是 `"memory"` 或 `"file"`。 |
| `enable` | bool | `true` | 全域啟用或停用 profiler。 |
| `recordFile` | string | `MEOWBASE_DATA_PATH."/cache/profiler/".MEOWBASE_CONFIG_NAME."-record.log"` | 用於儲存時間記錄的檔案路徑（僅適用於 `file` 驅動程式）。 |
| `reportFile` | string | `MEOWBASE_DATA_PATH."/cache/profiler/".MEOWBASE_CONFIG_NAME."-report.log"` | 用於儲存產生報告的檔案路徑（僅適用於 `file` 驅動程式）。 |
| `recSysTime` | bool | `true` | (選填) 如果為 true，則記錄 PHP 請求時間和 `$prgStartTime`。預設未包含在發布的設定檔中。 |
