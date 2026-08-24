# API — HTTP JSON 請求與回應助手

[English](../en/API.md)

## 設計理念 (Design Philosophy)

`JsonAPI` 類別透過封裝 PHP 內建的 `curl` 函式，簡化了 MeowBase2 中的 HTTP 請求和回傳。此設計著重於便利性與安全性，使開發者能以最少的程式碼執行標準 HTTP methods，並原生支援 JSON 請求、標頭（header）解析以及自訂 API Key 的驗證。此外，當 MeowBase2 作為服務端時，此類別亦提供標準化輸出 JSON 回應的實用工具。

## 運作原理及應用場景 (How it works & when to use)

初始化 `JsonAPI` 執行個體時，必須注入 `Url` 及 `SysLog`（用以記錄請求過程中的錯誤），並可選擇性提供設定陣列。

當發送請求時：
- `request()` 方法負責組成 URL、處理標頭、管理 cURL 設定（如：超時 timeout、SSL 驗證），並分離回傳結果的 header 和 body。
- 輔助方法 `headerToArray()` 可將原始的 HTTP header 字串解析為關聯陣列（associative array），以便進行驗證（例如確認 `http-respond-code` 是否為 200）。

當回傳資料時：
- `response()` 方法能標準化地傳送 `Content-Type: application/json` 標頭，自動將資料進行 JSON 編碼，並優雅地結束執行（graceful exit）。
- 當作為 API 端點接收外部資料時，可以使用 `getUserApiKey()` 與 `compareApiKey()` 比對客戶端傳來的 API Key。

**應用場景 (When to use):**
- **呼叫外部 API:** 需要對第三方服務點發送 GET/POST 請求時（如 RESTful Web Services）。
- **提供內部 API:** 用於回應 Webhook 事件或前端 AJAX 呼叫，嚴格要求標準 JSON 輸出格式時。

## 生命週期概覽 (Lifecycle)

客戶端請求與伺服端回應共用同一個建構子：

```text
construct(Url, SysLog, config)
──────────────────────────────
  ├─ Client: request($path, $method, $params, $headers)
  │            → curl_exec → 原始 header + body
  │            → headerToArray($header) 解析狀態碼／欄位
  └─ Server: response($data, $header, $die)
               → header() + echo JSON（可選 die）
```

| 步驟 | 誰做 | 做什麼 |
|------|------|--------|
| 建構 | `JsonAPI` | 綁定 `Url` + `SysLog`；套用設定（`apiHost`、timeout、SSL、可選 `apiKey`） |
| 對外請求 | `request()` | 組成 URL／查詢或 POST body、設定 cURL，回傳 `['header','body']`；錯誤時 `null` |
| 解析 | `headerToArray()` | 將 status line 拆成 `http-protocol`／`http-respond-code`／`http-respond-message` |
| 對內回應 | `response()` | 送出 Content-Type（或自訂 headers）、陣列轉 JSON，可選 `die(0)` |
| 驗證 | `setApiKey`／`compareApiKey` | 儲存 key 的 SHA-256；與 `getallheaders()` 讀到的**原始** header 字串比對 |

**預設：** `sslVerifyPeer` 與 `sslVerifyHost` 皆為 **`false`**。正式環境 HTTPS 請改為啟用。  
**API key 注意：** `setApiKey('secret')` 會存成 `hash('sha256', 'secret')`。對外 `request()` 會在 header 送出這個**雜湊值**。`compareApiKey()` 比的是「已雜湊的儲存值 === 收到的 header 字串」——客戶端若送明文 `secret` 會失敗，除非送出 SHA-256 hex（或雙方約定一致的比對方式）。

## 使用說明 (Usage)

您可以實例化 `Url` 與 `SysLog` 並將其傳入來使用 `JsonAPI`。

```php
use Paheon\MeowBase2\API\JsonAPI;
use Paheon\MeowBase2\Tools\Url;

// 初始化 API 客戶端
$api = new JsonAPI(new Url(), $log, [
    "apiHost" => "https://jsonplaceholder.typicode.com"
]);

// 發送 HTTP GET 請求
$response = $api->request('/posts/1', JsonAPI::METHOD_GET);

// 解析 headers 與讀取 body
$headers = JsonAPI::headerToArray($response['header']);
$body = json_decode($response['body'], true);
```

## 應用例子 (Examples)

### 1. GET 外部 JSON API

