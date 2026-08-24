# Core — 框架初始化與依賴管理

[English](../en/Core.md)

## 設計理念 (Design Philosophy)

Core 群組構成了 MeowBase2 框架的基礎。它的設計輕量、模組化，並明確管理其依賴關係。MeowBase2 不依賴全域狀態或單例模式 (Singletons)，而是使用依賴注入容器 (Dependency Injection Container) 來管理物件的生命週期。`MeowBase` 類別作為核心中樞，負責協調配置 (Configuration)、日誌 (Logging)、效能分析 (Profiling) 和路由 (Routing) 的初始化，而 `Config` 則負責管理從檔案系統載入的應用程式設定。

## 運作原理及應用場景 (How it works & when to use)

- **Container**：基於 PHP-DI，負責管理服務的實例化。它支援共享實例 (Singletons) 和瞬態綁定 (Transient bindings，每次都建立新實例)。它會自動為核心組件註冊預設的工廠 (Factories)。
- **Config**：掃描 `meowbase-data/config/` 目錄，合併所有 PHP 設定檔，並將結果快取以提供快速存取。它提供基於路徑、類似點表示法 (使用斜線) 的方式來存取設定值。
- **MeowBase**：應用程式的主要進入點。實例化時，它會初始化 `Config`，設定 `SysLog` 和 `Profiler`，並在非 CLI 環境中準備 HTTP 請求/回應生命週期物件 (`Request`, `Router`, `Response`)。呼叫 `run()` 會執行應用程式的路由和模型邏輯。

您通常會在應用程式的啟動階段 (Bootstrap phase，通常在 `index.php` 或 CLI 腳本中) 與這些類別互動，以及在應用程式中需要存取設定值或核心服務時使用它們。

**重要：** 在 `MeowBase::run()` 中，`$this->model->run()` 與 `$this->response->send()` 目前皆被**註解掉**。應用程式必須自行串接 `onBeforeRunModel`（以及可選的 `onBeforeResponse`），才能執行模型並送出回應。請參閱 [Model](Model.md)。

## 生命週期概覽 (Lifecycle)

`MeowBase::run()` 的請求路徑（Web / `webAccess = true`）：

```text
MeowBase::run()
────────────────
1. optional ob_start()          (MeowBase 設定：outputBuffer)
2. triggerEvent("onBeforeRouting")
3. Router::getModelFromCache()
   OR Router::route() + saveModelToCache()
4. triggerEvent("onBeforeRunModel")
   // $this->model->run();          ← 已註解 — 應用程式須透過事件呼叫
5. triggerEvent("onBeforeResponse")
   // $this->response->send();      ← 已註解 — 在 model 或事件中 send
6. triggerEvent("onAfterProcessResponse")
7. 若有緩衝則 ob_end_flush()
```

| 步驟 | 誰做 | 做什麼 |
|------|------|--------|
| 緩衝 | `MeowBase::run()` | 啟用 `outputBuffer` 時啟動輸出緩衝 |
| 路由前 | 事件 `onBeforeRouting` | 應用程式掛鉤（驗證、語系等） |
| 解析模型 | `Router` | 快取命中，或 `route()` 後 `saveModelToCache()` → `$meow->model` |
| 模型前 | 事件 `onBeforeRunModel` | **應用程式必須**在此呼叫 `$meow->model->run()`（框架呼叫已註解） |
| 回應前 | 事件 `onBeforeResponse` | 可選：若模型尚未 `send()`，在此呼叫 `$meow->response->send()` |
| 回應後 | 事件 `onAfterProcessResponse` | 送出後掛鉤（計量、清理） |
| 沖洗 | `MeowBase::run()` | 結束／沖洗輸出緩衝 |

**建構期 (Bootstrap)** 發生在 `run()` 之前：`Config::initialize()` + `loadConfig()`、`Container::invalidateServiceEntries()`、解析 `SysLog` 與 `Profiler`。若 `webAccess` 為 true（非 CLI 時預設），另建立 `Request`、`Router`、`Response`。`webAccess = false`（典型 CLI）時這些 HTTP 物件為 `null`，通常**不要**呼叫 `run()`。

