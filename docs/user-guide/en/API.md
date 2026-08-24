# API — HTTP JSON client and response helpers

[正體中文](../zh-Hant/API.md)

## Design Philosophy

The `JsonAPI` class simplifies HTTP communication in MeowBase2 by providing an integrated wrapper around PHP's `curl` functions. Its design emphasizes convenience and safety, allowing developers to execute standard HTTP methods with minimal boilerplate while natively supporting JSON request bodies, header parsing, and custom API key validation. Furthermore, it supplies utilities for properly formatting JSON responses when MeowBase2 acts as a provider.

## How it works & when to use

`JsonAPI` instances are initialized with a `Url` dependency, a `SysLog` instance for capturing request errors, and an optional configuration array. 

When making requests:
- The `request()` method handles generating the URL, formatting headers, managing cURL options (like timeouts and SSL verification), and parsing out the raw response body versus the response headers.
- Helper methods like `headerToArray()` simplify parsing raw HTTP header strings into associative arrays for straightforward validation (such as checking `http-respond-code`).

When serving responses:
- The `response()` method standardizes sending `Content-Type: application/json` headers, encoding data into JSON format, and gracefully exiting the script.
- Incoming API keys can be matched using `getUserApiKey()` and `compareApiKey()`.

**When to use:**
- **External API consumption:** Making GET/POST requests to third-party endpoints (e.g., RESTful web services).
- **Internal API provision:** Responding to webhook events or frontend AJAX calls where strict JSON output is required.

## Lifecycle

Client request path vs server response path share one constructor:

```text
construct(Url, SysLog, config)
──────────────────────────────
  ├─ Client: request($path, $method, $params, $headers)
  │            → curl_exec → raw header + body
  │            → headerToArray($header) for status / fields
  └─ Server: response($data, $header, $die)
               → header() + echo JSON (+ die)
```

| Step | Who | What |
|------|-----|------|
| Construct | `JsonAPI` | Bind `Url` + `SysLog`; apply config (`apiHost`, timeouts, SSL flags, optional `apiKey`) |
| Outbound | `request()` | Build URL/query or POST body, set cURL opts, return `['header','body']` or `null` on error |
| Parse | `headerToArray()` | Split status line into `http-protocol` / `http-respond-code` / `http-respond-message` |
| Inbound | `response()` | Send Content-Type (or custom headers), JSON-encode arrays, optionally `die(0)` |
| Auth | `setApiKey` / `compareApiKey` | Store SHA-256 of key; compare against **raw** header value from `getallheaders()` |

**Defaults:** `sslVerifyPeer` and `sslVerifyHost` are **`false`**. Enable them for production HTTPS.  
**API key gotcha:** `setApiKey('secret')` stores `hash('sha256', 'secret')`. Outbound `request()` sends that **hash** in the header. `compareApiKey()` compares stored hash === header string as received — a client that sends plaintext `secret` will fail unless it sends the SHA-256 hex digest (or you store/compare consistently).

## Usage

You can use `JsonAPI` directly by instantiating it with `Url` and `SysLog` objects.

```php
use Paheon\MeowBase2\API\JsonAPI;
use Paheon\MeowBase2\Tools\Url;

// Instantiate the API client
$api = new JsonAPI(new Url(), $log, [
    "apiHost" => "https://jsonplaceholder.typicode.com"
]);

// Send an HTTP GET request
$response = $api->request('/posts/1', JsonAPI::METHOD_GET);

// Parse headers and read the body
$headers = JsonAPI::headerToArray($response['header']);
$body = json_decode($response['body'], true);
```

## Examples

### 1. GET an external JSON API

```php
use Paheon\MeowBase2\API\JsonAPI;
use Paheon\MeowBase2\Tools\Url;

$api = new JsonAPI(new Url(), $log, [
    'apiHost' => 'https://jsonplaceholder.typicode.com',
    // Production: set sslVerifyPeer / sslVerifyHost to true
    'sslVerifyPeer' => false,
    'sslVerifyHost' => false,
]);

$response = $api->request('/posts/1', JsonAPI::METHOD_GET);
if ($response === null) {
    echo $api->lastError; // cURL failure logged via SysLog
    return;
}

$headers = JsonAPI::headerToArray($response['header']);
if (($headers['http-respond-code'] ?? '') === '200') {
    $json = json_decode($response['body'], true);
    echo $json['title'] ?? '';
}
```

### 2. POST a payload to an external API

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
    // use $created ...
}
```

### 3. Server-side JSON endpoint with `response()`

```php
use Paheon\MeowBase2\API\JsonAPI;
use Paheon\MeowBase2\Tools\Url;

// Same class as client; no outbound request needed
$api = new JsonAPI(new Url(), $log);

$payload = ['ok' => true, 'items' => [1, 2, 3]];
// Sends Content-Type: application/json, echoes JSON, then die(0)
$api->response($payload);
```

### 4. API key compare — SHA-256 store vs raw header

```php
use Paheon\MeowBase2\API\JsonAPI;
use Paheon\MeowBase2\Tools\Url;

$api = new JsonAPI(new Url(), $log, [
    'apiKey' => 'my-plain-secret',           // stored as SHA-256 hex
    'apiKeyHeader' => 'x-api-key',
]);

// Client A (this JsonAPI as caller): request() attaches the HASHED key
$remote = new JsonAPI(new Url(), $log, [
    'apiHost' => 'https://api.example.com',
    'apiKey' => 'my-plain-secret',
]);
$remote->request('/secure', JsonAPI::METHOD_GET); // header value = hash('sha256', ...)

