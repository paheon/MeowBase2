# HTML (Request & Response) — HTTP 請求與回應處理

[English](../en/HTML.md)

## 設計理念 (Design Philosophy)

`HTML` 命名空間為 PHP 的全域 HTTP 狀態（如 `$_SERVER`、`getallheaders()`）與輸出機制（如 `header()`、`echo`）提供了一個乾淨且物件導向的抽象層。
- `Request` 將伺服器變數標準化為一致的 `info` 陣列，並提供 URL、路徑與查詢字串的輔助方法。
- `Response` 根據輸出類型（HTML、JSON、檔案、重定向）準備標頭與主體，並處理實際傳送給客戶端的過程。

## 運作原理及應用場景 (How it works & when to use)

當 `MeowBase` 實例化並啟用 Web 存取（`$webAccess = true`）時，會自動建立 `$meow->request` 與 `$meow->response`。
- 使用 `Request` 來讀取傳入的 HTTP 資料（如 Method、Host、Path、Query string、IP 位址）。
- 使用 `Response` 來建構傳出的內容（如狀態碼、內容類型、標頭、主體），並呼叫 `send()` 將其輸出至客戶端。

這些物件與 [Router](Router.md) 緊密整合，Router 使用 `Request` 來比對路由，並透過 `Response` 來傳遞處理程序的輸出結果。

## 生命週期概覽 (Lifecycle)

當 `webAccess` 為 true 時，HTTP 物件在建構期建立；實際送出則在 `MeowBase::webRun()` 完成。

```text
Bootstrap (webAccess = true)
────────────────────────────
1. Request  ← Container::get(Request::class)   // 讀取 $_SERVER / headers
2. Router   ← new Router($meow, config)
3. Response ← new Response($meow)              // 預設 TYPE_HTML

MeowBase::webRun()
───────────────
4. onBeforeRouting → Router::route() → {controller, action, routeInfo}
5. onAfterRouting
6. onBeforeController → new $controller($meow, $routeInfo) → $controller->{$action}()
      └─ 設定 response->content / headers / statusCode
7. onAfterController
8. onBeforeResponse → SecurityHeaders::apply() → response->send()
9. onAfterResponse
```

| 步驟 | 誰做 | 做什麼 |
|------|------|--------|
| 建立 Request | `MeowBase` 建構子 | 將 Method、Host、Uri、Query、Remote-Ip 標準化進 `info` |
| 建立 Response | `MeowBase` 建構子 | 從 `MeowBase` 設定載入預設標頭。`setContentType()` 依 `outputType` 設定 MIME。`$contentType` 參數沒有使用。 |
| 讀取輸入 | Controller / RouteHandler | `info['Method']`、`getPath()`、`getURL()`、`getQuery()`、`getRawBody()`、`getJson()`、`getPost()`、`getFiles()`、`input()` |
| 組裝輸出 | `Controller::run()` | 設定 `content`、`statusCode`、`header`，或回傳 typed `Response` |
| 送出 | `MeowBase::webRun()` | `onBeforeResponse` 之後套用 `SecurityHeaders`，再呼叫 `response->send()` |
| 之後 | `onAfterResponse` | 計量 / 清理 |

CLI 且 `webAccess = false` 時：`$meow->request` 與 `$meow->response` 為 `null`。測試可傳 `webAccess: true`，或獨立使用 `new Request()` / `new Response($meow, …)`。

## 使用說明 (Usage)

透過 `MeowBase` 實例存取這些物件：

```php
$request = $meow->request;
$method = $request->info['Method'] ?? 'GET';
$path = $request->getPath();
$params = $request->getQuery(); // 查詢字串參數

$response = $meow->response;
$response->statusCode = 200;
$response->content = "Hello World";
$response->send();
```

可在 controller／response 前後掛鉤（見 [Core](Core.md)）：

```php
$meow->registerEvent('onBeforeController', static function (MeowBase $meow): void {
    // 可選：在 controller->run() 前做驗證／記錄
});
$meow->registerEvent('onBeforeResponse', static function (MeowBase $meow): void {
    // 可選：在 MeowBase 呼叫 response->send() 前調整標頭
});
```

