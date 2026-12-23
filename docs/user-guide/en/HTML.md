# HTML (Request & Response) — HTTP context and output delivery

[正體中文](../zh-Hant/HTML.md)

## Design Philosophy

The `HTML` namespace provides a clean, object-oriented abstraction over PHP's global HTTP state (`$_SERVER`, `getallheaders()`) and output mechanisms (`header()`, `echo`).
- `Request` normalizes server variables into a consistent `info` array and exposes URL/path/query helpers.
- `Response` prepares headers and body by output type (HTML, JSON, file, redirect) and handles the actual delivery to the client.

## How it works & when to use

When `MeowBase` is instantiated with web access enabled (`$webAccess = true`), it automatically creates `$meow->request` and `$meow->response`. 
- Use `Request` to read incoming HTTP data (Method, Host, Path, Query string, IP addresses).
- Use `Response` to build the outgoing payload (status code, content type, headers, body) and call `send()` to flush it to the client.

These objects are tightly integrated with the [Router](Router.md), which uses `Request` to match routes and `Response` to deliver the handler's output.

## Lifecycle

HTTP objects are created in the constructor when `webAccess` is true; delivery happens later in `MeowBase::webRun()`.

```text
Bootstrap (webAccess = true)
────────────────────────────
1. Request  ← Container::get(Request::class)   // reads $_SERVER / headers
2. Router   ← new Router($meow, config)
3. Response ← new Response($meow)              // default TYPE_HTML

MeowBase::webRun()
───────────────
4. onBeforeRouting → Router::route() → {controller, action, routeInfo}
5. onAfterRouting
6. onBeforeController → new $controller($meow, $routeInfo) → $controller->{$action}()
      └─ set response->content / headers / statusCode
7. onAfterController
8. onBeforeResponse → SecurityHeaders::apply() → response->send()
9. onAfterResponse
```

| Step | Who | What |
|------|-----|------|
| Create Request | `MeowBase` ctor | Normalize Method, Host, Uri, Query, Remote-Ip into `info` |
| Create Response | `MeowBase` ctor | Default headers from `MeowBase` config. `setContentType()` sets the MIME type from `outputType`. The `$contentType` argument is unused. |
| Read input | Controller / RouteHandler | `info['Method']`, `getPath()`, `getURL()`, `getQuery()`, `getRawBody()`, `getJson()`, `getPost()`, `getFiles()`, `input()` |
| Build output | `Controller::run()` | Set `content`, `statusCode`, `header`, or return typed `Response` |
| Send | `MeowBase::webRun()` | After `onBeforeResponse`, applies `SecurityHeaders`, then calls `response->send()` |
| After | `onAfterResponse` | Metrics / cleanup |

CLI with `webAccess = false`: `$meow->request` and `$meow->response` stay `null`. For tests, pass `webAccess: true` or `new Request()` / `new Response($meow, …)` standalone.

## Usage

Access the objects via the `MeowBase` instance:

```php
$request = $meow->request;
$method = $request->info['Method'] ?? 'GET';
$path = $request->getPath();
$params = $request->getQuery(); // query-string params

$response = $meow->response;
$response->statusCode = 200;
$response->content = "Hello World";
$response->send();
```

Wire hooks around controller / response (see [Core](Core.md)):

```php
$meow->registerEvent('onBeforeController', static function (MeowBase $meow): void {
    // optional: auth / logging before controller->run()
});
$meow->registerEvent('onBeforeResponse', static function (MeowBase $meow): void {
    // optional: adjust headers before MeowBase calls response->send()
});
```

For standalone usage (e.g., in tests or CLI scripts simulating web requests):

```php
use Paheon\MeowBase2\HTML\Request;
use Paheon\MeowBase2\HTML\Response;

$request = new Request(); // Reads from current $_SERVER
$response = new Response($meow, Response::TYPE_JSON);
```

## Examples

### 1. Read method, URL, and query params

```php
$request = $meow->request;

$method = $request->info['Method'] ?? 'GET';
$host = $request->info['Host'] ?? '';
$ip = $request->info['Remote-Ip'] ?? ''; // proxy / Cloudflare aware

$path = $request->getPath();           // e.g. "/demo/path"
$query = $request->getQuery();         // e.g. ["foo" => "bar"]
$fullUrl = $request->getURL(true);     // includes query string
```

### 2. Standalone Request with fake `$_SERVER` (tests)

Same pattern as `demo.php` Test 21:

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

### 3. JSON API body with `TYPE_JSON_ENCODE`