## 使用說明 (Usage)

1. **初始化 Container**：建立一個新的 `Container` 實例。這會自動註冊預設定義。
2. **取得 Config**：從容器取得 `Config`（或讓 `MeowBase` 解析）。
3. **實例化 MeowBase**：`new MeowBase($container, $config)` 或 `$container->get(MeowBase::class)`。CLI 腳本若要略過 Request/Router/Response，傳入 `webAccess: false`。
4. **註冊 MeowBase**（若手動建構）：`$container->set(MeowBase::class, $meow)`，方便其他服務解析。
5. **串接模型執行**：`registerEvent('onBeforeRunModel', …)` 以呼叫 `$meow->model->run()`。
6. **執行應用程式**（Web）：呼叫 `$meow->run()` 啟動請求生命週期。

`getConfigByName()` 的區段鍵名**沒有前導斜線** — 例如 `'Queue'`、`'Cache'`、`'MeowBase'`。

## 應用例子 (Examples)

### 1. 完整 `index.php` 啟動 + `onBeforeRunModel`

Web 進入點：建立 Container → MeowBase → 註冊路由處理器 → 串接模型事件 → `run()`。

```php
require __DIR__ . '/vendor/autoload.php';

use Paheon\MeowBase2\Container;
use Paheon\MeowBase2\Config;
use Paheon\MeowBase2\MeowBase;
use Paheon\MeowBase2\Model\Model;
use Paheon\MeowBase2\Router\RouteHandler;

$container = new Container();
$config = $container->get(Config::class);
$meow = new MeowBase($container, $config); // 非 CLI 時 webAccess 預設為 true
$container->set(MeowBase::class, $meow);

final class HomeModel extends Model {
    public function run(): void {
        parent::run();
        $this->meow->response->content = '<h1>Hello MeowBase</h1>';
        $this->meow->response->send();
    }
}

final class HomeRouteHandler extends RouteHandler {
    public function sitemap(): array {
        return ['/' => 'Home'];
    }

    public function handleRoute(): int|Model {
        return new HomeModel($this->meow);
    }
}

$meow->router->registerRouteHandler(new HomeRouteHandler($meow, '/'));

// MeowBase::run() 中 model->run() 與 response->send() 已被註解
$meow->registerEvent('onBeforeRunModel', static function (MeowBase $meow): void {
    $meow->model?->run();
});

$meow->run();
```

### 2. CLI MeowBase（`webAccess = false`）

沒有 Request / Router / Response。使用 Container + Config + SysLog / Profiler，不呼叫 `run()`。

```php
require __DIR__ . '/vendor/autoload.php';

use Paheon\MeowBase2\Container;
use Paheon\MeowBase2\Config;
use Paheon\MeowBase2\MeowBase;

$container = new Container();
$config = $container->get(Config::class);
$meow = new MeowBase($container, $config, false); // 強制 CLI 模式：無 HTTP 物件
$container->set(MeowBase::class, $meow);

// $meow->request / router / response 為 null
$meow->log->sysLog('CLI job started', \Paheon\MeowBase2\SysLog\SysLog::DEBUG);
$meow->profiler->record('cli.job.begin', 'App');

// 在此執行背景工作（Queue worker、批次匯入等）
// 不要呼叫 $meow->run() — 它需要 Router。
```

### 3. 讀取設定 + 從容器解析 SysLog

```php
use Paheon\MeowBase2\Container;
use Paheon\MeowBase2\Config;
use Paheon\MeowBase2\SysLog\SysLog;

$container = new Container();
$config = $container->get(Config::class);
// 若尚未透過 MeowBase 載入設定，請 initialize + load：
$config->initialize();
$config->loadConfig();

// 頂層區段名稱 — 沒有前導斜線
$queueConfig = $config->getConfigByName('Queue');
$cacheConfig = $config->getConfigByName('Cache');
$debug = $config->getConfigByPath('MeowBase/debug');

$log = $container->get(SysLog::class);
$log->sysLog('Queue driver: ' . ($queueConfig['driver'] ?? 'n/a'), SysLog::DEBUG);

// MeowBase 啟動後同一個 logger：$meow->log
```

