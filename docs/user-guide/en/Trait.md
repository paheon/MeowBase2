# Trait — Shared Behaviors and Utilities

[正體中文](../zh-Hant/Trait.md)

## Design Philosophy

The Trait group provides reusable behaviors that can be injected into any class within the MeowBase2 framework. Instead of relying on deep inheritance hierarchies, MeowBase2 uses PHP traits to compose functionality like property access control, event dispatching, and standardized error handling. This approach keeps classes lightweight and modular while ensuring consistent behavior across the framework.

## How it works & when to use

- **PropertyCtrl**: Provides magic getter and setter methods (`__get`, `__set`) with built-in access control (`$denyRead`, `$denyWrite`), type casting, and variable mapping (`$varMap`). It also supports bulk operations (`massGetter`, `massSetter`) which internally track success via the protected `$opSuccess` flag, and dot-notation-like access for nested arrays (`getElemByPath`, `setElemByPath`). Use this trait when you want to expose protected properties safely or need robust property manipulation.
- **EventList**: Implements a simple, synchronous event dispatcher. It allows objects to register, trigger, and unregister named events. Use this trait when your class needs to notify external observers about internal state changes or lifecycle events.
- **ErrorCtrl**: Standardizes exception throwing within a class. It can be toggled on or off via `$useException` and allows customizing the exception class via `$exceptionClass`. Use this trait to provide a consistent error-reporting mechanism for your components.

You will use these traits when building custom components or models that need to integrate seamlessly with the MeowBase2 ecosystem.

## Lifecycle

Traits attach with `use TraitName;` inside a class. Configuration is class properties; behavior runs on property access, event calls, or `throwException`.

```text
class MyThing {
    use PropertyCtrl;   // and/or EventList, ErrorCtrl
    protected array $denyWrite = [...];
    // $useException / $exceptionClass for ErrorCtrl
}

1. construct / set protected flags
2. PropertyCtrl: __get / __set / massSetter (honor denyRead / denyWrite / varMap)
3. EventList: registerEvent → triggerEvent → unregisterEvent
4. ErrorCtrl: set lastError; throwException only if useException === true
```

| Step | Who | What |
|------|-----|------|
| Attach | `use PropertyCtrl` / `EventList` / `ErrorCtrl` | Compose behaviors into the host class |
| Gate writes | `$denyWrite` / `$denyRead` | Block magic set/get for listed properties |
| Access | `__get` / `__set` / `mass*` / `*ElemByPath` | Safe property IO + type cast for int/float/bool |
| Hook | `registerEvent` → `triggerEvent` | Synchronous callbacks; payload includes `event`, `caller`, `handlerID` + custom args |
| Unhook | `unregisterEvent($event, $id)` | Remove one handler; `$id = 0` removes all for that event |
| Fail | `throwException` | Throws only when `$useException` is true; else no-op (caller usually set `$lastError` first) |

Framework hosts (e.g. `MeowBase`) use `EventList` for lifecycle names like `onBeforeController` — see [Core](Core.md).

## Usage

1. **Include the Trait**: Add `use Paheon\MeowBase2\Trait\PropertyCtrl;` (or the desired trait) inside your class definition.
2. **Configure (if applicable)**: For `PropertyCtrl`, define `$denyRead`, `$denyWrite`, or `$varMap` arrays to control access. For `ErrorCtrl`, set `$useException = true` and optionally `$exceptionClass`.
3. **Invoke Methods**: Call the provided methods (e.g., `registerEvent`, `throwException`, `massSetter`) or rely on magic methods (e.g., accessing `$obj->property`).

## Examples

### 1. PropertyCtrl: denyWrite + type cast

```php
use Paheon\MeowBase2\Trait\PropertyCtrl;

class MyComponent {
    use PropertyCtrl;

    protected int $count = 0;
    protected string $secret = 'hidden';
    protected array $denyWrite = ['secret', 'denyRead', 'denyWrite', 'opSuccess'];

    public function getSecret(): string {
        return $this->secret;
    }
}

$obj = new MyComponent();
$obj->count = '42';   // cast to int
$obj->secret = 'hack'; // ignored (denyWrite)

$failed = $obj->massSetter(['count' => 7, 'secret' => 'hack']);
// $failed === ['secret' => 'hack']
```

### 2. EventList: register / trigger / unregister

```php
use Paheon\MeowBase2\Trait\EventList;

class MyDispatcher {
    use EventList;

    public function doSomething(): void {
        $this->triggerEvent('demo.event', $this, ['value' => 42]);
    }
}

$host = new MyDispatcher();
$id = $host->registerEvent('demo.event', static function (array $payload): void {
    // keys: event, caller, handlerID + custom (value)
    echo "Event '{$payload['event']}' value=" . $payload['value'];
});

$host->doSomething();
$host->unregisterEvent('demo.event', $id);
```