```php
use Paheon\MeowBase2\API\JsonAPI;
use Paheon\MeowBase2\Tools\Url;

$api = new JsonAPI(new Url(), $log, [
    'apiHost' => 'https://jsonplaceholder.typicode.com',
    // 正式環境：請將 sslVerifyPeer / sslVerifyHost 設為 true
    'sslVerifyPeer' => false,
    'sslVerifyHost' => false,
]);

$response = $api->request('/posts/1', JsonAPI::METHOD_GET);
if ($response === null) {
    echo $api->lastError; // cURL 失敗會經 SysLog 記錄
    return;
}

$headers = JsonAPI::headerToArray($response['header']);
if (($headers['http-respond-code'] ?? '') === '200') {
    $json = json_decode($response['body'], true);
    echo $json['title'] ?? '';
}
```

### 2. POST payload 到外部 API

```php
$postData = [
    'title' => 'MeowBase JsonAPI demo',
    'body'  => 'Test body content',
    'userId'=> 1,
];

$response = $api->request('/posts', JsonAPI::METHOD_POST, $postData);
$headers = JsonAPI::headerToArray($response['header'] ?? '');

if (in_array($headers['http-respond-code'] ?? '', ['200', '201'], true)) {
    $created = json_decode($response['body'], true);
    // 使用 $created ...
}
```

### 3. 伺服端 JSON 端點：`response()`

```php
use Paheon\MeowBase2\API\JsonAPI;
use Paheon\MeowBase2\Tools\Url;

// 與客戶端同一個類別；不需對外 request
$api = new JsonAPI(new Url(), $log);

$payload = ['ok' => true, 'items' => [1, 2, 3]];
// 送出 Content-Type: application/json、輸出 JSON，然後 die(0)
$api->response($payload);
```

### 4. API key 比對 — SHA-256 儲存 vs 原始 header

```php
use Paheon\MeowBase2\API\JsonAPI;
use Paheon\MeowBase2\Tools\Url;

$api = new JsonAPI(new Url(), $log, [
    'apiKey' => 'my-plain-secret',           // 內部存成 SHA-256 hex
    'apiKeyHeader' => 'x-api-key',
]);

// 客戶端 A（此 JsonAPI 當呼叫端）：request() 會附上「雜湊後」的 key
$remote = new JsonAPI(new Url(), $log, [
    'apiHost' => 'https://api.example.com',
    'apiKey' => 'my-plain-secret',
]);
$remote->request('/secure', JsonAPI::METHOD_GET); // header 值 = hash('sha256', ...)

// 伺服端 B：compareApiKey() 讀原始 header，與已雜湊的儲存值比對
if (!$api->compareApiKey()) {
    $api->response(['error' => 'unauthorized'], 'Content-Type: application/json', true);
}
// 客戶端應送出與 JsonAPI 相同的 SHA-256 digest，而非明文。
```

### 5. 用 `headerToArray` 解析原始 headers

```php
$rawHeader = "HTTP/1.1 200 OK\nContent-Type: application/json\n";
$parsed = JsonAPI::headerToArray($rawHeader);

if (($parsed['http-respond-code'] ?? null) === '200') {
    // 處理回應內容...
}
```

## 常用 members（精簡）

- `request()`: 透過 cURL 執行 HTTP 請求，並回傳包含 header 與 body 的陣列。
- `headerToArray()`: 將 HTTP 回傳的原始 headers 字串轉換為關聯陣列。
- `response()`: 傳送 HTTP headers、輸出經 JSON 編碼後的資料，並通常停止程式執行。
- `setApiHost()`, `setApiKey()`: 設定執行時期的目標 API 主機與認證密鑰。

## Public API Reference

| 方法 / 屬性 | 說明 |
| :--- | :--- |
| `__construct(Url $url, SysLog $log, array $config = [])` | 初始化客戶端。 |
| `setApiHost(string $apiHost): void` | 設定 API 主機字串，並實例化內部的 `Url` 物件。 |
| `setApiKey(?string $apiKey): void` | 設定 API key。注意：非空（non-null）的 key 會在內部以 SHA-256 進行雜湊處理。 |
| `compareApiKey(): bool` | 檢查傳入的請求 API key 標頭是否與系統儲存的 SHA-256 雜湊金鑰相符。 |
| `getUserApiKey(): ?string` | 從 `getallheaders()` 之中擷取由客戶端發送的 API key。 |
| `static headerToArray(string $header, bool $decode = true): array` | 將 HTTP header 字串解析成陣列，能從 HTTP status line 提取出協定（protocol）、回應碼（respond-code）及訊息。 |
| `response(string\|array $data = [], string\|array $header = 'Content-Type: application/json', bool $die = true): void` | 發送指定的 header、輸出編碼過的資料。若 `$die` 為 true 則執行 `die(0)`。 |
| `request(string $path = '', string $method = self::METHOD_GET, string\|array $params = "", string\|array $headers = [], bool $useRawParams = false): ?array` | 執行 HTTP 請求。會回傳包含 `header` 及 `body` 的陣列。若發生 cURL 錯誤，會回傳 `null`、設定 `$lastError` 並記錄錯誤。只有在 `$useException` 為 true 時才會丟出例外狀況。 |