### 4. 部署後呼叫 `clearAllCache()`

清除標記為 `MEOWBASE` 與 `ROUTER` 的快取項目（含路由模型快取等）。

```php
use Paheon\MeowBase2\Container;
use Paheon\MeowBase2\Config;
use Paheon\MeowBase2\MeowBase;

$container = new Container();
$meow = new MeowBase($container, $container->get(Config::class), false);

$ok = $meow->clearAllCache();
if ($ok) {
    $meow->log->sysLog('Deploy: all MeowBase/Router cache cleared', \Paheon\MeowBase2\SysLog\SysLog::DEBUG);
}
```

## 常用 members（精簡）

- **MeowBase**: `run()`, `clearAllCache()`, `$config`, `$container`, `$log`, `$profiler`
- **Container**: `get()`, `singleton()`, `bind()`
- **Config**: `getConfigByPath()`, `setConfigByPath()`, `getConfigByName()`, `$data`

## Public API Reference

### `MeowBase`

| Method / Property | Description |
| :--- | :--- |
| `__construct(Container $container, Config $config, ?bool $webAccess = null)` | 初始化框架、設定、效能分析器、日誌記錄器和 Web 物件。 |
| `clearAllCache(): ?bool` | 清除所有標記為 `MEOWBASE` 和 `ROUTER` 的快取。 |
| `run(): void` | 執行應用程式的路由、模型和回應生命週期。 |
| `$devMode` (bool) | 開發模式標記 (透過魔術 Getter 存取)。 |
| `$webAccess` (bool) | Web 存取標記 (透過魔術 Getter 存取)。 |
| `$container` (Container) | DI 容器實例 (透過魔術 Getter 存取)。 |
| `$config` (Config) | 設定實例 (透過魔術 Getter 存取)。 |
| `$profiler` (ProfilerInterface) | 效能分析器實例 (透過魔術 Getter 存取)。 |
| `$log` (SysLog) | 系統日誌記錄器實例 (透過魔術 Getter 存取)。 |
| `$cache` (?Cache) | 快取實例 (透過魔術 Getter 存取)。 |
| `$request` (?Request) | HTTP 請求實例 (透過魔術 Getter 存取)。 |
| `$router` (?Router) | 路由器實例 (透過魔術 Getter 存取)。 |
| `$model` (?Model) | 已解析的模型實例 (透過魔術 Getter 存取)。 |
| `$response` (?Response) | HTTP 回應實例 (透過魔術 Getter 存取)。 |

#### Inherited from traits (請參閱 [`Trait.md`](Trait.md))

| Trait | Inherited Members |
| :--- | :--- |
| `PropertyCtrl` | `__get(string $prop): mixed`<br>`__set(string $prop, mixed $value): void`<br>`massGetter(array $propList): mixed`<br>`massSetter(array $propList): array`<br>`getElemByPath(string $prop, string $path = ""): mixed`<br>`setElemByPath(string $prop, string $path, mixed $value): bool`<br>`isTrue(mixed $value, mixed $matchValue = null): bool` |
| `ErrorCtrl` | `throwException(string $message = "", int $code = 0, ?\Throwable $previous = null): void`<br>`$exceptionClass` (string) |
| `EventList` | `registerEvent(string $event, callable $callback): int`<br>`triggerEvent(string $event, mixed $caller = null, array $args = []): array`<br>`unregisterEvent(string $event, int $handlerID = 0): bool` |


### `Container`