若需獨立使用（例如在測試或模擬 Web 請求的 CLI 腳本中）：

```php
use Paheon\MeowBase2\HTML\Request;
use Paheon\MeowBase2\HTML\Response;

$request = new Request(); // 從當前的 $_SERVER 讀取
$response = new Response($meow, Response::TYPE_JSON);
```

## 應用例子 (Examples)

### 1. 讀取 method、URL 與查詢參數

```php
$request = $meow->request;

$method = $request->info['Method'] ?? 'GET';
$host = $request->info['Host'] ?? '';
$ip = $request->info['Remote-Ip'] ?? ''; // 支援 proxy / Cloudflare

$path = $request->getPath();           // 例如 "/demo/path"
$query = $request->getQuery();         // 例如 ["foo" => "bar"]
$fullUrl = $request->getURL(true);     // 含查詢字串
```

### 2. 以假的 `$_SERVER` 獨立建立 Request（測試）

與 `demo.php` Test 21 相同：

```php
$backup = $_SERVER;
$_SERVER = array_merge($_SERVER, [
    'REQUEST_SCHEME' => 'https',
    'HTTP_HOST' => 'example.com',
    'SERVER_PORT' => '443',
    'REQUEST_URI' => '/demo/path?foo=bar&n=1',
    'QUERY_STRING' => 'foo=bar&n=1',
    'REQUEST_METHOD' => 'GET',
]);
$request = new Request();
$_SERVER = $backup;

echo $request->getPath();              // /demo/path
echo $request->getQuery()['foo'];      // bar
echo $request->getURL(true);           // https://example.com:443/demo/path?foo=bar&n=1
```

### 3. 使用 `TYPE_JSON_ENCODE` 輸出 JSON API

```php
use Paheon\MeowBase2\HTML\Response;

$response = new Response($meow, Response::TYPE_JSON_ENCODE);
// TYPE_JSON_ENCODE 會在 send() 內對 content 執行 json_encode()
$response->content = ['status' => 'ok', 'data' => 123];
$response->statusCode = 201;
$response->header = array_merge($response->header ?? [], ['X-Custom' => 'Value']);
$response->send();
```

> **備註：** `TYPE_JSON` 原樣輸出內容（適合已編碼字串）；`TYPE_JSON_ENCODE` 會代你編碼陣列/物件。

用 `$meow->request->getJson()` 讀 JSON 請求正文。表單欄位用 `$meow->request->getPost('title')`。`input('title')` 先查 query，再 POST，再 JSON。

### 4. Controller 設定 HTML；由 `MeowBase::webRun()` 送出

```php
use Paheon\MeowBase2\Controller\Controller;
use Paheon\MeowBase2\HTML\Response;
use Paheon\MeowBase2\MeowBase;
use Paheon\MeowBase2\Router\Handler\ExactRouteHandler;
use Paheon\MeowBase2\Router\Middleware;

final class HomeController extends Controller {
    public function run(): Response {
        $this->meow->response->content = '<h1>Hello</h1>';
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
$meow->registerEvent('onBeforeResponse', static function (MeowBase $meow): void {
    // 可選：在 MeowBase 呼叫 response->send() 前調整標頭
});
$meow->webRun();
```

### 5. 重定向與檔案下載

```php
// 重定向
$redirect = new Response($meow, Response::TYPE_REDIRECT);
$redirect->content = 'https://example.com/login';
$redirect->send(); // 設定 Location 標頭

// 檔案下載。fileName 是空的會停在 "Missing file name"。
$file = new Response($meow, Response::TYPE_FILE);
$file->fileName = './storage/report.csv';
$file->send();
```

## 常用 members（精簡）

**Request:**
- `info`: 標準化伺服器變數的陣列。
- `getPath()`: 回傳 URL 路徑（僅路徑部分）。
- `getQuery()`: 回傳解析後的查詢字串陣列。
- `getRawBody()` / `getJson()` / `getPost()` / `getFiles()` / `input()`: 讀取原始正文、JSON 正文、POST 欄位、上傳檔，以及從 query、POST 或 JSON 取出一個欄位。