*可透過 [PropertyCtrl](../zh-Hant/Trait.md#propertyctrl) 唯讀存取的受保護屬性（protected properties）:*
- `$apiHost`, `$apiURL`, `$apiKey`, `$apiKeyHeader`, `$userAgent`, `$timeout`, `$maxRetry`, `$encoding`, `$followLocation`, `$httpVersion`, `$sslVerifyPeer`, `$sslVerifyHost`

#### 常數 (Constants)

- **`METHOD_*`**: `METHOD_GET`, `METHOD_POST`, `METHOD_PUT`, `METHOD_DELETE`, `METHOD_PATCH`, `METHOD_OPTIONS`, `METHOD_HEAD`, `METHOD_CONNECT`, `METHOD_TRACE`, `METHOD_MERGE`
- **`TYPE_*`**: `TYPE_JSON`, `TYPE_XML`, `TYPE_HTML`, `TYPE_TEXT`, `TYPE_CSV`, `TYPE_PDF`, `TYPE_ZIP`, `TYPE_FORM_MULTIPART`, 等等。
- **`DEFAULT_API_KEY_HEADER`**: `'x-api-key'`

#### Inherited from traits (see [`Trait.md`](Trait.md))

| Trait | 成員 (Member) | 類型 (Type) | 說明 (Description) |
| :--- | :--- | :--- | :--- |
| [ErrorCtrl](../zh-Hant/Trait.md#errorctrl) | `throwException()` | 方法 (Method) | 若 `$useException` 為 true，則丟出例外狀況。 |
| [ErrorCtrl](../zh-Hant/Trait.md#errorctrl) | `$exceptionClass` | 屬性 (Public) | 要丟出的例外狀況類別名稱。 |
| [ErrorCtrl](../zh-Hant/Trait.md#errorctrl) | `$lastError` | 屬性 (Protected) | 最後一次的錯誤訊息（可透過 `PropertyCtrl` 的 `__get()` 唯讀存取）。 |
| [PropertyCtrl](../zh-Hant/Trait.md#propertyctrl) | `__get()` | 方法 (Method) | 提供受保護屬性唯讀存取的魔術方法。 |

## Config Reference

`JsonAPI` 沒有專屬的設定檔，設定值是以陣列格式於動態傳入建構子。

| Configuration Key | 型別 | 預設值 | 說明 |
| :--- | :--- | :--- | :--- |
| `apiHost` | `string` | `""` | 遠端 API 的主機 URL。 |
| `apiKey` | `?string` | `null` | 附加至請求的可選 API 金鑰（在本地雜湊以供驗證）。 |
| `apiKeyHeader` | `string` | `"x-api-key"` | 接收或傳送 API key 所使用的 Header 名稱。 |
| `userAgent` | `string` | `null` | 請求所夾帶的 User Agent 字串。 |
| `timeout` | `int` | `30` | 請求的最大超時時間（秒）。 |
| `maxRetry` | `int` | `10` | curl 的最大重導向次數限制 (`CURLOPT_MAXREDIRS`)。 |
| `encoding` | `string` | `""` | 字元編碼處理行為 (`CURLOPT_ENCODING`)。 |
| `followLocation` | `bool` | `true` | 是否跟隨回應中出現的 `Location:` 重導向。 |
| `httpVersion` | `mixed` | `CURL_HTTP_VERSION_1_1` | 系統指定的 curl HTTP 版本常數。 |
| `sslVerifyPeer` | `bool` | `false` | 是否驗證 SSL Peer (`CURLOPT_SSL_VERIFYPEER`)。 |
| `sslVerifyHost` | `bool` | `false` | 是否驗證 SSL Host (`CURLOPT_SSL_VERIFYHOST`)。 |
