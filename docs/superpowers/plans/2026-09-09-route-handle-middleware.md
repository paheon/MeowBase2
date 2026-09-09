# RouteHandler handle + Middleware Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Replace `handleRoute(): int|Controller` with `handle(string $relUrl = ''): int|array`, add Middleware, pass remainder `$relUrl` through `$link` (one hop or a list), and let Router instantiate the Controller from `{controller, method, routeInfo}`.

**Architecture:** RouteHandler matches path/method then walks `$link`. Middleware does not match; default `handle()` walks `$link` with the same `$relUrl`. First non-SKIP sibling wins. Success arrays prepend `$this->routeInfo`. Router `new $class($meow)` then MeowBase calls `$controller->{$action}()`.

**Tech Stack:** PHP 8.2, PHPUnit 11 via `php vendor/bin/phpunit`, PSR-4 `Paheon\MeowBase2\` → `meowbase/`.

## Global Constraints

- Spec: `docs/superpowers/specs/2026-09-09-route-handle-middleware-design.md`
- PHP file headers: `@author Vincent Leung <meow@paheon.com>`, `@license MIT`, `@package` matching namespace.
- `MeowBase` tests: `new MeowBase($container, $config, [], true)` (third arg `$localConfig`).
- Path: `$meow->request->getPath()` when `$relUrl === ""`. Never `getURL()`.
- `HEAD` is not implied by `GET`. Method miss → `ROUTE_EXP_SKIP`. No 405.
- Keep `ROUTE_EXP_PROHITBITED` spelling. Keep event `onRouteGenController`.
- `Controller` is abstract — never instantiate `Controller` itself; use a concrete test controller.
- No `sitemap()`. No `$dispatch`. No `handleRoute` left in `meowbase/` or `tests/`.
- Do not change route cache key/payload except storing the constructed Controller.
- PHPUnit: `php vendor/bin/phpunit <file>` (not a global `phpunit`).
- Commit messages: conventional (`feat(Router): …`, `test(Router): …`, `docs: …`).

## File map

| File | Responsibility |
| --- | --- |
| `meowbase/Router/MiddlewareInterface.php` | `handle(string $relUrl = ''): int\|array` |
| `meowbase/Router/Middleware.php` | `$link` list, `$routeInfo`, default first-non-SKIP walk |
| `meowbase/Router/RouteHandlerInterface.php` | `handle` + `match` |
| `meowbase/Router/RouteHandler.php` | No `$dispatch`; `handle($relUrl)`; remainder; prepend `$this->routeInfo` |
| `meowbase/Router/Handler/PatternRouteHandler.php` | Constructor `(meow, hookPath, $link = null, $methods = '*')` |
| `meowbase/Router/Handler/ExactRouteHandler.php` | Unchanged `match()` |
| `meowbase/Router/Handler/PrefixRouteHandler.php` | Unchanged `match()` (`rest` without leading slash) |
| `meowbase/Router/Router.php` | Register union; `handle()`; success array → `new` + `action` |
| `meowbase/MeowBase.php` | Call `$this->controller->{$this->router->action}()` |
| `tests/MiddlewareTest.php` | Middleware construct + walk |
| `tests/RouteHandlerTest.php` | Remainder, SKIP, accumulated `routeInfo` |
| `tests/RouterTest.php` | Router loop + instantiate |
| `tests/MeowBaseTest.php` | Named action |
| `example/demo.php` | New constructor + leaf Middleware |
| `docs/user-guide/en/Router.md`, `zh-Hant/Router.md` | API |
| `docs/user-guide/en/Core.md`, `zh-Hant/Core.md` | `action` |

---

### Task 1: MiddlewareInterface + Middleware

**Files:**
- Create: `meowbase/Router/MiddlewareInterface.php`
- Create: `meowbase/Router/Middleware.php`
- Test: `tests/MiddlewareTest.php`

**Interfaces:**
- Consumes: `MeowBase`, `RouteException::ROUTE_EXP_SKIP`, `ErrorCtrl`, `PropertyCtrl`
- Produces: `MiddlewareInterface::handle(string $relUrl = ''): int|array`; `Middleware::__construct(MeowBase $meow, RouteHandlerInterface|MiddlewareInterface|array|null $link = null)`; normalized `list` in `$this->link`; `walkLink(string $relUrl): int|array`

- [ ] **Step 1: Write the failing tests**

Create `tests/MiddlewareTest.php`:

```php
<?php
/**
 * MiddlewareTest.php - Middleware link walk and SKIP
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2
 */
declare(strict_types=1);

use Paheon\MeowBase2\Config;
use Paheon\MeowBase2\Container;
use Paheon\MeowBase2\Controller\Controller;
use Paheon\MeowBase2\HTML\Response;
use Paheon\MeowBase2\MeowBase;
use Paheon\MeowBase2\Router\Middleware;
use Paheon\MeowBase2\Router\RouteException;
use PHPUnit\Framework\TestCase;

final class MiddlewareTestController extends Controller {
    public function run(): Response {
        return $this->meow->response;
    }
}

final class MiddlewareTest extends TestCase {

    /** @var array<string, mixed> */
    private array $serverBackup = [];

    protected function setUp(): void {
        $this->serverBackup = $_SERVER;
    }

    protected function tearDown(): void {
        $_SERVER = $this->serverBackup;
        parent::tearDown();
    }

