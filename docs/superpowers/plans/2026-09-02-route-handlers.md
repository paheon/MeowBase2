# RouteHandler Exact / Pattern / Prefix Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Ship Exact, Pattern, and Prefix route handlers on a two-layer `RouteHandler` base, rename `ROUTE_EXP_OK` to `ROUTE_EXP_SKIP`, and make `Router::route()` treat `Controller` wins and non-SKIP ints as terminal.

**Architecture:** Abstract `RouteHandler` owns constructor, path/method checks, `handleRoute()`, `sitemap()`, and abstract `match()`. Three concrete classes live in `meowbase/Router/Handler/` and only implement `match()` (Pattern also compiles `{name}` / `{name:regex}` at construct). `Router::route()` walks handlers: `Controller` wins, `ROUTE_EXP_SKIP` continues, any other int stops and goes through `RouteException::handleException`.

**Tech Stack:** PHP 8.2, PHPUnit 11 (`vendor/bin/phpunit`), PSR-4 `Paheon\MeowBase2\` → `meowbase/`.

## Global Constraints

- Two layers only: no `BoundRouteHandler`.
- Concrete handlers: `meowbase/Router/Handler/` namespace `Paheon\MeowBase2\Router\Handler`.
- Rename `ROUTE_EXP_OK` → `ROUTE_EXP_SKIP` (`0`). No `ROUTE_EXP_OK` alias.
- Match path only via `$meow->request->getPath()`, never `getURL()`.
- Routing target is `Controller`, not `Model`. Do not assign `$meow->model` in the router loop.
- Method miss and path miss return `ROUTE_EXP_SKIP`. No 405.
- `$dispatch` cannot be `ROUTE_EXP_SKIP`. `HEAD` is not implied by `GET`.
- Keep event name `onRouteGenModel` and constant spelling `ROUTE_EXP_PROHITBITED`.
- `MeowBase` test construction: `new MeowBase($container, $config, [], true)` (third arg is `$localConfig` array).
- Do not rewrite router cache payload/key (leave `loadControllerFromCache` / `saveControllerToCache` behavior except what `route()` already calls).
- PHP file headers: `@author Vincent Leung <meow@paheon.com>`, `@license MIT`, `@package` matching namespace.

---

## File map

| File | Responsibility |
| --- | --- |
| `meowbase/Router/RouteExceptionInterface.php` | `ROUTE_EXP_SKIP = 0` |
| `meowbase/Router/RouteException.php` | Default `$currentExceptionCode` uses SKIP |
| `meowbase/Router/Router.php` | `setRouteInfo()`, Controller loop, SKIP vs terminal ints, fix `==` not-found assignment |
| `meowbase/Router/RouteHandlerInterface.php` | `handleRoute(): int\|Controller`, `sitemap(): array` |
| `meowbase/Router/RouteHandler.php` | Constructor, normalize, `handleRoute()`, `sitemap()`, abstract `match()` |
| `meowbase/Router/Handler/ExactRouteHandler.php` | Exact `match()` |
| `meowbase/Router/Handler/PatternRouteHandler.php` | Compile + `match()` |
| `meowbase/Router/Handler/PrefixRouteHandler.php` | Prefix `match()` with `rest` |
| `tests/RouteHandlerTest.php` | Handler unit tests |
| `tests/RouterTest.php` | Loop / chain / cache-disabled |
| `docs/user-guide/en/Router.md`, `zh-Hant/Router.md` | Document handlers + SKIP + Controller |
| `docs/user-guide/en/Model.md`, `zh-Hant/Model.md`, `en/Core.md`, `zh-Hant/Core.md` | SKIP / constructor / Controller examples |

---

### Task 1: Rename `ROUTE_EXP_OK` to `ROUTE_EXP_SKIP`

**Files:**
- Modify: `meowbase/Router/RouteExceptionInterface.php`
- Modify: `meowbase/Router/RouteException.php`
- Modify: `meowbase/Router/Router.php` (property default and `$this->expCode = ...` only)
- Test: `tests/RouteExceptionSkipTest.php`

**Interfaces:**
- Consumes: existing `RouteException` / `RouteExceptionInterface`
- Produces: `RouteExceptionInterface::ROUTE_EXP_SKIP = 0`; `ROUTE_EXP_OK` must not exist

- [ ] **Step 1: Write the failing test**

Create `tests/RouteExceptionSkipTest.php`:

```php
<?php
/**
 * RouteExceptionSkipTest.php - ROUTE_EXP_SKIP replaces ROUTE_EXP_OK
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2
 */
declare(strict_types=1);

use Paheon\MeowBase2\Router\RouteException;
use Paheon\MeowBase2\Router\RouteExceptionInterface;
use PHPUnit\Framework\TestCase;

final class RouteExceptionSkipTest extends TestCase {

    public function testSkipIsZero(): void {
        self::assertSame(0, RouteException::ROUTE_EXP_SKIP);
        self::assertSame(0, RouteExceptionInterface::ROUTE_EXP_SKIP);
    }

