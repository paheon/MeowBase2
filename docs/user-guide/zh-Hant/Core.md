# Core — 框架初始化與依賴管理

[English](../en/Core.md)

## 設計理念 (Design Philosophy)

Core 群組構成了 MeowBase2 框架的基礎。它的設計輕量、模組化，並明確管理其依賴關係。MeowBase2 不依賴全域狀態或單例模式 (Singletons)，而是使用依賴注入容器 (Dependency Injection Container) 來管理物件的生命週期。`MeowBase` 類別作為核心中樞，負責協調配置 (Configuration)、日誌 (Logging)、效能分析 (Profiling) 和路由 (Routing) 的初始化，而 `Config` 則負責管理從檔案系統載入的應用程式設定。

## 運作原理及應用場景 (How it works & when to use)

- **Container**：基於 PHP-DI，負責管理服務的實例化。它支援共享實例 (Singletons) 和瞬態綁定 (Transient bindings，每次都建立新實例)。它會自動為核心組件註冊預設的工廠 (Factories)。
- **Config**：掃描 `meow-data/config/` 目錄，合併所有 PHP 設定檔，並將結果快取以提供快速存取。它提供基於路徑、類似點表示法 (使用斜線) 的方式來存取設定值。
- **MeowBase**：應用程式的主要進入點。實例化時，它會初始化 `Config`，設定 `SysLog` 和 `Profiler`，並在非 CLI 環境中準備 HTTP 請求/回應生命週期物件 (`Request`, `Router`, `Response`)。呼叫 `webRun()` 會路由出 controller 配方、用 `routeInfo` 實例化 `Controller`，然後執行 `$controller->{$action}()` 與 `response->send()`。

您通常會在應用程式的啟動階段 (Bootstrap phase，通常在 `index.php` 或 CLI 腳本中) 與這些類別互動，以及在應用程式中需要存取設定值或核心服務時使用它們。

## 生命週期概覽 (Lifecycle)

`MeowBase::webRun()` 的請求路徑（Web / `webAccess = true`）：

```text
MeowBase::webRun()
────────────────
1. optional ob_start()          (MeowBase 設定：outputBuffer)
2. triggerEvent("onBeforeRouting")
3. $info = Router::route()      （快取查詢在 route() 內部）
4. triggerEvent("onAfterRouting")
5. triggerEvent("onBeforeController")
   new $info['controller']($meow, $info['routeInfo'])
   $this->response = $this->controller->{$info['action']}()
6. triggerEvent("onAfterController")
7. triggerEvent("onBeforeResponse")
   SecurityHeaders::apply()
   $this->response->send()
8. triggerEvent("onAfterResponse")
9. 若有緩衝則 ob_end_flush()
```

| 步驟 | 誰做 | 做什麼 |
|------|------|--------|
| 緩衝 | `MeowBase::webRun()` | 啟用 `outputBuffer` 時啟動輸出緩衝 |
| 路由前 | 事件 `onBeforeRouting` | 應用程式掛鉤（驗證、語系等） |
| 解析控制器 | `Router::route()` | 快取命中或 hop 巡覽 → `{controller, action, routeInfo}` |
| 路由後 | 事件 `onAfterRouting` | 路由完成後掛鉤 |
| 執行控制器 | `MeowBase::webRun()` | 以 `routeInfo` 實例化 Controller，呼叫 `$controller->{$action}()` |
| 送出回應 | `MeowBase::webRun()` | 先 `SecurityHeaders::apply()`，再唯一一次 `$meow->response->send()`（事件 `onBeforeResponse`／`onAfterResponse`） |
| 沖洗 | `MeowBase::webRun()` | 結束／沖洗輸出緩衝 |

**建構期 (Bootstrap)** 發生在 `webRun()` 之前：`Config::initialize()` + `loadConfig()`、`Container::invalidateServiceEntries()`、解析 `SysLog` 與 `Profiler`。若 `webAccess` 為 true（非 CLI 時預設），另建立 `Request`、`Router`、`Response`。`webAccess = false`（典型 CLI）時這些 HTTP 物件為 `null`，通常**不要**呼叫 `webRun()`。