    private function createMeow(string $path = '/x', string $method = 'GET'): MeowBase {
        $_SERVER['REQUEST_SCHEME'] = 'http';
        $_SERVER['HTTP_HOST'] = 'localhost';
        $_SERVER['SERVER_PORT'] = '80';
        $_SERVER['REQUEST_URI'] = $path;
        $_SERVER['QUERY_STRING'] = '';
        $_SERVER['REQUEST_METHOD'] = $method;
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
        $container = new Container();
        return new MeowBase($container, $container->get(Config::class), [], true);
    }

    public function testNullLinkReturnsSkip(): void {
        $mw = new class($this->createMeow()) extends Middleware {};
        self::assertSame(RouteException::ROUTE_EXP_SKIP, $mw->handle());
    }

    public function testConstructRejectsInvalidLinkArrayElement(): void {
        $this->expectException(\Exception::class);
        new class($this->createMeow(), [new \stdClass()]) extends Middleware {};
    }

    public function testFirstNonSkipSiblingWinsAndPrependsRouteInfo(): void {
        $meow = $this->createMeow();
        $skip = new class($meow) extends Middleware {};
        $leaf = new class($meow) extends Middleware {
            public function handle(string $relUrl = ''): int|array {
                $this->routeInfo = ['handler' => static::class, 'relUrl' => $relUrl];
                return [
                    'controller' => MiddlewareTestController::class,
                    'method' => 'run',
                    'routeInfo' => [$this->routeInfo],
                ];
            }
        };
        $outer = new class($meow, [$skip, $leaf]) extends Middleware {};
        $result = $outer->handle('/kept');
        self::assertIsArray($result);
        self::assertSame(MiddlewareTestController::class, $result['controller']);
        self::assertSame('run', $result['method']);
        self::assertCount(2, $result['routeInfo']);
        self::assertSame($outer->routeInfo, $result['routeInfo'][0]);
        self::assertSame($leaf->routeInfo, $result['routeInfo'][1]);
        self::assertSame('/kept', $result['routeInfo'][1]['relUrl']);
    }
}
```

- [ ] **Step 2: Run tests to verify they fail**

Run: `php vendor/bin/phpunit tests/MiddlewareTest.php`

Expected: FAIL — `Middleware` / `MiddlewareInterface` not found

- [ ] **Step 3: Implement interface and class**

Create `meowbase/Router/MiddlewareInterface.php`:

```php
<?php
/**
 * MiddlewareInterface.php - Route middleware contract
 *
 * handle() returns ROUTE_EXP_* or a success array
 * [controller => class-string, method => string, routeInfo => list].
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2\Router
 */
namespace Paheon\MeowBase2\Router;

interface MiddlewareInterface {

    public function handle(string $relUrl = ''): int|array;
}
```

Create `meowbase/Router/Middleware.php`:

```php
<?php
/**
 * Middleware.php - Optional hop after a RouteHandler match
 *
 * Does not match a path. Default handle() walks $link (first non-SKIP).
 * On success, prepends $this->routeInfo onto the child's routeInfo list.
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2\Router
 */
namespace Paheon\MeowBase2\Router;

use Paheon\MeowBase2\MeowBase;
use Paheon\MeowBase2\Trait\ErrorCtrl;
use Paheon\MeowBase2\Trait\PropertyCtrl;

abstract class Middleware implements MiddlewareInterface {

    use PropertyCtrl;
    use ErrorCtrl;

    protected MeowBase $meow;
    /** @var list<RouteHandlerInterface|MiddlewareInterface> */
    protected array $link = [];
    protected array $routeInfo = [];

    public function __construct(
        MeowBase $meow,
        RouteHandlerInterface|MiddlewareInterface|array|null $link = null
    ) {
        $this->denyWrite = array_merge($this->denyWrite, ['meow', 'link', 'routeInfo']);
        $this->meow = $meow;
        $this->useException = true;
        $this->link = $this->normalizeLink($link);
    }

    public function handle(string $relUrl = ''): int|array {
        $this->routeInfo = [
            'handler' => get_class($this),
            'relUrl' => $relUrl,
        ];
        return $this->walkLink($relUrl);
    }

    /**
     * @param RouteHandlerInterface|MiddlewareInterface|array|null $link
     * @return list<RouteHandlerInterface|MiddlewareInterface>
     */
    protected function normalizeLink(RouteHandlerInterface|MiddlewareInterface|array|null $link): array {
        if ($link === null) {
            return [];
        }
        if (!is_array($link)) {
            return [$link];
        }
        $out = [];
        foreach ($link as $hop) {
            if (!$hop instanceof RouteHandlerInterface && !$hop instanceof MiddlewareInterface) {
                $this->lastError = 'Middleware: $link array element is not a RouteHandler or Middleware';
                $this->throwException($this->lastError);
                return [];
            }
            $out[] = $hop;
        }
        return $out;
    }