**Response:**
- `TYPE_HTML`, `TYPE_JSON`, `TYPE_FILE`, `TYPE_REDIRECT`: 輸出類型常數。
- `content`: 回應的主體內容。
- `statusCode`: HTTP 狀態碼（預設為 200）。
- `send()`: 輸出標頭與內容。

## Public API Reference

### `Paheon\MeowBase2\HTML\Request`

Uses: [PropertyCtrl](Trait.md)

| Method / Property | Type | Description |
| :--- | :--- | :--- |
| `__construct()` | `void` | 從 `getallheaders()` 與 `$_SERVER` 初始化請求資訊。`Remote-Ip` 一開始是 `REMOTE_ADDR`。 |
| `applyTrustedProxies(array $trusted)` | `void` | 只有 `REMOTE_ADDR` 在 `$trusted` 裡時，才用轉發的客戶端位址取代 `Remote-Ip`。 |
| `getPath(bool $withQuery = false)` | `string` | 回傳純 URL 路徑。（注意：`$withQuery` 僅決定底層 URL 產生時是否包含查詢字串，但 `getPath()` 回傳的結果一定會將其過濾掉。） |
| `getURL(bool $withQuery = false)` | `string` | 回傳完整 URL，可選擇包含查詢字串。若 `Host` 已含連接埠，不會再附加 `SERVER_PORT`。 |
| `getQuery()` | `array` | 回傳解析後的查詢字串關聯陣列。 |
| `getRawBody()` | `string` | 回傳原始正文。`php://input` 只讀一次。 |
| `setRawBody(string $body)` | `void` | 取代已快取的原始正文。 |
| `getJson()` | `?array` | 把原始正文解成 JSON 陣列或物件。 |
| `getPost(?string $name = null, mixed $default = null)` | `mixed` | 一個 POST 欄位，或整個 `$_POST`。 |
| `getFiles()` | `array` | `$_FILES` 上傳對照。 |
| `input(string $name, mixed $default = null)` | `mixed` | 先查 query，再 POST，再 JSON。 |
| `__toString()` | `string` | 回傳 JSON 格式的 `info` 陣列字串。 |
| `info` | `array` | *(via PropertyCtrl)* 標準化伺服器變數（例如 `Method`、`Host`、`Remote-Ip`）。 |
| `url` | `?string` | *(via PropertyCtrl)* 快取的完整 URL（不含查詢字串）。 |
| `urlWithQuery` | `?string` | *(via PropertyCtrl)* 快取的完整 URL（含查詢字串）。 |
| `queryList` | `?array` | *(via PropertyCtrl)* 快取的解析後查詢陣列。 |

#### Inherited from traits (see [`Trait.md`](Trait.md))

| Trait | Inherited Members |
| :--- | :--- |
| `PropertyCtrl` | `__get(string $prop): mixed`<br>`__set(string $prop, mixed $value): void`<br>`massGetter(array $propList): mixed`<br>`massSetter(array $propList): array`<br>`getElemByPath(string $prop, string $path = ""): mixed`<br>`setElemByPath(string $prop, string $path, mixed $value): bool`<br>`isTrue(mixed $value, mixed $matchValue = null): bool` |

### `Paheon\MeowBase2\HTML\Response`

Uses: [PropertyCtrl](Trait.md), [ErrorCtrl](Trait.md)