    public function testOkConstantIsGone(): void {
        self::assertFalse(defined(RouteExceptionInterface::class . '::ROUTE_EXP_OK'));
        self::assertFalse(defined(RouteException::class . '::ROUTE_EXP_OK'));
    }
}
```

- [ ] **Step 2: Run test to verify it fails**

Run: `vendor/bin/phpunit tests/RouteExceptionSkipTest.php --filter testSkipIsZero`

Expected: FAIL — `ROUTE_EXP_SKIP` undefined

- [ ] **Step 3: Rename the constant**

In `meowbase/Router/RouteExceptionInterface.php` replace:

```php
public      const   ROUTE_EXP_OK              = 0;
```

with:

```php
public      const   ROUTE_EXP_SKIP            = 0;
```

In `meowbase/Router/RouteException.php` replace `self::ROUTE_EXP_OK` with `self::ROUTE_EXP_SKIP`.

In `meowbase/Router/Router.php` replace both `RouteException::ROUTE_EXP_OK` with `RouteException::ROUTE_EXP_SKIP`.

Grep the repo for `ROUTE_EXP_OK` in `meowbase/` and `tests/`. Zero PHP hits must remain. Do not edit user-guide in this task.

- [ ] **Step 4: Run tests to verify they pass**

Run: `vendor/bin/phpunit tests/RouteExceptionSkipTest.php`

Expected: PASS (2 tests)

- [ ] **Step 5: Commit**

```bash
git add tests/RouteExceptionSkipTest.php meowbase/Router/RouteExceptionInterface.php meowbase/Router/RouteException.php meowbase/Router/Router.php
git commit -m "refactor(Router): rename ROUTE_EXP_OK to ROUTE_EXP_SKIP"
```

---

### Task 2: `Router::setRouteInfo`

**Files:**
- Modify: `meowbase/Router/Router.php`
- Test: `tests/RouterTest.php`

**Interfaces:**
- Consumes: `Router` with deny-write `routeInfo`
- Produces: `public function setRouteInfo(array $info): void` — assigns `$this->routeInfo`

- [ ] **Step 1: Write the failing test**

Add to `tests/RouterTest.php`. Fix `createMeow()` to `return new MeowBase($container, $config, [], true);` in the same edit (otherwise PHP 8 TypeError). Keep existing tests compiling for now: they still use the old `RouteHandler` constructor until Task 3/7.

```php
public function testSetRouteInfoWritesDenyWriteProperty(): void {
    $meow = $this->createMeow();
    $router = new Router($meow, ['cacheEnable' => false]);
    $info = ['handler' => 'x', 'params' => ['id' => '1']];
    $router->setRouteInfo($info);
    self::assertSame($info, $router->routeInfo);
}
```

- [ ] **Step 2: Run test to verify it fails**

Run: `vendor/bin/phpunit tests/RouterTest.php --filter testSetRouteInfoWritesDenyWriteProperty`

Expected: FAIL — `setRouteInfo` undefined

- [ ] **Step 3: Add the method**

Insert after `registerRouteHandler` in `meowbase/Router/Router.php`:

```php
public function setRouteInfo(array $info): void {
    $this->routeInfo = $info;
}
```

- [ ] **Step 4: Run test to verify it passes**

Run: `vendor/bin/phpunit tests/RouterTest.php --filter testSetRouteInfoWritesDenyWriteProperty`

Expected: PASS

- [ ] **Step 5: Commit**

```bash
git add tests/RouterTest.php meowbase/Router/Router.php
git commit -m "feat(Router): add setRouteInfo for deny-write routeInfo"
```

---

### Task 3: Abstract `RouteHandler` bind + `handleRoute`

**Files:**
- Modify: `meowbase/Router/RouteHandler.php`
- Modify: `meowbase/Router/RouteHandlerInterface.php`
- Test: `tests/RouteHandlerTest.php`

**Interfaces:**
- Consumes: `Router::setRouteInfo`, `RouteException::ROUTE_EXP_SKIP`, `Controller`
- Produces:
  - `RouteHandler::__construct(MeowBase $meow, string $hookPath, string|int $dispatch, string|array $methods = '*')`
  - `abstract public function match(string $path): ?array`
  - `public function handleRoute(): int|Controller`
  - `public function sitemap(): array` (concrete; `[ hookPath => dispatch ]`)
  - `protected function normalizePath(string $path): string`

- [ ] **Step 1: Write the failing tests**

Create `tests/RouteHandlerTest.php` with helpers and tests against an anonymous `RouteHandler` that implements `match()` only.

```php
<?php
/**
 * RouteHandlerTest.php - Exact/Pattern/Prefix handlers and RouteHandler bind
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
use Paheon\MeowBase2\MeowBase;
use Paheon\MeowBase2\Router\RouteException;
use Paheon\MeowBase2\Router\RouteHandler;
use PHPUnit\Framework\TestCase;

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

    private function createMeow(string $path = '/users', string $method = 'GET', bool $web = true): MeowBase {
        $_SERVER['REQUEST_SCHEME'] = 'http';
        $_SERVER['HTTP_HOST'] = 'localhost';
        $_SERVER['SERVER_PORT'] = '80';
        $_SERVER['REQUEST_URI'] = $path;
        $_SERVER['QUERY_STRING'] = '';
        $_SERVER['REQUEST_METHOD'] = $method;
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
        $container = new Container();
        return new MeowBase($container, $container->get(Config::class), [], $web);
    }

    private function exactLike(MeowBase $meow, string $hook, string|int $dispatch, string|array $methods = '*'): RouteHandler {
        return new class($meow, $hook, $dispatch, $methods) extends RouteHandler {
            public function match(string $path): ?array {
                return $path === $this->hookPath ? [] : null;
            }
        };
    }

    public function testConstructRejectsSkipDispatch(): void {
        $this->expectException(\Exception::class);
        $this->exactLike($this->createMeow(), '/x', RouteException::ROUTE_EXP_SKIP);
    }

    public function testConstructRejectsEmptyMethods(): void {
        $this->expectException(\Exception::class);
        $this->exactLike($this->createMeow(), '/x', Controller::class, []);
    }

    public function testConstructRejectsNonControllerClass(): void {
        $this->expectException(\Exception::class);
        $this->exactLike($this->createMeow(), '/x', \stdClass::class);
    }

    public function testHookPathTrailingSlashNormalized(): void {
        $h = $this->exactLike($this->createMeow(), '/users/', Controller::class);
        self::assertSame('/users', $h->hookPath);
        self::assertSame(['/users' => Controller::class], $h->sitemap());
    }

    public function testMatchMissReturnsSkip(): void {
        $meow = $this->createMeow('/other');
        $h = $this->exactLike($meow, '/users', Controller::class);
        self::assertSame(RouteException::ROUTE_EXP_SKIP, $h->handleRoute());
        self::assertSame([], $meow->router->routeInfo);
    }

    public function testMethodMissReturnsSkip(): void {
        $meow = $this->createMeow('/users', 'POST');
        $h = $this->exactLike($meow, '/users', Controller::class, 'GET');
        self::assertSame(RouteException::ROUTE_EXP_SKIP, $h->handleRoute());
        self::assertSame([], $meow->router->routeInfo);
    }

    public function testHitInstantiatesControllerAndWritesRouteInfo(): void {
        $meow = $this->createMeow('/users', 'GET');
        $h = $this->exactLike($meow, '/users', Controller::class, 'GET');
        $result = $h->handleRoute();
        self::assertInstanceOf(Controller::class, $result);
        $info = $meow->router->routeInfo;
        self::assertSame($h::class, $info['handler']);
        self::assertSame('/users', $info['hookPath']);
        self::assertSame('GET', $info['method']);
        self::assertSame([], $info['params']);
        self::assertSame(Controller::class, $info['dispatch']);
    }

    public function testHitReturnsDispatchInt(): void {
        $meow = $this->createMeow('/old');
        $h = $this->exactLike($meow, '/old', RouteException::ROUTE_EXP_REDIRECT);
        self::assertSame(RouteException::ROUTE_EXP_REDIRECT, $h->handleRoute());
        self::assertSame(RouteException::ROUTE_EXP_REDIRECT, $meow->router->routeInfo['dispatch']);
    }
}
```

- [ ] **Step 2: Run tests to verify they fail**

Run: `vendor/bin/phpunit tests/RouteHandlerTest.php`

Expected: FAIL — constructor arity / `match()` missing

- [ ] **Step 3: Implement `RouteHandler` and interface**

Replace `meowbase/Router/RouteHandlerInterface.php` with:

```php
<?php
/**
 * RouteHandlerInterface.php - Route handler contract
 *
 * handleRoute() returns a Controller on match, ROUTE_EXP_SKIP to continue,
 * or another ROUTE_EXP_* as a terminal special. sitemap() lists hookPath => dispatch.
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2\Router
 */