    protected function walkLink(string $relUrl): int|array {
        foreach ($this->link as $hop) {
            $result = $hop->handle($relUrl);
            if (is_int($result) && $result === RouteException::ROUTE_EXP_SKIP) {
                continue;
            }
            if (is_array($result)) {
                $childInfo = $result['routeInfo'] ?? [];
                if (!is_array($childInfo)) {
                    $childInfo = [];
                }
                $result['routeInfo'] = array_merge([$this->routeInfo], $childInfo);
                return $result;
            }
            if (is_int($result)) {
                return $result;
            }
        }
        return RouteException::ROUTE_EXP_SKIP;
    }
}
```

Note: `RouteHandlerInterface` is referenced before Task 2 recreates it. Create a stub interface in this task so Middleware.php compiles:

Create `meowbase/Router/RouteHandlerInterface.php` (full contract now; Task 2 only implements it on `RouteHandler`):

```php
<?php
/**
 * RouteHandlerInterface.php - Route handler contract
 *
 * handle() returns ROUTE_EXP_* or a success array. match() is path-only.
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2\Router
 */
namespace Paheon\MeowBase2\Router;

interface RouteHandlerInterface {

    public function handle(string $relUrl = ''): int|array;

    public function match(string $path): ?array;
}
```

- [ ] **Step 4: Run tests to verify they pass**

Run: `php vendor/bin/phpunit tests/MiddlewareTest.php`

Expected: PASS (3 tests)

- [ ] **Step 5: Commit**

```bash
git add meowbase/Router/MiddlewareInterface.php meowbase/Router/Middleware.php meowbase/Router/RouteHandlerInterface.php tests/MiddlewareTest.php
git commit -m "feat(Router): add Middleware with first-non-SKIP link walk"
```

---

### Task 2: RouteHandler `handle($relUrl)` and remainder

**Files:**
- Modify: `meowbase/Router/RouteHandler.php` (replace)
- Modify: `meowbase/Router/Handler/PatternRouteHandler.php` (constructor only)
- Test: `tests/RouteHandlerTest.php` (replace)

**Interfaces:**
- Consumes: `RouteHandlerInterface`, `Middleware::walkLink` pattern, Prefix `rest`
- Produces: `RouteHandler::__construct(MeowBase, string $hookPath, RouteHandlerInterface|MiddlewareInterface|array|null $link = null, string|array $methods = '*')`; `handle(string $relUrl = ''): int|array`; no `$dispatch`

- [ ] **Step 1: Write the failing tests**

Replace `tests/RouteHandlerTest.php` with:

```php
<?php
/**
 * RouteHandlerTest.php - Exact/Pattern/Prefix handle + remainder $relUrl
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2
 */
declare(strict_types=1);

use Paheon\MeowBase2\Config;
use Paheon\MeowBase2\Container;
use Paheon\MeowBase2\Controller\Controller;
use Paheon\MeowBase2\HTML\Response;
use Paheon\MeowBase2\MeowBase;
use Paheon\MeowBase2\Router\Handler\ExactRouteHandler;
use Paheon\MeowBase2\Router\Handler\PatternRouteHandler;
use Paheon\MeowBase2\Router\Handler\PrefixRouteHandler;
use Paheon\MeowBase2\Router\Middleware;
use Paheon\MeowBase2\Router\RouteException;
use Paheon\MeowBase2\Router\RouteHandler;
use PHPUnit\Framework\TestCase;

final class RouteHandlerTestController extends Controller {
    public function run(): Response {
        return $this->meow->response;
    }

    public function sendHTML(): Response {
        $this->meow->response->content = 'html';
        return $this->meow->response;
    }
}

final class RouteHandlerTest extends TestCase {

    /** @var array<string, mixed> */
    private array $serverBackup = [];

    protected function setUp(): void {
        $this->serverBackup = $_SERVER;
    }

    protected function tearDown(): void {
        $_SERVER = $this->serverBackup;
        parent::tearDown();
    }

    private function createMeow(string $path = '/users', string $method = 'GET'): MeowBase {
        $_SERVER['REQUEST_SCHEME'] = 'http';
        $_SERVER['HTTP_HOST'] = 'localhost';
        $_SERVER['SERVER_PORT'] = '80';
        $_SERVER['REQUEST_URI'] = $path;
        $_SERVER['QUERY_STRING'] = '';
        $_SERVER['REQUEST_METHOD'] = $method;
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
        $container = new Container();
        return new MeowBase($container, $container->get(Config::class), [], true);
    }

    private function leaf(MeowBase $meow, string $method = 'sendHTML'): Middleware {
        return new class($meow, $method) extends Middleware {
            public function __construct(MeowBase $meow, private string $action = 'sendHTML') {
                parent::__construct($meow);
            }
            public function handle(string $relUrl = ''): int|array {
                $this->routeInfo = ['handler' => static::class, 'relUrl' => $relUrl];
                return [
                    'controller' => RouteHandlerTestController::class,
                    'method' => $this->action,
                    'routeInfo' => [$this->routeInfo],
                ];
            }
        };
    }

    public function testConstructRejectsEmptyMethods(): void {
        $this->expectException(\Exception::class);
        new ExactRouteHandler($this->createMeow(), '/x', null, []);
    }

    public function testConstructRejectsInvalidLinkArrayElement(): void {
        $this->expectException(\Exception::class);
        new ExactRouteHandler($this->createMeow(), '/x', [new \stdClass()]);
    }

    public function testHookPathTrailingSlashNormalized(): void {
        $h = new ExactRouteHandler($this->createMeow(), '/users/');
        self::assertSame('/users', $h->hookPath);
    }