```php
use Paheon\MeowBase2\HTML\Response;

$response = new Response($meow, Response::TYPE_JSON_ENCODE);
// TYPE_JSON_ENCODE runs json_encode() on content inside send()
$response->content = ['status' => 'ok', 'data' => 123];
$response->statusCode = 201;
$response->header = array_merge($response->header ?? [], ['X-Custom' => 'Value']);
$response->send();
```

> **Note:** `TYPE_JSON` outputs content as-is (pre-encoded string). `TYPE_JSON_ENCODE` encodes arrays/objects for you.

Read a JSON request body with `$meow->request->getJson()`. Form fields are `$meow->request->getPost('title')`. `input('title')` checks the query string, then POST, then JSON.

### 4. Controller sets HTML; `MeowBase::webRun()` sends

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
    // optional: adjust headers before MeowBase calls response->send()
});
$meow->webRun();
```

### 5. Redirect and file download

```php
// Redirect
$redirect = new Response($meow, Response::TYPE_REDIRECT);
$redirect->content = 'https://example.com/login';
$redirect->send(); // sets Location header

// File download. An empty fileName stops with "Missing file name".
$file = new Response($meow, Response::TYPE_FILE);
$file->fileName = './storage/report.csv';
$file->send();
```

## Common members (concise)

**Request:**
- `info`: Array of normalized server variables.
- `getPath()`: Returns the URL path (path part only).
- `getQuery()`: Returns the parsed query string array.
- `getRawBody()` / `getJson()` / `getPost()` / `getFiles()` / `input()`: Read the raw body, JSON body, POST fields, uploads, and one field from query, POST, or JSON.

**Response:**
- `TYPE_HTML`, `TYPE_JSON`, `TYPE_FILE`, `TYPE_REDIRECT`: Output type constants.
- `content`: The body payload.
- `statusCode`: HTTP status code (default 200).
- `send()`: Flushes headers and content.

## Public API Reference

### `Paheon\MeowBase2\HTML\Request`

Uses: [PropertyCtrl](Trait.md)

| Method / Property | Type | Description |
| :--- | :--- | :--- |
| `__construct()` | `void` | Initializes request info from `getallheaders()` and `$_SERVER`. `Remote-Ip` starts as `REMOTE_ADDR`. |
| `applyTrustedProxies(array $trusted)` | `void` | Replaces `Remote-Ip` with a forwarded client address only when `REMOTE_ADDR` is in `$trusted`. |
| `getPath(bool $withQuery = false)` | `string` | Returns the URL path *only*. (Note: `$withQuery` dictates if the base URL calculation includes the query, but `getPath()` strips it anyway.) |
| `getURL(bool $withQuery = false)` | `string` | Returns the full URL, optionally with the query string. If `Host` already includes a port, `SERVER_PORT` is not appended again. |
| `getQuery()` | `array` | Returns the parsed query string as an associative array. |
| `getRawBody()` | `string` | Returns the raw body. `php://input` is read once. |
| `setRawBody(string $body)` | `void` | Replaces the cached raw body. |
| `getJson()` | `?array` | Decodes the raw body as a JSON array or object. |
| `getPost(?string $name = null, mixed $default = null)` | `mixed` | One POST field, or all of `$_POST`. |
| `getFiles()` | `array` | The `$_FILES` upload map. |
| `input(string $name, mixed $default = null)` | `mixed` | Query, then POST, then JSON. |
| `__toString()` | `string` | Returns the `info` array as a JSON-formatted string. |
| `info` | `array` | *(via PropertyCtrl)* Normalized server variables (e.g., `Method`, `Host`, `Remote-Ip`). |
| `url` | `?string` | *(via PropertyCtrl)* Cached full URL without query. |
| `urlWithQuery` | `?string` | *(via PropertyCtrl)* Cached full URL with query. |
| `queryList` | `?array` | *(via PropertyCtrl)* Cached parsed query array. |

#### Inherited from traits (see [`Trait.md`](Trait.md))

| Trait | Inherited Members |
| :--- | :--- |
| `PropertyCtrl` | `__get(string $prop): mixed`<br>`__set(string $prop, mixed $value): void`<br>`massGetter(array $propList): mixed`<br>`massSetter(array $propList): array`<br>`getElemByPath(string $prop, string $path = ""): mixed`<br>`setElemByPath(string $prop, string $path, mixed $value): bool`<br>`isTrue(mixed $value, mixed $matchValue = null): bool` |

### `Paheon\MeowBase2\HTML\Response`

Uses: [PropertyCtrl](Trait.md), [ErrorCtrl](Trait.md)