| Method / Property | Type | Description |
| :--- | :--- | :--- |
| `__construct(MeowBase $meow, string $outputType = self::TYPE_HTML, ?string $contentType = null, ?string $charset = 'utf-8')` | `void` | 儲存 `outputType` 與字元集。MIME 由 `setContentType($outputType)` 決定。`$contentType` 參數沒有使用。 |
| `send(array $header = [], mixed $content = null, int $statusCode = self::STATUS_NOT_DEFINED, ?string $statusCodeMessage = null)` | `bool` | 準備並傳送標頭與內容給客戶端。副作用 (Side effects)：會觸發事件（`onResponseSendBegin`, `onResponseSendAfterPrepare`, `onResponseSendEnd`）、修改 PHP `header()`、視設定清除輸出緩衝區（`ob_flush`, `ob_end_flush`）、輸出內容（`echo`），並將 `sendOut` 屬性設為 `true`。成功回傳 `true`，失敗回傳 `false`。 |
| `TYPE_HTML` | `string` | Constant: `'html'` |
| `TYPE_JSON` | `string` | Constant: `'json'` |
| `TYPE_JSON_ENCODE` | `string` | Constant: `'json/encoded'` |
| `TYPE_REDIRECT` | `string` | Constant: `'redirect'` |
| `TYPE_FILE` | `string` | Constant: `'file'` |
| `TYPE_RAW` | `string` | Constant: `'raw'` |
| `STATUS_NOT_DEFINED` | `int` | Constant: `0` |
| `CACHE_MAX_AGE` | `int` | Constant: `31536000` |
| `meow` | `MeowBase` | *(via PropertyCtrl)* MeowBase 實例。 **(唯讀)** |
| `outputType` | `string` | *(via PropertyCtrl)* 輸出類型（例如 `TYPE_HTML`）。可寫。`send()` 會再依這個值呼叫 `setContentType()`。 |
| `header` | `array` | *(via PropertyCtrl)* 欲傳送的 HTTP 標頭。 |
| `content` | `mixed` | *(via PropertyCtrl)* 回應的主體內容。 |
| `fileName` | `?string` | *(via PropertyCtrl)* 用於 `TYPE_FILE` 回應的檔案路徑。 |
| `forceDownload` | `bool` | *(via PropertyCtrl)* 若為 true，設定標頭以強制下載檔案。 |
| `readFromFile` | `bool` | *(via PropertyCtrl)* 若為 true，將 `fileName` 視為原始內容而非檔案路徑。 |
| `contentType` | `?string` | *(via PropertyCtrl)* `setContentType()` 寫入的 MIME。可寫。`denyWrite` 只有 `meow`。 |
| `charset` | `?string` | *(via PropertyCtrl)* 字元集（例如 `'utf-8'`）。 |
| `statusCode` | `int` | *(via PropertyCtrl)* HTTP 狀態碼（預設為 200）。 |
| `statusCodeMessage` | `?string` | *(via PropertyCtrl)* 自訂 HTTP 狀態訊息。 |
| `sendOut` | `bool` | *(via PropertyCtrl)* 若 `send()` 成功執行則為 true。 |

#### Inherited from traits (see [`Trait.md`](Trait.md))

| Trait | Inherited Members |
| :--- | :--- |
| `PropertyCtrl` | `__get(string $prop): mixed`（可讀取 `$lastError`）<br>`__set(string $prop, mixed $value): void`<br>`massGetter(array $propList): mixed`<br>`massSetter(array $propList): array`<br>`getElemByPath(string $prop, string $path = ""): mixed`<br>`setElemByPath(string $prop, string $path, mixed $value): bool`<br>`isTrue(mixed $value, mixed $matchValue = null): bool` |
| `ErrorCtrl` | `throwException(string $message = "", int $code = 0, ?\Throwable $previous = null): void`<br>`$exceptionClass` (string) |

## Config Reference

`HTML` (Request/Response) 沒有專屬的設定檔。

然而，`Response` 會從核心的 `MeowBase` 設定中讀取特定的鍵值：

### `meow-data/config/MeowBase/000-MeowBase.php`

| Key | Type | Default | Purpose |
| :--- | :--- | :--- | :--- |
| `htmlHeaders.default` | array | `["Connection" => "Keep-Alive", "X-Powered-By" => "Meow", ...]` | 合併至所有回應的預設標頭。 |
| `htmlHeaders.html` | array | `[]` | 針對 `TYPE_HTML` 額外合併的標頭。 |
| `htmlHeaders.json` | array | `[]` | 針對 `TYPE_JSON` 與 `TYPE_JSON_ENCODE` 額外合併的標頭。 |
| `htmlHeaders.file` | array | `[]` | 針對 `TYPE_FILE` 額外合併的標頭。 |
| `htmlHeaders.raw` | array | `[]` | 針對 `TYPE_RAW` 額外合併的標頭。 |
| `htmlHeaderFlush` | bool | `true` | 若為 true，則在標頭傳送後、輸出內容前，立即清除輸出緩衝區 (`ob_flush`)。 |