    public function testMatchMissReturnsSkip(): void {
        $meow = $this->createMeow('/other');
        $h = new ExactRouteHandler($meow, '/users', $this->leaf($meow));
        self::assertSame(RouteException::ROUTE_EXP_SKIP, $h->handle());
        self::assertSame([], $meow->router->routeInfo);
    }

    public function testMethodMissReturnsSkip(): void {
        $meow = $this->createMeow('/users', 'POST');
        $h = new ExactRouteHandler($meow, '/users', $this->leaf($meow), 'GET');
        self::assertSame(RouteException::ROUTE_EXP_SKIP, $h->handle());
    }

    public function testHitWithNullLinkReturnsSkip(): void {
        $meow = $this->createMeow('/users');
        $h = new ExactRouteHandler($meow, '/users');
        self::assertSame(RouteException::ROUTE_EXP_SKIP, $h->handle());
        self::assertSame([], $meow->router->routeInfo);
    }

    public function testHandleEmptyUsesRequestPath(): void {
        $meow = $this->createMeow('/users');
        $h = new ExactRouteHandler($meow, '/users', $this->leaf($meow));
        $result = $h->handle();
        self::assertIsArray($result);
        self::assertSame(RouteHandlerTestController::class, $result['controller']);
        self::assertSame('/users', $result['routeInfo'][0]['relUrl']);
    }

    public function testNestedRemainderEnSalesProd(): void {
        $meow = $this->createMeow('/en/sales/prod');
        $leaf = $this->leaf($meow);
        $prod = new ExactRouteHandler($meow, '/prod', $leaf);
        $sales = new PrefixRouteHandler($meow, '/sales', $prod);
        $en = new PrefixRouteHandler($meow, '/en', $sales);
        $result = $en->handle();
        self::assertIsArray($result);
        self::assertSame('sendHTML', $result['method']);
        self::assertCount(4, $result['routeInfo']);
        self::assertSame($en->routeInfo, $result['routeInfo'][0]);
        self::assertSame('/sales/prod', $result['routeInfo'][0]['nextRelUrl']);
        self::assertSame($sales->routeInfo, $result['routeInfo'][1]);
        self::assertSame('/prod', $result['routeInfo'][1]['nextRelUrl']);
        self::assertSame($prod->routeInfo, $result['routeInfo'][2]);
        self::assertSame('', $result['routeInfo'][2]['nextRelUrl']);
        self::assertSame($leaf->routeInfo, $result['routeInfo'][3]);
        self::assertSame('', $meow->router->routeInfo);
    }

    public function testLinkArraySecondSiblingWins(): void {
        $meow = $this->createMeow('/en/prod');
        $wrong = new ExactRouteHandler($meow, '/wrong', $this->leaf($meow));
        $prod = new ExactRouteHandler($meow, '/prod', $this->leaf($meow));
        $en = new PrefixRouteHandler($meow, '/en', [$wrong, $prod]);
        $result = $en->handle();
        self::assertIsArray($result);
        self::assertSame('/prod', $result['routeInfo'][1]['hookPath']);
        self::assertSame('/wrong', $wrong->hookPath);
    }

    public function testExactHitAndMiss(): void {
        $h = new ExactRouteHandler($this->createMeow(), '/users');
        self::assertSame([], $h->match('/users'));
        self::assertNull($h->match('/users/1'));
    }

    public function testPatternIdAndDigitsAndFile(): void {
        $meow = $this->createMeow();
        $id = new PatternRouteHandler($meow, '/users/{id}');
        self::assertSame(['id' => 'abc'], $id->match('/users/abc'));
        self::assertNull($id->match('/users/a/b'));
        $digits = new PatternRouteHandler($meow, '/users/{id:\d+}');
        self::assertSame(['id' => '12'], $digits->match('/users/12'));
        self::assertNull($digits->match('/users/ab'));
        $file = new PatternRouteHandler($meow, '/files/{path:.*}');
        self::assertSame(['path' => 'a/b.txt'], $file->match('/files/a/b.txt'));
    }

    public function testPatternConstructRejectsEmptyRegex(): void {
        $this->expectException(\Exception::class);
        new PatternRouteHandler($this->createMeow(), '/x/{id:}');
    }

    public function testPatternConstructRejectsUnmatchedBrace(): void {
        $this->expectException(\Exception::class);
        new PatternRouteHandler($this->createMeow(), '/x/{id');
    }

    public function testPrefixApiNotApiv2(): void {
        $h = new PrefixRouteHandler($this->createMeow(), '/api');
        self::assertSame(['rest' => ''], $h->match('/api'));
        self::assertSame(['rest' => 'v1'], $h->match('/api/v1'));
        self::assertSame(['rest' => 'v1/users'], $h->match('/api/v1/users'));
        self::assertNull($h->match('/apiv2'));
    }

    public function testPrefixRootCatchAll(): void {
        $h = new PrefixRouteHandler($this->createMeow(), '/');
        self::assertSame(['rest' => ''], $h->match('/'));
        self::assertSame(['rest' => 'users/1'], $h->match('/users/1'));
    }