**建構函式之前**，行程會先載入 Composer，並建立 `Container`。建構時註冊 Config、MeowBase、Profiler 和 SysLog。Cache、CachedDB、Mail 和 Queue 的工廠要等到該服務第一次 `get()` 或 `make()` 才載入。`has()` 仍會把這些服務視為存在。傳給 `new Container([...])` 的定義會保留，該 id 不會因此載入對應的工廠檔。這台 XAMPP 的 PHP 把 OPcache 註解掉了（`php.ini` 裡的 `zend_extension=opcache`），所以有載入的檔案每個請求都會重新解析。延遲註冊之前的一次冷啟動 CLI 量測裡，`vendor/autoload.php` 約 136 ms，`new Container()` 又約 144 ms，之後才進入 `MeowBase::__construct`。Apache 打開 OPcache（`zend_extension=opcache` 與 `opcache.enable=1`）後，編譯結果會留在伺服器行程裡。只開 `opcache.enable_cli=1` 不會讓下一次 `php.exe` 變快，因為那個快取會跟行程一起結束。設定載入不是慢的部分：除非 `localConfig['checkUpdate']` 有設定，`MeowBase` 會呼叫 `loadConfig(true)`，較新的 PHP 設定檔會重建 `MeowBase.conf`。傳入 `checkUpdate` false 時，即使 PHP 檔較新也沿用序列化快取。

安全鏈不是建構的一部分。需要 CORS、速率限制、正文檢查和可選認證時，在啟動後呼叫 `$meow->router->buildSecurityChain($users)`。見 [Router](Router.md)。

## 使用說明 (Usage)

1. **初始化 Container**：建立一個新的 `Container` 實例。這會自動註冊預設定義。
2. **取得 Config**：從容器取得 `Config`（或讓 `MeowBase` 解析）。
3. **實例化 MeowBase**：`new MeowBase($container, $config)` 或 `$container->get(MeowBase::class)`。CLI 腳本若要略過 Request/Router/Response，傳入 `webAccess: false`。
4. **註冊 MeowBase**（若手動建構）：`$container->set(MeowBase::class, $meow)`，方便其他服務解析。
5. **註冊路由處理器**：優先使用 Exact／Pattern／Prefix，並搭配回傳 `{controller, method, routeInfo}` 的葉節點 `Middleware`，或自訂 `RouteHandler`（實作 `match()`）。
6. **執行應用程式**（Web）：呼叫 `$meow->webRun()` 啟動請求生命週期。

`getConfigByName()` 的區段鍵名**沒有前導斜線** — 例如 `'Queue'`、`'Cache'`、`'MeowBase'`。

## 應用例子 (Examples)

### 1. 完整 `index.php` 啟動 + 路由處理器

Web 進入點：建立 Container → MeowBase → 註冊路由處理器 → `webRun()`。

```php
require __DIR__ . '/vendor/autoload.php';

use Paheon\MeowBase2\Container;
use Paheon\MeowBase2\Config;
use Paheon\MeowBase2\MeowBase;
use Paheon\MeowBase2\Cache\Cache;
use Paheon\MeowBase2\Cache\CacheFactory;
use Paheon\MeowBase2\Controller\Controller;
use Paheon\MeowBase2\HTML\Response;
use Paheon\MeowBase2\Router\Handler\ExactRouteHandler;
use Paheon\MeowBase2\Router\Middleware;

$container = new Container();
$config = $container->get(Config::class);
$meow = new MeowBase($container, $config); // 非 CLI 時 webAccess 預設為 true
$container->set(MeowBase::class, $meow);
CacheFactory::registerContainerBindings($container);
$meow->cache = $container->get(Cache::class);

final class HomeController extends Controller {
    public function run(): Response {
        $this->meow->response->content = '<h1>Hello MeowBase</h1>';
        return $this->meow->response;
    }
}

$leaf = new class($meow) extends Middleware {
    public function handle(string $relUrl = ''): int|array {
        $this->routeInfo = ['handler' => static::class, 'relUrl' => $relUrl];
        return [
            'controller' => HomeController::class,
            'method' => 'run',
            'routeInfo' => [$this->routeInfo],
        ];
    }
};
$meow->router->register(new ExactRouteHandler($meow, '/', $leaf));

$meow->webRun();
```

