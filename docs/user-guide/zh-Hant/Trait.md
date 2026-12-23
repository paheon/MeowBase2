# Trait — 共用行為與工具 (Shared Behaviors and Utilities)

[English](../en/Trait.md)

## 設計理念 (Design Philosophy)

Trait 群組提供可重複使用的行為，能夠注入到 MeowBase2 框架內的任何類別中。MeowBase2 不依賴深層的繼承結構，而是使用 PHP traits 來組合功能，例如屬性存取控制 (property access control)、事件派發 (event dispatching) 以及標準化的錯誤處理 (error handling)。這種方法能保持類別輕量且模組化，同時確保整個框架行為的一致性。

## 運作原理及應用場景 (How it works & when to use)

- **PropertyCtrl**：提供魔術 getter 與 setter 方法 (`__get`, `__set`)，內建存取控制 (`$denyRead`, `$denyWrite`)、型別轉換 (type casting) 以及變數映射 (`$varMap`)。它也支援批次操作 (`massGetter`, `massSetter`，內部透過 protected 屬性 `$opSuccess` 追蹤成功狀態)，以及針對多層陣列的斜線路徑存取 (`getElemByPath`, `setElemByPath`)。當你需要安全地公開 protected 屬性或需要強大的屬性操作功能時，請使用此 trait。
- **EventList**：實作一個簡單的同步事件派發器 (event dispatcher)。它允許物件註冊 (register)、觸發 (trigger) 和取消註冊 (unregister) 具名事件。當你的類別需要將內部狀態改變或生命週期事件通知外部觀察者時，請使用此 trait。
- **ErrorCtrl**：將類別內拋出例外的行為標準化。可以透過 `$useException` 開啟或關閉，並允許透過 `$exceptionClass` 自訂例外類別。使用此 trait 可為你的元件提供一致的錯誤回報機制。

在建立自訂元件或模型，且需要與 MeowBase2 生態系統無縫整合時，你將會使用到這些 traits。

## 生命週期概覽 (Lifecycle)

Traits 以類別內的 `use TraitName;` 掛載。設定透過類別屬性；行為在屬性存取、事件呼叫或 `throwException` 時發生。

```text
class MyThing {
    use PropertyCtrl;   // 和／或 EventList、ErrorCtrl
    protected array $denyWrite = [...];
    // ErrorCtrl：$useException / $exceptionClass
}

1. 建構／設定 protected 旗標
2. PropertyCtrl：__get / __set / massSetter（遵守 denyRead / denyWrite / varMap）
3. EventList：registerEvent → triggerEvent → unregisterEvent
4. ErrorCtrl：寫入 lastError；僅當 useException === true 時 throwException 才拋出
```

| 步驟 | 誰做 | 做什麼 |
|------|------|--------|
| 掛載 | `use PropertyCtrl` / `EventList` / `ErrorCtrl` | 將行為組進宿主類別 |
| 寫入閘 | `$denyWrite` / `$denyRead` | 阻擋名單上屬性的魔術 set/get |
| 存取 | `__get` / `__set` / `mass*` / `*ElemByPath` | 安全屬性 IO；對 int/float/bool 自動轉型 |
| 掛鉤 | `registerEvent` → `triggerEvent` | 同步 callback；payload 含 `event`、`caller`、`handlerID` 與自訂參數 |
| 卸載 | `unregisterEvent($event, $id)` | 移除單一 handler；`$id = 0` 移除該事件全部 |
| 失敗 | `throwException` | 僅在 `$useException` 為 true 時拋出；否則為 no-op（呼叫端通常先設 `$lastError`） |

框架宿主（例如 `MeowBase`）用 `EventList` 觸發如 `onBeforeController` 的生命週期名稱——見 [Core](Core.md)。

## 使用說明 (Usage)

1. **引入 Trait**：在你的類別定義中加入 `use Paheon\MeowBase2\Trait\PropertyCtrl;` (或你需要的 trait)。
2. **設定 (如適用)**：對於 `PropertyCtrl`，定義 `$denyRead`、`$denyWrite` 或 `$varMap` 陣列來控制存取。對於 `ErrorCtrl`，設定 `$useException = true`，並可選擇性設定 `$exceptionClass`。
3. **呼叫方法**：呼叫提供的方法 (例如 `registerEvent`, `throwException`, `massSetter`)，或依賴魔術方法 (例如存取 `$obj->property`)。

## 應用例子 (Examples)

### 1. PropertyCtrl：denyWrite + 型別轉換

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
$obj->count = '42';   // 轉成 int
$obj->secret = 'hack'; // 被忽略（denyWrite）