    public function testNestedHandleDoesNotUseOriginalRequestPath(): void {
        $meow = $this->createMeow('/en/sales/prod');
        $h = new ExactRouteHandler($meow, '/prod', $this->leaf($meow));
        $result = $h->handle('/prod');
        self::assertIsArray($result);
        self::assertSame('/prod', $result['routeInfo'][0]['relUrl']);
    }
}
```

- [ ] **Step 2: Run tests to verify they fail**

Run: `php vendor/bin/phpunit tests/RouteHandlerTest.php`

Expected: FAIL — constructor still requires `$dispatch` / `handle()` missing

- [ ] **Step 3: Implement RouteHandler and Pattern constructor**

Replace `meowbase/Router/RouteHandler.php` with:

```php
<?php
/**
 * RouteHandler.php - Bound route: match path/method then walk $link
 *
 * One instance is one route. match() is subclass-only. handle() matches
 * $relUrl (or the request path), writes $this->routeInfo, then first-non-SKIP
 * among $link. Does not instantiate Controller.
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2\Router
 */
namespace Paheon\MeowBase2\Router;

use Paheon\MeowBase2\MeowBase;
use Paheon\MeowBase2\Trait\ErrorCtrl;
use Paheon\MeowBase2\Trait\PropertyCtrl;
use Paheon\MeowBase2\Tools\Url;

abstract class RouteHandler implements RouteHandlerInterface {

    use PropertyCtrl;
    use ErrorCtrl;

    protected MeowBase $meow;
    protected string $hookPath;
    protected Url $URL;
    /** @var list<RouteHandlerInterface|MiddlewareInterface> */
    protected array $link = [];
    /** @var string|list<string> '*' or uppercase method names */
    protected string|array $methods;
    protected array $routeInfo = [];

    public function __construct(
        MeowBase $meow,
        string $hookPath,
        RouteHandlerInterface|MiddlewareInterface|array|null $link = null,
        string|array $methods = '*'
    ) {
        $this->denyWrite = array_merge($this->denyWrite, [
            'meow', 'hookPath', 'URL', 'link', 'methods', 'routeInfo',
        ]);
        $this->meow = $meow;
        $this->useException = true;
        $this->hookPath = $this->normalizePath($hookPath);
        $this->URL = new Url($this->hookPath);
        $this->link = $this->normalizeLink($link);
        $this->methods = $this->normalizeMethods($methods);
    }

    public function __tostring(): string {
        return $this->hookPath;
    }

    abstract public function match(string $path): ?array;

    public function handle(string $relUrl = ''): int|array {
        $path = $relUrl === ''
            ? $this->normalizePath($this->meow->request->getPath())
            : $this->normalizePath($relUrl);
        $params = $this->match($path);
        if ($params === null) {
            return RouteException::ROUTE_EXP_SKIP;
        }
        if (!$this->methodAllowed()) {
            return RouteException::ROUTE_EXP_SKIP;
        }
        $nextRel = $this->remainingPath($params);
        $this->routeInfo = [
            'handler' => get_class($this),
            'hookPath' => $this->hookPath,
            'httpMethod' => (string) ($this->meow->request->info['Method'] ?? ''),
            'params' => $params,
            'relUrl' => $path,
            'nextRelUrl' => $nextRel,
        ];
        return $this->walkLink($nextRel);
    }

    /**
     * @param array<string, string> $params
     */
    protected function remainingPath(array $params): string {
        if (!array_key_exists('rest', $params)) {
            return '';
        }
        $rest = (string) $params['rest'];
        return $rest === '' ? '' : '/' . $rest;
    }

    /**
     * @param RouteHandlerInterface|MiddlewareInterface|array|null $link
     * @return list<RouteHandlerInterface|MiddlewareInterface>
     */
    protected function normalizeLink(RouteHandlerInterface|MiddlewareInterface|array|null $link): array {
        if ($link === null) {
            return [];
        }
        if (!is_array($link)) {
            return [$link];
        }
        $out = [];
        foreach ($link as $hop) {
            if (!$hop instanceof RouteHandlerInterface && !$hop instanceof MiddlewareInterface) {
                $this->lastError = 'RouteHandler: $link array element is not a RouteHandler or Middleware';
                $this->throwException($this->lastError);
                return [];
            }
            $out[] = $hop;
        }
        return $out;
    }

    protected function walkLink(string $relUrl): int|array {
        foreach ($this->link as $hop) {
            $result = $hop->handle($relUrl);
            if (is_int($result) && $result === RouteException::ROUTE_EXP_SKIP) {
                continue;
            }
            if (is_array($result)) {
                $childInfo = $result['routeInfo'] ?? [];
                if (!is_array($childInfo)) {
                    $childInfo = [];
                }
                $result['routeInfo'] = array_merge([$this->routeInfo], $childInfo);
                return $result;
            }
            if (is_int($result)) {
                return $result;
            }
        }
        return RouteException::ROUTE_EXP_SKIP;
    }

    protected function normalizePath(string $path): string {
        if ($path === '') {
            $path = '/';
        }
        while (str_contains($path, '//')) {
            $path = str_replace('//', '/', $path);
        }
        if ($path !== '/') {
            $path = rtrim($path, '/');
        }
        return $path === '' ? '/' : $path;
    }

    /**
     * @param string|list<string> $methods
     * @return string|list<string>
     */
    private function normalizeMethods(string|array $methods): string|array {
        if (is_string($methods)) {
            if ($methods === '*') {
                return '*';
            }
            $methods = [$methods];
        }
        if ($methods === []) {
            $this->lastError = 'RouteHandler: methods list is empty';
            $this->throwException($this->lastError);
            return '*';
        }
        $out = [];
        foreach ($methods as $m) {
            $out[] = strtoupper((string) $m);
        }
        return $out;
    }