| Method / Property | Type | Description |
| :--- | :--- | :--- |
| `__construct(MeowBase $meow, string $outputType = self::TYPE_HTML, ?string $contentType = null, ?string $charset = 'utf-8')` | `void` | Stores `outputType` and charset. MIME type comes from `setContentType($outputType)`. The `$contentType` argument is unused. |
| `send(array $header = [], mixed $content = null, int $statusCode = self::STATUS_NOT_DEFINED, ?string $statusCodeMessage = null)` | `bool` | Prepares and sends headers and content to the client. Side effects: Triggers events (`onResponseSendBegin`, `onResponseSendAfterPrepare`, `onResponseSendEnd`), modifies PHP `header()`, conditionally flushes output buffer (`ob_flush`, `ob_end_flush`), outputs content (`echo`), and sets `sendOut` property to `true`. Returns `true` on success, `false` on error. |
| `TYPE_HTML` | `string` | Constant: `'html'` |
| `TYPE_JSON` | `string` | Constant: `'json'` |
| `TYPE_JSON_ENCODE` | `string` | Constant: `'json/encoded'` |
| `TYPE_REDIRECT` | `string` | Constant: `'redirect'` |
| `TYPE_FILE` | `string` | Constant: `'file'` |
| `TYPE_RAW` | `string` | Constant: `'raw'` |
| `STATUS_NOT_DEFINED` | `int` | Constant: `0` |
| `CACHE_MAX_AGE` | `int` | Constant: `31536000` |
| `meow` | `MeowBase` | *(via PropertyCtrl)* The MeowBase instance. **(read-only)** |
| `outputType` | `string` | *(via PropertyCtrl)* The output type (e.g., `TYPE_HTML`). Writable. `send()` calls `setContentType()` again from this value. |
| `header` | `array` | *(via PropertyCtrl)* HTTP headers to send. |
| `content` | `mixed` | *(via PropertyCtrl)* The body payload. |
| `fileName` | `?string` | *(via PropertyCtrl)* File path for `TYPE_FILE` responses. |
| `forceDownload` | `bool` | *(via PropertyCtrl)* If true, sets headers to force a file download. |
| `readFromFile` | `bool` | *(via PropertyCtrl)* If true, treats `fileName` as raw content instead of a file path. |
| `contentType` | `?string` | *(via PropertyCtrl)* The MIME type written by `setContentType()`. Writable. Only `meow` is in `denyWrite`. |
| `charset` | `?string` | *(via PropertyCtrl)* The character set (e.g., `'utf-8'`). |
| `statusCode` | `int` | *(via PropertyCtrl)* HTTP status code (default 200). |
| `statusCodeMessage` | `?string` | *(via PropertyCtrl)* Custom HTTP status message. |
| `sendOut` | `bool` | *(via PropertyCtrl)* True if `send()` has been successfully executed. |

#### Inherited from traits (see [`Trait.md`](Trait.md))

| Trait | Inherited Members |
| :--- | :--- |
| `PropertyCtrl` | `__get(string $prop): mixed` (includes `$lastError`)<br>`__set(string $prop, mixed $value): void`<br>`massGetter(array $propList): mixed`<br>`massSetter(array $propList): array`<br>`getElemByPath(string $prop, string $path = ""): mixed`<br>`setElemByPath(string $prop, string $path, mixed $value): bool`<br>`isTrue(mixed $value, mixed $matchValue = null): bool` |
| `ErrorCtrl` | `throwException(string $message = "", int $code = 0, ?\Throwable $previous = null): void`<br>`$exceptionClass` (string) |

## Config Reference

There is no dedicated config file for `HTML` (Request/Response).

However, `Response` reads specific keys from the core `MeowBase` configuration.

### `meow-data/config/MeowBase/000-MeowBase.php`

| Key | Type | Default | Purpose |
| :--- | :--- | :--- | :--- |
| `htmlHeaders.default` | array | `["Connection" => "Keep-Alive", "X-Powered-By" => "Meow", ...]` | Default headers merged into all responses. |
| `htmlHeaders.html` | array | `[]` | Extra headers merged specifically for `TYPE_HTML`. |
| `htmlHeaders.json` | array | `[]` | Extra headers merged specifically for `TYPE_JSON` and `TYPE_JSON_ENCODE`. |
| `htmlHeaders.file` | array | `[]` | Extra headers merged specifically for `TYPE_FILE`. |
| `htmlHeaders.raw` | array | `[]` | Extra headers merged specifically for `TYPE_RAW`. |
| `htmlHeaderFlush` | bool | `true` | If true, flushes the output buffer (`ob_flush`) immediately after headers are sent, before outputting content. |