$failed = $obj->massSetter(['count' => 7, 'secret' => 'hack']);
// $failed === ['secret' => 'hack']
```

### 2. EventList：註冊／觸發／取消註冊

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
    // keys: event, caller, handlerID + 自訂 (value)
    echo "Event '{$payload['event']}' value=" . $payload['value'];
});

$host->doSomething();
$host->unregisterEvent('demo.event', $id);
```

### 3. 類似 `onBeforeController` 的 EventList（MeowBase）

`MeowBase::webRun()` 會觸發 `onBeforeController`，然後呼叫路由指定的 controller action。可用來掛副作用：

```php
use Paheon\MeowBase2\MeowBase;

/** @var MeowBase $meow */
$meow->registerEvent('onBeforeController', static function (array $payload): void {
    /** @var MeowBase $host */
    $host = $payload['caller']; // EventList 一律傳入 [event, caller, handlerID] + args
    // 可選：在 controller->run() 前做驗證／記錄
});

$meow->webRun();
```

### 4. ErrorCtrl：throwException 與靜默 `$lastError`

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
        $this->throwException($message, $code); // 僅在 useException 時拋出
        return false;
    }
}

$service = new MyService();
try {
    $service->raiseError('fatal issue', 500);
} catch (\RuntimeException $e) {
    // 已拋出
}

$service->setExceptionMode(false);
$service->raiseError('minor issue', 100); // 不拋出
echo $service->lastError; // "minor issue"
```

### 5. 巢狀路徑輔助（`getElemByPath` / `setElemByPath`）

```php
class OptionsHost {
    use PropertyCtrl;
    public array $options = ['ui' => ['theme' => 'light']];
}

$host = new OptionsHost();
$host->setElemByPath('options', 'ui/theme', 'dark');
echo $host->getElemByPath('options', 'ui/theme'); // dark
```

## 常用 members（精簡）

- **PropertyCtrl**: `__get()`, `__set()`, `massGetter()`, `massSetter()`, `getElemByPath()`, `setElemByPath()`, `isTrue()`
- **EventList**: `registerEvent()`, `triggerEvent()`, `unregisterEvent()`
- **ErrorCtrl**: `throwException()`, `$useException`, `$exceptionClass`

## Public API Reference

### `PropertyCtrl`

| Method | Description |
| :--- | :--- |
| `__get(string $prop): mixed` | 魔術 getter。會遵守 `$denyRead` 與 `$varMap` 的設定。若被拒絕或找不到則回傳 `null`。 |
| `__set(string $prop, mixed $value): void` | 魔術 setter。會遵守 `$denyWrite` 與 `$varMap` 的設定。會自動對 `int`, `float`, `bool` 進行型別轉換。 |
| `massGetter(array $propList): mixed` | 讀取多個屬性。傳入陣列的 key 為屬性名稱，value 為預設值。內部使用 protected 屬性 `$opSuccess` 來追蹤各屬性的讀取成功狀態。 |
| `massSetter(array $propList): array` | 設定多個屬性。回傳設定失敗的 key-value 陣列 (例如因 `$denyWrite` 阻擋)。依賴 protected 屬性 `$opSuccess` 來辨識失敗。 |
| `getElemByPath(string $prop, string $path = ""): mixed` | 使用斜線分隔路徑 (例如 `options/ui/theme`) 從多層陣列屬性中讀取值。 |
| `setElemByPath(string $prop, string $path, mixed $value): bool` | 使用斜線分隔路徑設定多層陣列屬性中的值。 |
| `isTrue(mixed $value, mixed $matchValue = null): bool` | 評估一個值的 truthiness (例如 `"yes"`, `"y"`, `"t"`, `1` 皆為 `true`)。 |

### `EventList`

| Method | Description |
| :--- | :--- |
| `registerEvent(string $event, callable $callback): int` | 為特定事件名稱註冊 callback。回傳唯一的 handler ID。 |
| `triggerEvent(string $event, mixed $caller = null, array $args = []): ?array` | 觸發所有為該事件註冊的 callback。回傳值以 `handlerID` 為 key。沒有 handler 時回傳 `null`。 |
| `unregisterEvent(string $event, int $handlerID = 0): bool` | 取消註冊特定事件的 handler ID，若 ID 為 `0` 則取消註冊該事件的所有 handler。 |

### `ErrorCtrl`

| Method / Property | Description |
| :--- | :--- |
| `throwException(string $message = "", int $code = 0, ?\Throwable $previous = null): void` | 若 `$useException` 為 `true` 則拋出例外。會自動注入呼叫者的檔案與行號。 |
| `$exceptionClass` (string) | 要拋出的例外類別的完整名稱 (預設：`\Exception`)。 |

## Config Reference

Trait 群組沒有專屬的設定檔 (no dedicated config)。

Traits 是直接在使用它們的類別內部，透過設定 protected 或 public 屬性 (例如 `$denyWrite`, `$useException`) 來進行配置。