    private function methodAllowed(): bool {
        if ($this->methods === '*') {
            return true;
        }
        $method = strtoupper((string) ($this->meow->request->info['Method'] ?? ''));
        return in_array($method, $this->methods, true);
    }
}
```

In `meowbase/Router/Handler/PatternRouteHandler.php` replace the constructor with:

```php
    public function __construct(
        MeowBase $meow,
        string $hookPath,
        RouteHandlerInterface|MiddlewareInterface|array|null $link = null,
        string|array $methods = '*'
    ) {
        parent::__construct($meow, $hookPath, $link, $methods);
        $this->denyWrite = array_merge($this->denyWrite, ['compiled']);
        $this->compiled = $this->compile($this->hookPath);
    }
```

Add uses at the top of PatternRouteHandler.php:

```php
use Paheon\MeowBase2\Router\MiddlewareInterface;
use Paheon\MeowBase2\Router\RouteHandlerInterface;
```

- [ ] **Step 4: Run tests to verify they pass**

Run: `php vendor/bin/phpunit tests/RouteHandlerTest.php tests/MiddlewareTest.php`

Expected: PASS

- [ ] **Step 5: Commit**

```bash
git add meowbase/Router/RouteHandler.php meowbase/Router/Handler/PatternRouteHandler.php tests/RouteHandlerTest.php
git commit -m "feat(Router): handle remainder relUrl and drop dispatch"
```

---

### Task 3: Router instantiates Controller from success array

**Files:**
- Modify: `meowbase/Router/Router.php` (`registerRouteHandler`, `route()` loop, `action` property)
- Test: `tests/RouterTest.php`

**Interfaces:**
- Consumes: `handle(): int|array`; success keys `controller`, `method`, `routeInfo`
- Produces: `registerRouteHandler(RouteHandlerInterface|MiddlewareInterface $handler): int`; `protected string $action = 'run'`; `route()` still returns `Controller`

- [ ] **Step 1: Write the failing tests**

Replace `tests/RouterTest.php` tests that used `$dispatch` / `handleRoute`. Keep `createMeow`, `testSetRouteInfoWritesDenyWriteProperty`, `testConstructAppliesCacheConfig`, `testLoadControllerFromCacheReturnsNullWhenDisabled`.

Add uses: `Middleware`. Reuse a local leaf + `RouterTestController`.

Replace `testRouteReturnsControllerFromExactHandler` through `testChainExactPatternPrefix` with:

```php
use Paheon\MeowBase2\Router\Middleware;

final class RouterTestController extends Controller {
    public function run(): Response {
        return $this->meow->response;
    }
}

private function leaf(MeowBase $meow): Middleware {
    return new class($meow) extends Middleware {
        public function handle(string $relUrl = ''): int|array {
            $this->routeInfo = ['handler' => static::class, 'relUrl' => $relUrl];
            return [
                'controller' => RouterTestController::class,
                'method' => 'run',
                'routeInfo' => [$this->routeInfo],
            ];
        }
    };
}

public function testRouteReturnsControllerFromExactHandler(): void {
    $meow = $this->createMeow('/login', 'GET');
    $router = $meow->router;
    $router->registerRouteHandler(new ExactRouteHandler($meow, '/login', $this->leaf($meow), 'GET'));
    $got = $router->route();
    self::assertInstanceOf(RouterTestController::class, $got);
    self::assertSame($got, $meow->controller);
    self::assertNull($meow->model);
    self::assertSame('run', $router->action);
    self::assertSame('/login', $router->routeInfo[0]['hookPath']);
}

public function testSkipContinuesToLaterHandler(): void {
    $meow = $this->createMeow('/users', 'POST');
    $router = $meow->router;
    $router->registerRouteHandler(new ExactRouteHandler($meow, '/users', $this->leaf($meow), 'GET'));
    $router->registerRouteHandler(new ExactRouteHandler($meow, '/users', $this->leaf($meow), 'POST'));
    $got = $router->route();
    self::assertInstanceOf(RouterTestController::class, $got);
    self::assertSame('POST', $router->routeInfo[0]['httpMethod']);
}

public function testNonSkipIntIsTerminal(): void {
    $meow = $this->createMeow('/old-blog');
    $router = $meow->router;
    $intLeaf = new class($meow) extends Middleware {
        public function handle(string $relUrl = ''): int|array {
            return RouteException::ROUTE_EXP_REDIRECT;
        }
    };
    $router->registerRouteHandler(new ExactRouteHandler($meow, '/old-blog', $intLeaf));
    $router->registerRouteHandler(new PrefixRouteHandler($meow, '/', $this->leaf($meow)));
    $got = $router->route();
    self::assertInstanceOf(Controller::class, $got);
    self::assertSame(RouteException::ROUTE_EXP_REDIRECT, $router->expCode);
}

public function testTopLevelMiddlewareReturnsArray(): void {
    $meow = $this->createMeow('/any');
    $router = $meow->router;
    $router->registerRouteHandler($this->leaf($meow));
    $got = $router->route();
    self::assertInstanceOf(RouterTestController::class, $got);
}