### 2. CLI MeowBase（`webAccess = false`）

沒有 Request / Router / Response。使用 Container + Config + SysLog / Profiler，不呼叫 `webRun()`。

```php
require __DIR__ . '/vendor/autoload.php';

use Paheon\MeowBase2\Container;
use Paheon\MeowBase2\Config;
use Paheon\MeowBase2\MeowBase;

$container = new Container();
$config = $container->get(Config::class);
$meow = new MeowBase($container, $config, [], false); // 強制 CLI 模式：無 HTTP 物件
$container->set(MeowBase::class, $meow);

// $meow->request / router / response 為 null
$meow->log->sysLog('CLI job started', \Paheon\MeowBase2\SysLog\SysLog::DEBUG);
$meow->profiler->record('cli.job.begin', 'App');

// 在此執行背景工作（Queue worker、批次匯入等）
// 不要呼叫 $meow->webRun() — 它需要 Router。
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

清除標記為 `MEOWBASE2` 與 `MEOW_ROUTER` 的快取項目（含路由控制器快取等）。

```php
use Paheon\MeowBase2\Container;
use Paheon\MeowBase2\Config;
use Paheon\MeowBase2\MeowBase;

$container = new Container();
$meow = new MeowBase($container, $container->get(Config::class), [], false);

$ok = $meow->clearAllCache();
if ($ok) {
    $meow->log->sysLog('Deploy: all MeowBase/Router cache cleared', \Paheon\MeowBase2\SysLog\SysLog::DEBUG);
}
```

## 常用 members（精簡）

- **MeowBase**: `webRun()`, `clearAllCache()`, `getCache()`, `$config`, `$container`, `$log`, `$profiler`, `$action`
- **Container**: `get()`, `singleton()`, `bind()`
- **Config**: `getConfigByPath()`, `setConfigByPath()`, `getConfigByName()`, `$data`

## Public API Reference

### `MeowBase`

| Method / Property | Description |
| :--- | :--- |
| `__construct(Container $container, Config $config, array $localConfig = [], ?bool $webAccess = null)` | 初始化框架、設定、效能分析器、日誌記錄器和 Web 物件。 |
| `clearAllCache(): ?bool` | 清除所有標記為 `MEOWBASE2` 和 `MEOW_ROUTER` 的快取。 |
| `webRun(): void` | 路由、以 `routeInfo` 實例化 Controller、呼叫 `$controller->{$action}()`、套用安全頭，再 `response->send()` 一次。 |
| `getCache(): ?Cache` | `$cache` 仍為 null 時從容器延遲初始化。 |
| `$devMode` (bool) | 開發模式標記 (透過魔術 Getter 存取)。 |
| `$webAccess` (bool) | Web 存取標記 (透過魔術 Getter 存取)。 |
| `$container` (Container) | DI 容器實例 (透過魔術 Getter 存取)。 |
| `$config` (Config) | 設定實例 (透過魔術 Getter 存取)。 |
| `$profiler` (ProfilerInterface) | 效能分析器實例 (透過魔術 Getter 存取)。 |
| `$log` (SysLog) | 系統日誌記錄器實例 (透過魔術 Getter 存取)。 |
| `$cache` (?Cache) | 快取實例 (透過魔術 Getter 存取)。 |
| `$request` (?Request) | HTTP 請求實例 (透過魔術 Getter 存取)。 |
| `$router` (?Router) | 路由器實例 (透過魔術 Getter 存取)。 |
| `$controller` (?Controller) | 已解析的控制器實例 (透過魔術 Getter 存取)。 |
| `$action` (?string) | `webRun()` 設定的 Controller action 方法名。 |
| `$response` (?Response) | HTTP 回應實例 (透過魔術 Getter 存取)。 |

#### Inherited from traits (請參閱 [`Trait.md`](Trait.md))

| Trait | Inherited Members |
| :--- | :--- |
| `PropertyCtrl` | `__get(string $prop): mixed`<br>`__set(string $prop, mixed $value): void`<br>`massGetter(array $propList): mixed`<br>`massSetter(array $propList): array`<br>`getElemByPath(string $prop, string $path = ""): mixed`<br>`setElemByPath(string $prop, string $path, mixed $value): bool`<br>`isTrue(mixed $value, mixed $matchValue = null): bool` |
| `ErrorCtrl` | `throwException(string $message = "", int $code = 0, ?\Throwable $previous = null): void`<br>`$exceptionClass` (string) |
| `EventList` | `registerEvent(string $event, callable $callback): int`<br>`triggerEvent(string $event, mixed $caller = null, array $args = []): ?array`<br>`unregisterEvent(string $event, int $handlerID = 0): bool` |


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
| `initialize(?string $configName = null, ?string $meowDocRoot = null, ?string $meowDataPath = null, ?string $meowAppPath = null): void` | 設定用於載入設定的路徑和常數。 |
| `loadConfig(bool $checkUpdate = false): array|null` | 載入並合併設定。`false` 時即使 PHP 檔較新也使用快取。 |
| `getConfigByName(string $name): array` | 透過名稱取得頂層設定陣列。 |
| `getConfigByPath(string $path): mixed` | 使用斜線分隔的路徑取得設定值 (例如 `MeowBase/debug`)。 |
| `setConfigByPath(string $path, mixed $value): bool` | 使用斜線分隔的路徑設定設定值。 |
| `$data` (array) | 包含完整載入設定陣列的公開屬性。 |
| `$meowDataPath` (string) | `meow-data` 目錄的路徑 (透過魔術 Getter 存取)。 |
| `$meowAppPath` (string) | `meow-app` 目錄的路徑 (透過魔術 Getter 存取)。 |
| `$configPath` (string) | 設定目錄的路徑 (透過魔術 Getter 存取)。 |
| `$configName` (string) | 設定環境的名稱 (透過魔術 Getter 存取)。 |
| `$configFileName` (string) | 快取設定檔的路徑 (透過魔術 Getter 存取)。 |
| `$initialized` (bool) | 設定是否已初始化 (透過魔術 Getter 存取)。 |

#### Inherited from traits (請參閱 [`Trait.md`](Trait.md))

| Trait | Inherited Members |
| :--- | :--- |
| `PropertyCtrl` | `__get(string $prop): mixed`<br>`__set(string $prop, mixed $value): void`<br>`massGetter(array $propList): mixed`<br>`massSetter(array $propList): array`<br>`getElemByPath(string $prop, string $path = ""): mixed`<br>`setElemByPath(string $prop, string $path, mixed $value): bool`<br>`isTrue(mixed $value, mixed $matchValue = null): bool` |


## Config Reference

Core 群組依賴於 `meow-data/config/MeowBase/000-MeowBase.php` 檔案。

當呼叫 `Config->loadConfig()` 時，它會掃描 `meow-data/config/`，將每個子目錄中的所有 PHP 檔案合併為一個陣列，並將結果快取在 `meow-data/cache/config/` 中。

### `000-MeowBase.php`

| Key | Type | Default | Purpose |
| :--- | :--- | :--- | :--- |
| `debug` | bool | `true` | 啟用或停用系統的除錯模式。 |
| `timeZone` | string | `"Asia/Hong_Kong"` | 設定應用程式的預設時區。 |
| `sessionName` | string | `"meow"` | 定義 Session Cookie 的名稱。 |
| `outputBuffer` | bool | `true` | 控制 `MeowBase->webRun()` 是否使用輸出緩衝 (`ob_start()`)。 |
| `htmlHeaderFlush` | bool | `true` | 決定是否在設定標頭後清除 (Flush) 輸出緩衝。 |
| `htmlHeaders` | array | `[...]` | 定義要與回應一起傳送的預設 HTTP 標頭 (例如 `Connection`, `X-Powered-By`, `X-Frame-Options`)。 |