| Method | Description |
| :--- | :--- |
| `__construct(array $extraDefinitions = [])` | 建立容器並註冊預設定義。 |
| `singleton(string $abstract, mixed $concrete = null): void` | 註冊一個共享實例 (第一次 `get()` 會建立並快取)。 |
| `bind(string $abstract, mixed $concrete = null): void` | 註冊一個瞬態綁定 (每次 `get()` 都會解析一個新實例)。 |
| `get(string $id): mixed` | 從容器中取得一個項目。 |
| `static getDefinitions(): array` | 傳回核心服務的預設定義。 |
| `invalidateCacheEntries(): void` | 清除已快取的 `Cache` 和 `CachedDB` 單例。 |
| `invalidateServiceEntries(): void` | 在重新載入設定後，清除效能分析器和快取的單例快取。 |
| `invalidateProfilerEntries(): void` | 清除已快取的效能分析器單例。 |
| `getContainer(): self` | 傳回容器實例本身。 |

### `Config`

| Method / Property | Description |
| :--- | :--- |
| `__construct()` | 初始化設定物件並設定寫入保護。 |
| `initialize(?string $configName = null, ?string $meowDataPath = null): void` | 設定用於載入設定的路徑和常數。 |
| `loadConfig(): array|null` | 載入並合併所有設定檔，如果可用則使用快取。 |
| `getConfigByName(string $name): array` | 透過名稱取得頂層設定陣列。 |
| `getConfigByPath(string $path): mixed` | 使用斜線分隔的路徑取得設定值 (例如 `MeowBase/debug`)。 |
| `setConfigByPath(string $path, mixed $value): bool` | 使用斜線分隔的路徑設定設定值。 |
| `$data` (array) | 包含完整載入設定陣列的公開屬性。 |
| `$meowDataPath` (string) | `meowbase-data` 目錄的路徑 (透過魔術 Getter 存取)。 |
| `$configPath` (string) | 設定目錄的路徑 (透過魔術 Getter 存取)。 |
| `$configName` (string) | 設定環境的名稱 (透過魔術 Getter 存取)。 |
| `$configFileName` (string) | 快取設定檔的路徑 (透過魔術 Getter 存取)。 |
| `$initialized` (bool) | 設定是否已初始化 (透過魔術 Getter 存取)。 |

#### Inherited from traits (請參閱 [`Trait.md`](Trait.md))

| Trait | Inherited Members |
| :--- | :--- |
| `PropertyCtrl` | `__get(string $prop): mixed`<br>`__set(string $prop, mixed $value): void`<br>`massGetter(array $propList): mixed`<br>`massSetter(array $propList): array`<br>`getElemByPath(string $prop, string $path = ""): mixed`<br>`setElemByPath(string $prop, string $path, mixed $value): bool`<br>`isTrue(mixed $value, mixed $matchValue = null): bool` |


## Config Reference

Core 群組依賴於 `meowbase-data/config/MeowBase/000-MeowBase.php` 檔案。

當呼叫 `Config->loadConfig()` 時，它會掃描 `meowbase-data/config/`，將每個子目錄中的所有 PHP 檔案合併為一個陣列，並將結果快取在 `meowbase-data/cache/config/` 中。

### `000-MeowBase.php`

| Key | Type | Default | Purpose |
| :--- | :--- | :--- | :--- |
| `debug` | bool | `true` | 啟用或停用系統的除錯模式。 |
| `timeZone` | string | `"Asia/Hong_Kong"` | 設定應用程式的預設時區。 |
| `sessionName` | string | `"meow"` | 定義 Session Cookie 的名稱。 |
| `outputBuffer` | bool | `true` | 控制 `MeowBase->run()` 是否使用輸出緩衝 (`ob_start()`)。 |
| `htmlHeaderFlush` | bool | `true` | 決定是否在設定標頭後清除 (Flush) 輸出緩衝。 |
| `htmlHeaders` | array | `[...]` | 定義要與回應一起傳送的預設 HTTP 標頭 (例如 `Connection`, `X-Powered-By`, `X-Frame-Options`)。 |