namespace Paheon\MeowBase2\Router;

use Paheon\MeowBase2\Controller\Controller;

interface RouteHandlerInterface {

    public function handleRoute(): int|Controller;

    public function sitemap(): array;
}
```

Replace `meowbase/Router/RouteHandler.php` with:

```php
<?php
/**
 * RouteHandler.php - Bound route: path/method match then Controller or special
 *
 * One instance is one route. match() is implemented by subclasses. handleRoute()
 * normalizes the request path, checks HTTP method, writes routeInfo, then
 * instantiates $dispatch or returns a non-SKIP exception int.
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2\Router
 */
namespace Paheon\MeowBase2\Router;

use Paheon\MeowBase2\Controller\Controller;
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
    protected string|int $dispatch;
    /** @var string|list<string> '*' or uppercase method names */
    protected string|array $methods;

    public function __construct(
        MeowBase $meow,
        string $hookPath,
        string|int $dispatch,
        string|array $methods = '*'
    ) {
        $this->denyWrite = array_merge($this->denyWrite, [
            'meow', 'hookPath', 'URL', 'dispatch', 'methods',
        ]);
        $this->meow = $meow;
        $this->useException = true;
        $this->hookPath = $this->normalizePath($hookPath);
        $this->URL = new Url($this->hookPath);
        $this->dispatch = $dispatch;
        $this->methods = $this->normalizeMethods($methods);
        $this->assertDispatch();
    }

    public function __tostring(): string {
        return $this->hookPath;
    }

    public function sitemap(): array {
        return [$this->hookPath => $this->dispatch];
    }

    abstract public function match(string $path): ?array;

    public function handleRoute(): int|Controller {
        $path = $this->normalizePath($this->meow->request->getPath());
        $params = $this->match($path);
        if ($params === null) {
            return RouteException::ROUTE_EXP_SKIP;
        }
        if (!$this->methodAllowed()) {
            return RouteException::ROUTE_EXP_SKIP;
        }
        $this->meow->router->setRouteInfo([
            'handler' => get_class($this),
            'hookPath' => $this->hookPath,
            'method' => (string) ($this->meow->request->info['Method'] ?? ''),
            'params' => $params,
            'dispatch' => $this->dispatch,
        ]);
        if (is_int($this->dispatch)) {
            return $this->dispatch;
        }
        $class = $this->dispatch;
        if (!class_exists($class) || !is_a($class, Controller::class, true)) {
            $this->lastError = 'RouteHandler: not a Controller: ' . $class;
            $this->throwException($this->lastError);
            return RouteException::ROUTE_EXP_ERROR;
        }
        return new $class($this->meow);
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

    private function assertDispatch(): void {
        if (is_int($this->dispatch)) {
            if ($this->dispatch === RouteException::ROUTE_EXP_SKIP) {
                $this->lastError = 'RouteHandler: dispatch cannot be ROUTE_EXP_SKIP';
                $this->throwException($this->lastError);
            }
            return;
        }
        if ($this->dispatch === '') {
            $this->lastError = 'RouteHandler: empty controller class';
            $this->throwException($this->lastError);
            return;
        }
        if (class_exists($this->dispatch) && !is_a($this->dispatch, Controller::class, true)) {
            $this->lastError = 'RouteHandler: not a Controller: ' . $this->dispatch;
            $this->throwException($this->lastError);
        }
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

- [ ] **Step 4: Run tests to verify they pass**

Run: `vendor/bin/phpunit tests/RouteHandlerTest.php`

Expected: PASS

- [ ] **Step 5: Commit**

```bash
git add meowbase/Router/RouteHandler.php meowbase/Router/RouteHandlerInterface.php tests/RouteHandlerTest.php
git commit -m "feat(Router): bind dispatch and methods on RouteHandler"
```

---

### Task 4: `ExactRouteHandler`

**Files:**
- Create: `meowbase/Router/Handler/ExactRouteHandler.php`
- Modify: `tests/RouteHandlerTest.php`

**Interfaces:**
- Consumes: `RouteHandler::__construct`, `match(string $path): ?array`
- Produces: `Paheon\MeowBase2\Router\Handler\ExactRouteHandler` — hit iff `$path === $this->hookPath`, params `[]`

- [ ] **Step 1: Write the failing tests**

Append to `tests/RouteHandlerTest.php` (add `use Paheon\MeowBase2\Router\Handler\ExactRouteHandler;`):

```php
public function testExactHitAndMiss(): void {
    $h = new ExactRouteHandler($this->createMeow(), '/users', Controller::class);
    self::assertSame([], $h->match('/users'));
    self::assertNull($h->match('/users/1'));
}

public function testExactTrailingSlashEquivalent(): void {
    $h = new ExactRouteHandler($this->createMeow(), '/users/', Controller::class);
    self::assertSame([], $h->match('/users'));
    $meow = $this->createMeow('/users/');
    $h2 = new ExactRouteHandler($meow, '/users', Controller::class);
    self::assertInstanceOf(Controller::class, $h2->handleRoute());
}
```

- [ ] **Step 2: Run tests to verify they fail**

Run: `vendor/bin/phpunit tests/RouteHandlerTest.php --filter testExact`

Expected: FAIL — class not found

- [ ] **Step 3: Implement Exact**

Create `meowbase/Router/Handler/ExactRouteHandler.php`:

```php
<?php
/**
 * ExactRouteHandler.php - Match one normalized path
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2\Router\Handler
 */
namespace Paheon\MeowBase2\Router\Handler;

use Paheon\MeowBase2\Router\RouteHandler;

class ExactRouteHandler extends RouteHandler {

    public function match(string $path): ?array {
        return $path === $this->hookPath ? [] : null;
    }
}
```

- [ ] **Step 4: Run tests to verify they pass**

Run: `vendor/bin/phpunit tests/RouteHandlerTest.php --filter testExact`

Expected: PASS

- [ ] **Step 5: Commit**

```bash
git add meowbase/Router/Handler/ExactRouteHandler.php tests/RouteHandlerTest.php
git commit -m "feat(Router): add ExactRouteHandler"
```

---

### Task 5: `PatternRouteHandler`

**Files:**
- Create: `meowbase/Router/Handler/PatternRouteHandler.php`
- Modify: `tests/RouteHandlerTest.php`

**Interfaces:**
- Consumes: parent constructor then compile from `$this->hookPath`
- Produces: `{id}` → `[^/]+`, `{id:\d+}` → `\d+`, `{file:.*}` → `.*`; named captures only; construct errors for bad patterns

- [ ] **Step 1: Write the failing tests**

```php
public function testPatternIdAndDigitsAndFile(): void {
    $meow = $this->createMeow();
    $id = new PatternRouteHandler($meow, '/users/{id}', Controller::class);
    self::assertSame(['id' => 'abc'], $id->match('/users/abc'));
    self::assertNull($id->match('/users/a/b'));

    $digits = new PatternRouteHandler($meow, '/users/{id:\d+}', Controller::class);
    self::assertSame(['id' => '12'], $digits->match('/users/12'));
    self::assertNull($digits->match('/users/ab'));

    $file = new PatternRouteHandler($meow, '/files/{path:.*}', Controller::class);
    self::assertSame(['path' => 'a/b.txt'], $file->match('/files/a/b.txt'));
}

public function testPatternConstructRejectsEmptyRegex(): void {
    $this->expectException(\Exception::class);
    new PatternRouteHandler($this->createMeow(), '/x/{id:}', Controller::class);
}

public function testPatternConstructRejectsUnmatchedBrace(): void {
    $this->expectException(\Exception::class);
    new PatternRouteHandler($this->createMeow(), '/x/{id', Controller::class);
}
```

Add `use Paheon\MeowBase2\Router\Handler\PatternRouteHandler;`

- [ ] **Step 2: Run tests to verify they fail**

Run: `vendor/bin/phpunit tests/RouteHandlerTest.php --filter testPattern`

Expected: FAIL — class not found

- [ ] **Step 3: Implement Pattern**

Create `meowbase/Router/Handler/PatternRouteHandler.php`:

```php
<?php
/**
 * PatternRouteHandler.php - {name} and {name:regex} path patterns
 *
 * Compiles hookPath once. {id} → [^/]+, {id:\d+} uses the custom regex,
 * {file:.*} may span slashes. Named captures only.
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2\Router\Handler
 */
namespace Paheon\MeowBase2\Router\Handler;

use Paheon\MeowBase2\MeowBase;
use Paheon\MeowBase2\Router\RouteHandler;

class PatternRouteHandler extends RouteHandler {

    protected string $compiled = '';

    public function __construct(
        MeowBase $meow,
        string $hookPath,
        string|int $dispatch,
        string|array $methods = '*'
    ) {
        parent::__construct($meow, $hookPath, $dispatch, $methods);
        $this->denyWrite = array_merge($this->denyWrite, ['compiled']);
        $this->compiled = $this->compile($this->hookPath);
    }

    public function match(string $path): ?array {
        $m = [];
        if (preg_match($this->compiled, $path, $m) !== 1) {
            return null;
        }
        $params = [];
        foreach ($m as $k => $v) {
            if (is_string($k)) {
                $params[$k] = (string) $v;
            }
        }
        return $params;
    }

    private function compile(string $hookPath): string {
        $regex = '';
        $names = [];
        $offset = 0;
        $len = strlen($hookPath);
        while ($offset < $len) {
            $pos = strpos($hookPath, '{', $offset);
            if ($pos === false) {
                $literal = substr($hookPath, $offset);
                $this->assertNoBrace($literal);
                $regex .= preg_quote($literal, '#');
                break;
            }
            $literal = substr($hookPath, $offset, $pos - $offset);
            $this->assertNoBrace($literal);
            $regex .= preg_quote($literal, '#');
            $end = strpos($hookPath, '}', $pos);
            if ($end === false) {
                $this->failPattern($hookPath);
            }
            $token = substr($hookPath, $pos + 1, $end - $pos - 1);
            $colon = strpos($token, ':');
            if ($colon === false) {
                $name = $token;
                $body = '[^/]+';
            } else {
                $name = substr($token, 0, $colon);
                $body = substr($token, $colon + 1);
                if ($body === '') {
                    $this->failPattern($hookPath);
                }
            }
            if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $name) !== 1) {
                $this->failPattern($hookPath);
            }
            if (isset($names[$name])) {
                $this->failPattern($hookPath);
            }
            $names[$name] = true;
            $regex .= '(?P<' . $name . '>' . $body . ')';
            $offset = $end + 1;
        }
        $compiled = '#^' . $regex . '$#';
        $probe = @preg_match($compiled, '');
        if ($probe === false) {
            $this->failPattern($hookPath);
        }
        return $compiled;
    }

    private function assertNoBrace(string $literal): void {
        if (str_contains($literal, '{') || str_contains($literal, '}')) {
            $this->failPattern($this->hookPath);
        }
    }

    private function failPattern(string $hookPath): never {
        $this->lastError = 'PatternRouteHandler: invalid pattern: ' . $hookPath;
        $this->throwException($this->lastError);
        throw new \RuntimeException($this->lastError);
    }
}
```

(`failPattern` uses `never` + leftover throw so static analysis is happy if `useException` is false.)

- [ ] **Step 4: Run tests to verify they pass**

Run: `vendor/bin/phpunit tests/RouteHandlerTest.php --filter testPattern`

Expected: PASS

- [ ] **Step 5: Commit**

```bash
git add meowbase/Router/Handler/PatternRouteHandler.php tests/RouteHandlerTest.php
git commit -m "feat(Router): add PatternRouteHandler with named captures"
```

---

### Task 6: `PrefixRouteHandler`

**Files:**
- Create: `meowbase/Router/Handler/PrefixRouteHandler.php`
- Modify: `tests/RouteHandlerTest.php`

**Interfaces:**
- Consumes: `RouteHandler`
- Produces: `/api` matches `/api` (`rest` `''`) and `/api/v1` (`rest` `v1`); not `/apiv2`. Prefix `/` is catch-all.

- [ ] **Step 1: Write the failing tests**

```php
public function testPrefixApiNotApiv2(): void {
    $h = new PrefixRouteHandler($this->createMeow(), '/api', Controller::class);
    self::assertSame(['rest' => ''], $h->match('/api'));
    self::assertSame(['rest' => 'v1'], $h->match('/api/v1'));
    self::assertSame(['rest' => 'v1/users'], $h->match('/api/v1/users'));
    self::assertNull($h->match('/apiv2'));
}

public function testPrefixRootCatchAll(): void {
    $h = new PrefixRouteHandler($this->createMeow(), '/', Controller::class);
    self::assertSame(['rest' => ''], $h->match('/'));
    self::assertSame(['rest' => 'users/1'], $h->match('/users/1'));
}
```

Add `use Paheon\MeowBase2\Router\Handler\PrefixRouteHandler;`

- [ ] **Step 2: Run tests to verify they fail**

Run: `vendor/bin/phpunit tests/RouteHandlerTest.php --filter testPrefix`

Expected: FAIL — class not found

- [ ] **Step 3: Implement Prefix**

Create `meowbase/Router/Handler/PrefixRouteHandler.php`:

```php
<?php
/**
 * PrefixRouteHandler.php - Match a path prefix without swallowing /apiv2
 *
 * /api matches /api and /api/... . rest is the remainder without a leading slash.
 * Prefix / matches every path.
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2\Router\Handler
 */
namespace Paheon\MeowBase2\Router\Handler;

use Paheon\MeowBase2\Router\RouteHandler;

class PrefixRouteHandler extends RouteHandler {

    public function match(string $path): ?array {
        $prefix = $this->hookPath;
        if ($path === $prefix) {
            return ['rest' => ''];
        }
        if ($prefix === '/') {
            return ['rest' => ltrim($path, '/')];
        }
        $slashPrefix = $prefix . '/';
        if (str_starts_with($path, $slashPrefix)) {
            return ['rest' => substr($path, strlen($slashPrefix))];
        }
        return null;
    }
}
```

- [ ] **Step 4: Run tests to verify they pass**

Run: `vendor/bin/phpunit tests/RouteHandlerTest.php --filter testPrefix`

Expected: PASS

- [ ] **Step 5: Commit**

```bash
git add meowbase/Router/Handler/PrefixRouteHandler.php tests/RouteHandlerTest.php
git commit -m "feat(Router): add PrefixRouteHandler"
```

---

### Task 7: `Router::route()` Controller loop

**Files:**
- Modify: `meowbase/Router/Router.php` (`route()` method)
- Modify: `tests/RouterTest.php`

**Interfaces:**
- Consumes: `handleRoute(): int|Controller`, `ROUTE_EXP_SKIP`, `setRouteInfo` (already used by handlers)
- Produces: loop behavior from the spec; `$meow->controller` set; `$meow->model` not assigned; `==` not-found bug fixed to `=`

- [ ] **Step 1: Rewrite `tests/RouterTest.php` tests that used Model / old constructor**

Keep `testConstructAppliesCacheConfig` and `testSetRouteInfoWritesDenyWriteProperty`.

Replace `testRegisterRouteHandlerAndRouteReturnsModel` and `testGetModelFromCacheReturnsNullWhenDisabled` with:

```php
use Paheon\MeowBase2\Controller\Controller;
use Paheon\MeowBase2\Router\Handler\ExactRouteHandler;
use Paheon\MeowBase2\Router\Handler\PatternRouteHandler;
use Paheon\MeowBase2\Router\Handler\PrefixRouteHandler;
use Paheon\MeowBase2\Router\RouteException;
```

Stub `$_SERVER` like `RouteHandlerTest` (copy setUp/tearDown + createMeow with path/method). Then:

```php
public function testRouteReturnsControllerFromExactHandler(): void {
    $meow = $this->createMeow('/login', 'GET');
    $router = $meow->router;
    $router->registerRouteHandler(new ExactRouteHandler($meow, '/login', Controller::class, 'GET'));
    $got = $router->route();
    self::assertInstanceOf(Controller::class, $got);
    self::assertSame($got, $meow->controller);
    self::assertNull($meow->model);
}

public function testSkipContinuesToLaterHandler(): void {
    $meow = $this->createMeow('/users', 'POST');
    $router = $meow->router;
    $router->registerRouteHandler(new ExactRouteHandler($meow, '/users', Controller::class, 'GET'));
    $router->registerRouteHandler(new ExactRouteHandler($meow, '/users', Controller::class, 'POST'));
    $got = $router->route();
    self::assertInstanceOf(Controller::class, $got);
    self::assertSame('POST', $router->routeInfo['method']);
}

public function testNonSkipIntIsTerminal(): void {
    $meow = $this->createMeow('/old-blog');
    $router = $meow->router;
    $router->registerRouteHandler(new ExactRouteHandler($meow, '/old-blog', RouteException::ROUTE_EXP_REDIRECT));
    $router->registerRouteHandler(new PrefixRouteHandler($meow, '/', Controller::class));
    $got = $router->route();
    self::assertInstanceOf(Controller::class, $got);
    self::assertSame(RouteException::ROUTE_EXP_REDIRECT, $router->expCode);
}

public function testChainExactPatternPrefix(): void {
    $meow = $this->createMeow('/files/a/b');
    $router = $meow->router;
    $router->registerRouteHandler(new ExactRouteHandler($meow, '/login', Controller::class));
    $router->registerRouteHandler(new PatternRouteHandler($meow, '/files/{path:.*}', Controller::class));
    $router->registerRouteHandler(new PrefixRouteHandler($meow, '/', RouteException::ROUTE_EXP_NOT_FOUND));
    $got = $router->route();
    self::assertInstanceOf(Controller::class, $got);
    self::assertSame(['path' => 'a/b'], $router->routeInfo['params']);
}

public function testLoadControllerFromCacheReturnsNullWhenDisabled(): void {
    $meow = $this->createMeow();
    $router = new Router($meow, ['cacheEnable' => false]);
    self::assertNull($router->loadControllerFromCache());
}
```

`cacheEnable` and `expCode` are deny-write on Router. Do **not** assign `$router->cacheEnable = false` via `__set`. Instead construct the MeowBase so config has cache off, **or** pass a dedicated `Router` only where MeowBase is not required.

`MeowBase` already creates `$meow->router` from config. For tests, use `new Router($meow, ['cacheEnable' => false])` and register handlers on **that** instance, then `$router->route()` — do not use `$meow->router` unless it is the same object.

`handleRoute()` writes routeInfo onto `$this->meow->router`, which is MeowBase’s router, **not** a standalone `new Router($meow)`. So tests **must** register on `$meow->router`. To disable cache, the config default may still enable save-at-end. That is acceptable (save may no-op or warn). Do not set deny-write properties.

If `saveControllerToCache` throws because cache is missing in tests, wrap is already in Router — follow existing cache-disabled logging. Prefer `$meow->router` and leave cache as constructed.

For `expCode` assert: it is deny-read? Only deny-write — `__get` works.

- [ ] **Step 2: Run tests to verify they fail**

Run: `vendor/bin/phpunit tests/RouterTest.php`

Expected: FAIL — loop still checks `Model` / ignores non-SKIP ints

- [ ] **Step 3: Replace `route()` loop**

In `meowbase/Router/Router.php` `route()`:

- Remove `use Paheon\MeowBase2\Model\Model` if unused after this change.
- Replace the handler loop + not-found block with:

```php
$this->meow->controller = null;
$this->expCode = RouteException::ROUTE_EXP_SKIP;
try {
    foreach ($this->routeHandlerList as $handler) {
        $result = $handler->handleRoute();
        if ($result instanceof Controller) {
            $this->meow->controller = $result;
            $this->meow->triggerEvent('onRouteGenModel', $this->meow, ['router' => $this]);
            $this->meow->profiler->record('onRouteGenModel event completed', 'Router');
            break;
        }
        if (is_int($result) && $result !== RouteException::ROUTE_EXP_SKIP) {
            $this->expCode = $result;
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
    }
} catch (\Exception $exp) {
    $this->expCode = $exp->getCode();
    $this->lastError = $exp->getMessage();
    $this->meow->triggerEvent('onRouteException', $this->meow, ['router' => $this]);
    $this->meow->profiler->record('onRouteException event completed', 'Router');
    if (is_null($this->meow->controller)) {
        $this->meow->controller = $this->routeException->handleException($this->expCode);
        $this->meow->log->sysLog(
            __METHOD__ . ' - Route default exception (code: ' . $this->expCode . '): ' . $this->lastError,
            SysLog::WARNING
        );
        $this->meow->profiler->record('Default exception handler completed', 'Router');
    }
}

if (!$this->meow->controller) {
    $this->expCode = RouteException::ROUTE_EXP_NOT_FOUND;
    $this->meow->triggerEvent('onRouteNotFound', $this->meow, ['router' => $this]);
    $this->meow->profiler->record('onRouteNotFound event completed', 'Router');
    if (!$this->meow->controller) {
        $this->meow->controller = $this->routeException->handleException(RouteException::ROUTE_EXP_NOT_FOUND);
        $this->meow->log->sysLog(
            __METHOD__ . ' - Route not found exception (code: ' . $this->expCode . '): ' . $this->lastError,
            SysLog::WARNING
        );
        $this->meow->profiler->record('Not found exception handler completed', 'Router');
    }
}
```

Keep profiler “Route Begin”, exception-handler setup, `onRouteEnd`, and `saveControllerToCache` as they are. Do not assign `$this->meow->model`.

- [ ] **Step 4: Run tests to verify they pass**

Run: `vendor/bin/phpunit tests/RouterTest.php tests/RouteHandlerTest.php tests/RouteExceptionSkipTest.php`

Expected: PASS

Also run: `vendor/bin/phpunit tests/RouterTest.php tests/RouteHandlerTest.php`

If `saveControllerToCache` fails tests (missing cache on MeowBase), set `$meow->cache` the same way other tests do, or call `route()` after `CacheFactory::registerContainerBindings` only if existing RouterTest already needed cache. Prefer not expanding cache. If save throws, that is a pre-existing `useException` path — tests should still get a Controller before save. If the throw happens after controller is set, PHPUnit will fail: then catch is only around the handler loop, not save. Leave save as-is; if tests error, disable cache via constructing MeowBase with config that sets `Router.cacheEnable` false **if** Config allows it in tests. Simplest fallback: temporarily skip save when `$this->meow->cache === null` is **out of spec** — do not add it. Use a MeowBase that has cache if required.

- [ ] **Step 5: Commit**

```bash
git add meowbase/Router/Router.php tests/RouterTest.php
git commit -m "fix(Router): honor Controller wins and non-SKIP route codes"
```

---

### Task 8: User-guide

**Files:**
- Modify: `docs/user-guide/en/Router.md`
- Modify: `docs/user-guide/zh-Hant/Router.md`
- Modify: `docs/user-guide/en/Model.md`
- Modify: `docs/user-guide/zh-Hant/Model.md`
- Modify: `docs/user-guide/en/Core.md`
- Modify: `docs/user-guide/zh-Hant/Core.md`

**Interfaces:**
- Consumes: public API from Tasks 1–7
- Produces: docs that use `Controller`, `ROUTE_EXP_SKIP`, Exact/Pattern/Prefix, `loadControllerFromCache`

- [ ] **Step 1: Replace every `ROUTE_EXP_OK` with `ROUTE_EXP_SKIP` in those six files**

- [ ] **Step 2: Update `docs/user-guide/en/Router.md` philosophy + lifecycle + usage**

- Opening: Router resolves a **Controller**, not a Model.
- Lifecycle: first `Controller` wins; `ROUTE_EXP_SKIP` continues; non-SKIP int → `onRouteException` → `handleException`; cache methods named `loadControllerFromCache` / `saveControllerToCache`.
- Usage: prefer built-in handlers. Replace the old `MyHandler` + `new Model` example with:

```php
use Paheon\MeowBase2\Router\Handler\ExactRouteHandler;
use Paheon\MeowBase2\Router\Handler\PatternRouteHandler;
use Paheon\MeowBase2\Router\Handler\PrefixRouteHandler;
use Paheon\MeowBase2\Router\RouteException;

$router->registerRouteHandler(new ExactRouteHandler($meow, '/login', LoginController::class, 'GET'));
$router->registerRouteHandler(new PatternRouteHandler($meow, '/users/{id:\d+}', UserController::class, 'GET'));
$router->registerRouteHandler(new PrefixRouteHandler($meow, '/api', ApiController::class));
$controller = $meow->router->route();
```

- Custom subclass: extend `RouteHandler`, implement `match(string $path): ?array`; constructor is `(MeowBase, hookPath, dispatch, methods='*')`.
- Document `HEAD` not implied by `GET`.
- Document Prefix `/api` vs `/apiv2`.
- API table: `handleRoute(): int|Controller`; constants list uses `ROUTE_EXP_SKIP`.

- [ ] **Step 3: Mirror the same edits in `docs/user-guide/zh-Hant/Router.md`**

Chinese for SKIP: 「略過／交給下一個 handler」. Controller 取代 Model as the routing target.

- [ ] **Step 4: Patch Core.md and Model.md examples**

`HomeRouteHandler` must pass `$dispatch` and implement `match()`, or use `ExactRouteHandler`. `handleRoute(): int|Controller`. `new HomeRouteHandler($meow, '/', HomeController::class)`. Replace `ROUTE_EXP_OK`. Replace `getModelFromCache` with `loadControllerFromCache` in those examples.

- [ ] **Step 5: Grep**

Run: `rg ROUTE_EXP_OK meowbase tests docs`

Expected: no matches (except this plan/spec historical mentions are under `docs/superpowers/` and may still mention the rename — that is OK).

- [ ] **Step 6: Commit**

```bash
git add docs/user-guide/en/Router.md docs/user-guide/zh-Hant/Router.md docs/user-guide/en/Model.md docs/user-guide/zh-Hant/Model.md docs/user-guide/en/Core.md docs/user-guide/zh-Hant/Core.md
git commit -m "docs(Router): document Exact/Pattern/Prefix and ROUTE_EXP_SKIP"
```

---

## Spec coverage (self-review)

| Spec item | Task |
| --- | --- |
| Two-layer RouteHandler, no BoundRouteHandler | 3–6 |
| Handler namespace/path | 4–6 |
| `ROUTE_EXP_SKIP`, no OK alias | 1, 8 |
| Path normalize, getPath, methods, dispatch | 3 |
| Exact / Pattern / Prefix match rules | 4, 5, 6 |
| `setRouteInfo` | 2 |
| Router loop Controller / SKIP / terminal int | 7 |
| Tests listed in spec | 3–7 |
| User-guide | 8 |
| Out of scope cache rewrite / 405 / SubRouter | not tasked |