// Server B: compareApiKey() reads raw header and compares to stored hash
if (!$api->compareApiKey()) {
    $api->response(['error' => 'unauthorized'], 'Content-Type: application/json', true);
}
// Expect clients to send the same SHA-256 digest JsonAPI would send — not the plaintext.
```

### 5. Parse raw headers with `headerToArray`

```php
$rawHeader = "HTTP/1.1 200 OK\nContent-Type: application/json\n";
$parsed = JsonAPI::headerToArray($rawHeader);

if (($parsed['http-respond-code'] ?? null) === '200') {
    // Process response...
}
```

## Common members (concise)

- `request()`: Executes an HTTP request via cURL and returns the header and body.
- `headerToArray()`: Parses raw HTTP response headers into an associative array.
- `response()`: Sends an HTTP header, outputs JSON-encoded data, and typically exits execution.
- `setApiHost()`, `setApiKey()`: Configure runtime variables for API targets and authentication.

## Public API Reference

| Method / Property | Description |
| :--- | :--- |
| `__construct(Url $url, SysLog $log, array $config = [])` | Initializes the client. |
| `setApiHost(string $apiHost): void` | Sets the API host string and instantiates the internal `Url` object. |
| `setApiKey(?string $apiKey): void` | Sets the API key. Note: Non-null keys are hashed using SHA-256. |
| `compareApiKey(): bool` | Compares the incoming request's API key header against the stored SHA-256 hashed key. |
| `getUserApiKey(): ?string` | Retrieves the API key sent by the client from `getallheaders()`. |
| `static headerToArray(string $header, bool $decode = true): array` | Converts an HTTP header string to an array. Parses the status line to extract protocol, response code, and message. |
| `response(string\|array $data = [], string\|array $header = 'Content-Type: application/json', bool $die = true): void` | Sends the specified header(s), outputs the encoded data, and executes `die(0)` if `$die` is true. |
| `request(string $path = '', string $method = self::METHOD_GET, string\|array $params = "", string\|array $headers = [], bool $useRawParams = false): ?array` | Performs the HTTP request. Returns an array with `header` and `body` keys. On cURL errors, it returns `null`, sets `$lastError`, and logs the error. It only throws an exception if `$useException` is true. |

*Properties accessible via [PropertyCtrl](../en/Trait.md#propertyctrl) read-only access (protected properties):*
- `$apiHost`, `$apiURL`, `$apiKey`, `$apiKeyHeader`, `$userAgent`, `$timeout`, `$maxRetry`, `$encoding`, `$followLocation`, `$httpVersion`, `$sslVerifyPeer`, `$sslVerifyHost`

#### Constants

- **`METHOD_*`**: `METHOD_GET`, `METHOD_POST`, `METHOD_PUT`, `METHOD_DELETE`, `METHOD_PATCH`, `METHOD_OPTIONS`, `METHOD_HEAD`, `METHOD_CONNECT`, `METHOD_TRACE`, `METHOD_MERGE`
- **`TYPE_*`**: `TYPE_JSON`, `TYPE_XML`, `TYPE_HTML`, `TYPE_TEXT`, `TYPE_CSV`, `TYPE_PDF`, `TYPE_ZIP`, `TYPE_FORM_MULTIPART`, etc.
- **`DEFAULT_API_KEY_HEADER`**: `'x-api-key'`

#### Inherited from traits (see [`Trait.md`](Trait.md))

| Trait | Member | Type | Description |
| :--- | :--- | :--- | :--- |
| [ErrorCtrl](../en/Trait.md#errorctrl) | `throwException()` | Method | Throws an exception if `$useException` is true. |
| [ErrorCtrl](../en/Trait.md#errorctrl) | `$exceptionClass` | Property (Public) | The class name of the exception to throw. |
| [ErrorCtrl](../en/Trait.md#errorctrl) | `$lastError` | Property (Protected) | The last error message (accessible read-only via `PropertyCtrl` `__get()`). |
| [PropertyCtrl](../en/Trait.md#propertyctrl) | `__get()` | Method | Magic method providing read-only access to protected properties. |

## Config Reference

There is no dedicated configuration file for `JsonAPI`. Rather, configuration is passed dynamically to the constructor.

| Configuration Key | Type | Default | Description |
| :--- | :--- | :--- | :--- |
| `apiHost` | `string` | `""` | The base URL of the remote API. |
| `apiKey` | `?string` | `null` | Optional API key to append to requests (hashed locally for verification). |
| `apiKeyHeader` | `string` | `"x-api-key"` | Header name used to send/receive the API key. |
| `userAgent` | `string` | `null` | The user agent string passed during requests. |
| `timeout` | `int` | `30` | Request timeout duration in seconds. |
| `maxRetry` | `int` | `10` | Maximum redirection limit for curl (`CURLOPT_MAXREDIRS`). |
| `encoding` | `string` | `""` | Character encoding behavior (`CURLOPT_ENCODING`). |
| `followLocation` | `bool` | `true` | Follow `Location:` redirects during requests. |
| `httpVersion` | `mixed` | `CURL_HTTP_VERSION_1_1` | The designated curl HTTP version enum. |
| `sslVerifyPeer` | `bool` | `false` | Whether to verify the SSL peer (`CURLOPT_SSL_VERIFYPEER`). |
| `sslVerifyHost` | `bool` | `false` | Whether to verify the SSL host (`CURLOPT_SSL_VERIFYHOST`). |