### 3. EventList like `onBeforeController` (MeowBase)

`MeowBase::webRun()` triggers `onBeforeController`, then calls the named controller action. Hook for side effects:

```php
use Paheon\MeowBase2\MeowBase;

/** @var MeowBase $meow */
$meow->registerEvent('onBeforeController', static function (array $payload): void {
    /** @var MeowBase $host */
    $host = $payload['caller']; // EventList always passes [event, caller, handlerID] + args
    // optional: auth / logging before the named controller action
});

$meow->webRun();
```

### 4. ErrorCtrl: throwException vs silent `$lastError`

```php
use Paheon\MeowBase2\Trait\ErrorCtrl;
use Paheon\MeowBase2\Trait\PropertyCtrl;

class MyService {
    use ErrorCtrl;
    use PropertyCtrl;

    public function __construct() {
        $this->useException = true;
        $this->exceptionClass = \RuntimeException::class;
    }

    public function setExceptionMode(bool $enabled): void {
        $this->useException = $enabled;
    }

    public function raiseError(string $message, int $code = 0): bool {
        $this->lastError = $message;
        $this->throwException($message, $code); // throws only if useException
        return false;
    }
}

$service = new MyService();
try {
    $service->raiseError('fatal issue', 500);
} catch (\RuntimeException $e) {
    // thrown
}

$service->setExceptionMode(false);
$service->raiseError('minor issue', 100); // no throw
echo $service->lastError; // "minor issue"
```

### 5. Nested path helpers (`getElemByPath` / `setElemByPath`)

```php
class OptionsHost {
    use PropertyCtrl;
    public array $options = ['ui' => ['theme' => 'light']];
}

$host = new OptionsHost();
$host->setElemByPath('options', 'ui/theme', 'dark');
echo $host->getElemByPath('options', 'ui/theme'); // dark
```

## Common members (concise)

- **PropertyCtrl**: `__get()`, `__set()`, `massGetter()`, `massSetter()`, `getElemByPath()`, `setElemByPath()`, `isTrue()`
- **EventList**: `registerEvent()`, `triggerEvent()`, `unregisterEvent()`
- **ErrorCtrl**: `throwException()`, `$useException`, `$exceptionClass`

## Public API Reference

### `PropertyCtrl`

| Method | Description |
| :--- | :--- |
| `__get(string $prop): mixed` | Magic getter. Respects `$denyRead` and `$varMap`. Returns `null` if denied or not found. |
| `__set(string $prop, mixed $value): void` | Magic setter. Respects `$denyWrite` and `$varMap`. Performs automatic type casting for `int`, `float`, and `bool`. |
| `massGetter(array $propList): mixed` | Retrieves multiple properties. The input array keys are the property names, and values are defaults. Internally uses the protected `$opSuccess` flag to track success per property. |
| `massSetter(array $propList): array` | Sets multiple properties. Returns an array of key-value pairs that failed to set (e.g., due to `$denyWrite`). Relies on the protected `$opSuccess` flag to identify failures. |
| `getElemByPath(string $prop, string $path = ""): mixed` | Retrieves a value from a nested array property using a slash-separated path (e.g., `options/ui/theme`). |
| `setElemByPath(string $prop, string $path, mixed $value): bool` | Sets a value in a nested array property using a slash-separated path. |
| `isTrue(mixed $value, mixed $matchValue = null): bool` | Evaluates a value for truthiness (e.g., `"yes"`, `"y"`, `"t"`, `1` are `true`). |

### `EventList`

| Method | Description |
| :--- | :--- |
| `registerEvent(string $event, callable $callback): int` | Registers a callback for a specific event name. Returns a unique handler ID. |
| `triggerEvent(string $event, mixed $caller = null, array $args = []): ?array` | Triggers all callbacks registered for the event. Returns their values keyed by `handlerID`, or `null` when the event has no handlers. |
| `unregisterEvent(string $event, int $handlerID = 0): bool` | Unregisters a specific handler ID from an event, or all handlers if ID is `0`. |

### `ErrorCtrl`

| Method / Property | Description |
| :--- | :--- |
| `throwException(string $message = "", int $code = 0, ?\Throwable $previous = null): void` | Throws an exception if `$useException` is `true`. Automatically injects the caller's file and line number. |
| `$exceptionClass` (string) | The fully qualified class name of the exception to throw (default: `\Exception`). |

## Config Reference

The Trait group has no dedicated config.

Traits are configured directly within the classes that use them by setting protected or public properties (e.g., `$denyWrite`, `$useException`).