public function testMissingPublicActionIsError(): void {
    $meow = $this->createMeow('/gone');
    $bad = new class($meow) extends Middleware {
        public function handle(string $relUrl = ''): int|array {
            $this->routeInfo = ['handler' => static::class, 'relUrl' => $relUrl];
            return [
                'controller' => RouterTestController::class,
                'method' => 'notAPublicAction',
                'routeInfo' => [$this->routeInfo],
            ];
        }
    };
    $meow->router->registerRouteHandler(new ExactRouteHandler($meow, '/gone', $bad));
    $got = $meow->router->route();
    self::assertInstanceOf(Controller::class, $got);
    self::assertSame(RouteException::ROUTE_EXP_ERROR, $meow->router->expCode);
}
```

Add `use Paheon\MeowBase2\HTML\Response;` at the top of `RouterTest.php`.

`testNonSkipIntIsTerminal` expects exception controllers (subclasses of `Controller`), not `RouterTestController`.

- [ ] **Step 2: Run tests to verify they fail**

Run: `php vendor/bin/phpunit tests/RouterTest.php`

Expected: FAIL — `handleRoute` still called / register type / no `action`

- [ ] **Step 3: Update Router**

In `meowbase/Router/Router.php`:

Change `registerRouteHandler` to:

```php
public function registerRouteHandler(RouteHandlerInterface|MiddlewareInterface $handler): int {
    $this->routeHandlerList[$this->routeHandlerSerial] = $handler;
    return $this->routeHandlerSerial++;
}
```

Add property `protected string $action = 'run';` and include `'action'` in `$this->denyWrite`.

Replace the foreach body that uses `handleRoute` / `instanceof Controller` with:

```php
foreach ($this->routeHandlerList as $handler) {
    $result = $handler->handle();
    if (is_array($result)) {
        $controller = $this->controllerFromResult($result);
        if ($controller === null) {
            $this->expCode = RouteException::ROUTE_EXP_ERROR;
            $this->meow->triggerEvent('onRouteException', $this->meow, ['router' => $this]);
            $this->meow->profiler->record('onRouteException event completed', 'Router');
            if ($this->meow->controller === null) {
                $this->meow->controller = $this->routeException->handleException($this->expCode);
                $this->meow->log->sysLog(
                    __METHOD__ . ' - Route default exception (code: ' . $this->expCode . '): ' . $this->lastError,
                    SysLog::WARNING
                );
                $this->meow->profiler->record('Default exception handler completed', 'Router');
            }
            break;
        }
        $this->meow->controller = $controller;
        $this->meow->triggerEvent('onRouteGenController', $this->meow, ['router' => $this]);
        $this->meow->profiler->record('onRouteGenController event completed', 'Router');
        break;
    }
    if (is_int($result) && $result !== RouteException::ROUTE_EXP_SKIP) {
        // existing terminal-int block unchanged
```

Add private method:

```php
private function controllerFromResult(array $result): ?Controller {
    $class = $result['controller'] ?? null;
    $method = $result['method'] ?? 'run';
    $info = $result['routeInfo'] ?? null;
    if (!is_string($class) || !is_string($method) || !is_array($info)) {
        $this->lastError = 'Router: invalid handle() success array';
        return null;
    }
    if ($method === '') {
        $method = 'run';
    }
    if (!class_exists($class) || !is_a($class, Controller::class, true)) {
        $this->lastError = 'Router: not a Controller: ' . $class;
        return null;
    }
    if (!is_callable([$class, $method])) {
        $ref = new \ReflectionClass($class);
        if (!$ref->hasMethod($method) || !$ref->getMethod($method)->isPublic()) {
            $this->lastError = 'Router: missing public action: ' . $class . '::' . $method;
            return null;
        }
    }
    $this->setRouteInfo($info);
    $this->action = $method;
    return new $class($this->meow);
}
```

`is_callable([$class, $method])` is true for public static and public instance methods when checking class name in PHP 8 — for instance methods `is_callable([Class::class, 'sendHTML'])` is **false** unless static. Always use Reflection:

```php
$ref = new \ReflectionClass($class);
if (!$ref->hasMethod($method) || !$ref->getMethod($method)->isPublic() || $ref->getMethod($method)->isStatic()) {
    $this->lastError = 'Router: missing public action: ' . $class . '::' . $method;
    return null;
}
```

Add `use` for `RouteHandlerInterface` and `MiddlewareInterface`. Keep existing not-found / catch blocks.

- [ ] **Step 4: Run tests to verify they pass**

Run: `php vendor/bin/phpunit tests/RouterTest.php tests/RouteHandlerTest.php tests/MiddlewareTest.php`

Expected: PASS

- [ ] **Step 5: Commit**

```bash
git add meowbase/Router/Router.php tests/RouterTest.php
git commit -m "feat(Router): build Controller from handle() success array"
```

---

### Task 4: MeowBase calls `router->action`

**Files:**
- Modify: `meowbase/MeowBase.php` (controller invoke)
- Test: `tests/MeowBaseTest.php`

**Interfaces:**
- Consumes: `$this->router->action` (default `'run'`)
- Produces: `$this->response = $this->controller->{$action}()`

- [ ] **Step 1: Write the failing test**

In `tests/MeowBaseTest.php` add a controller with `sendHTML` and a test that registers Exact + leaf with `'sendHTML'`, then `run()`, asserting response content or that `sendHTML` ran (flag on the controller).

```php
final class MeowBaseActionTestController extends Controller {
    public bool $sent = false;
    public function run(): Response {
        return $this->meow->response;
    }
    public function sendHTML(): Response {
        $this->sent = true;
        return $this->meow->response;
    }
}
```

Add `testRunCallsNamedActionNotRun()`: path `/run-action`, leaf returns `method => sendHTML`, after `run()` assert `$meow->controller->sent === true`.

Also change existing `ExactRouteHandler(..., MeowBaseRunTestController::class, 'GET')` to `new ExactRouteHandler($meow, '/run-ok', $leaf, 'GET')` with a leaf that returns `MeowBaseRunTestController::class` / `run`. Same for `/run-cache-null`.

Need `use Paheon\MeowBase2\Router\Middleware`.

- [ ] **Step 2: Run test to verify it fails**

Run: `php vendor/bin/phpunit tests/MeowBaseTest.php --filter testRunCallsNamedActionNotRun`

Expected: FAIL — `run()` still called, `sent` false

- [ ] **Step 3: Change MeowBase::run()**

Replace:

```php
$this->response = $this->controller->run();
```

with:

```php
$action = $this->router->action ?? 'run';
$this->response = $this->controller->$action();
```

- [ ] **Step 4: Run tests to verify they pass**

Run: `php vendor/bin/phpunit tests/MeowBaseTest.php tests/RouterTest.php`

Expected: PASS

- [ ] **Step 5: Commit**

```bash
git add meowbase/MeowBase.php tests/MeowBaseTest.php
git commit -m "feat(MeowBase): invoke controller action from router"
```

---

### Task 5: Docs and demo.php

**Files:**
- Modify: `docs/user-guide/en/Router.md`
- Modify: `docs/user-guide/zh-Hant/Router.md`
- Modify: `docs/user-guide/en/Core.md`
- Modify: `docs/user-guide/zh-Hant/Core.md`
- Modify: `example/demo.php` (router subtests ~5950–6155)

**Interfaces:**
- Consumes: public API from Tasks 1–4
- Produces: docs and demo that compile against the new constructors

- [ ] **Step 1: Grep leftover old API**

Run: `php vendor/bin/phpunit tests/RouteHandlerTest.php tests/RouterTest.php tests/MiddlewareTest.php tests/MeowBaseTest.php`

Must already PASS. Then grep `handleRoute` and `dispatch` in `meowbase/`, `tests/`, `example/demo.php`, `docs/user-guide`.

- [ ] **Step 2: Update Router.md (en and zh-Hant)**

Replace the lifecycle loop: `handle()` returns SKIP / other int / success array; Router `new $class`. Constructor `(MeowBase, hookPath, $link = null, methods='*')`. Document `$link` as one hop or array (first non-SKIP). Document remainder `$relUrl`. Document success array keys. Remove `sitemap()` and `$dispatch`. Example leaf Middleware as in the spec Migration section. Event name `onRouteGenController`. `routeInfo` on Router is the accumulated list; hop HTTP verb is `httpMethod`.

Replace Core.md examples:

```php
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
$meow->router->registerRouteHandler(new ExactRouteHandler($meow, '/', $leaf));
```

Add `use Paheon\MeowBase2\Router\Middleware;` and `ExactRouteHandler`. Remove `HomeRouteHandler(..., HomeController::class)` dispatch form. Note MeowBase calls `$controller->{$router->action}()`.

- [ ] **Step 3: Update example/demo.php**

Introduce a small demo leaf Middleware (anonymous or named) that returns `DemoEcho` / existing demo controller class used in that section. Replace every `new ExactRouteHandler($x, $path, Controller::class, …)` with `$link` + methods last. Replace `handleRoute()` with `handle()`. Terminal int: Exact + Middleware whose `handle()` returns `ROUTE_EXP_REDIRECT` (not `$dispatch` int).

- [ ] **Step 4: Confirm no handleRoute in meowbase/ or tests/**

Run:

```
rg handleRoute meowbase tests
php vendor/bin/phpunit tests/RouteHandlerTest.php tests/RouterTest.php tests/MiddlewareTest.php tests/MeowBaseTest.php
```

Expected: no PHP hits; tests PASS

- [ ] **Step 5: Commit**

```bash
git add docs/user-guide/en/Router.md docs/user-guide/zh-Hant/Router.md docs/user-guide/en/Core.md docs/user-guide/zh-Hant/Core.md example/demo.php
git commit -m "docs: document handle(), Middleware, and remainder relUrl"
```

---

## Spec coverage (self-review)

| Spec item | Task |
| --- | --- |
| `handle($relUrl)` rename | 2 |
| `$link` union + array first-non-SKIP | 1, 2 |
| No `$dispatch`; null link SKIP | 2 |
| Remainder Prefix `rest` | 2 |
| Success `{controller, method, routeInfo}` + `$this->routeInfo` merge | 1, 2 |
| Router instantiate + `action` | 3 |
| Missing public method → ERROR | 3 |
| MeowBase named action | 4 |
| Empty method → `run` | 3 (`controllerFromResult`) |
| Docs + demo | 5 |
| Top-level Middleware | 3 `testTopLevelMiddlewareReturnsArray` |
| Pattern constructor arity | 2 |
| No cache key change | 3 (untouched cache methods) |
