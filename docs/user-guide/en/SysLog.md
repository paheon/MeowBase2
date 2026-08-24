# SysLog — System Logging

[正體中文](../zh-Hant/SysLog.md)

## Design Philosophy

The SysLog group provides a robust, PSR-3 compliant logging mechanism with configurable backtrace capabilities. It is built on top of `Katzgrau\KLogger` and extends it to seamlessly integrate trace information, allowing you to easily locate exactly where a log was generated. `SysLogFactory` automatically constructs logger instances by resolving configurations from the application's configuration system, so you don't need to manually instantiate it during regular usage.

## How it works & when to use

- **SysLog**: Handles actual file writing. It provides all standard PSR-3 logging methods (`info()`, `debug()`, `error()`, etc.) which log messages directly without trace info, along with specialized methods like `sysLog()`, `sysLogContext()`, and the generic `log()` method that prepend or append execution stack trace data to your log messages based on trace settings. Threshold checks ensure that only logs meeting the required severity are written to disk.
- **SysLogFactory**: Used by the Dependency Injection `Container` to build the `SysLog` instance. It reads configuration values (such as log path, threshold level, and trace options) from the `Log` section of your configuration files.

You will use this class whenever you need to record debugging information, system errors, or application events. It is automatically available via the `MeowBase` instance (e.g., `$meow->log`).

## Lifecycle

```text
Container bootstrap
        │
SysLogFactory::createFromConfig(Config)
        │   reads getConfigByName("Log")   ← see gotcha below
        │
MeowBase → $meow->log = SysLog
        │
PSR-3 / sysLog() → daily KLogger files under configured path
```

| Step | Who | What |
|------|-----|------|
| Load config | `Config::loadConfig()` | Merges `meowbase-data/config/SysLog/*.php` into `$config->data['SysLog']` |
| Factory | `SysLogFactory` | Builds `SysLog` from **`Log`** section (`path`, `level`, `enable`, backtrace flags) |
| Expose | `MeowBase` | `$meow->log` for the rest of the app |
| Write | `SysLog` / KLogger | PSR-3 methods or `sysLog()` / `sysLogContext()` into log directory |

**Config key gotcha (still true):** the shipped file lives at `meowbase-data/config/SysLog/000-SysLog.php`, so `Config` stores it under **`SysLog`**. `SysLogFactory::createFromConfig()` calls `$config->getConfigByName("Log")`. If you only keep settings under `SysLog`, the factory sees an empty array and uses defaults (`MEOWBASE_DATA_PATH.'/log'`, `DEBUG`, etc.). Alias or copy into `$config->data['Log']` before resolve, or rename the section/key so both match.

## Usage

1. **Access via MeowBase**: Get the logger instance directly from the initialized `MeowBase` object.
2. **Log Messages**: Use PSR-3 methods (`$log->info()`, `$log->error()`) or the built-in trace-aware methods (`$log->sysLog()`, `$log->sysLogContext()`).
3. **Control Output**: Change log levels at runtime using `$log->setThreshold()`, or toggle all logging by modifying `$log->enable`.
4. **Configure Tracing**: Adjust properties like `$log->depth`, `$log->fullStack`, and `$log->msgFirst` to control how backtrace information is attached to the log messages.

## Examples

### 1. PSR-3 logging via `$meow->log`

```php
use Paheon\MeowBase2\SysLog\SysLog;

$log = $meow->log;

$log->info('User logged in successfully.', ['user_id' => 123]);
$log->error('Database connection failed.');
$log->debug('Cache miss', ['key' => 'app_settings']);
```

### 2. `sysLog` with backtrace

```php
use Paheon\MeowBase2\SysLog\SysLog;

$meow->log->depth = 3;
$meow->log->backTrace = true;
$meow->log->lineBreak = true;

// Message + stack frames (can be large with Xdebug)
$meow->log->sysLog('Payment gateway timeout', SysLog::WARNING);
$meow->log->sysLogContext('Order processing', ['order_id' => 456], SysLog::DEBUG);
```

### 3. Disable backTrace in production

```php
// Avoid huge dumps when Xdebug / deep stacks are present
$meow->log->backTrace = false;
$meow->log->fullStack = false;

// Or in meowbase-data/config/SysLog/000-SysLog.php (after fixing Log key wiring):
// "backTrace" => false,
// "fullStack" => false,

$meow->log->sysLog('Job finished', SysLog::INFO); // message only
```

### 4. Threshold and enable

```php
use Paheon\MeowBase2\SysLog\SysLog;

$meow->log->setThreshold(SysLog::WARNING);
$meow->log->debug('This will NOT be written');
$meow->log->warning('This will be written');

$meow->log->setThreshold(SysLog::DEBUG);
$meow->log->enable = false; // all logging off
```

### 5. Factory + `SysLog` → `Log` alias

```php
use Paheon\MeowBase2\SysLog\SysLogFactory;

// Folder SysLog → data['SysLog']; factory expects data['Log']
$config->data['Log'] = $config->data['SysLog'] ?? [];
$log = SysLogFactory::createFromConfig($config);
```

## Common members (concise)

- **SysLog**: `sysLog()`, `sysLogContext()`, `log()`, `setThreshold()`, `getThreshold()`, `$enable`, `$backTrace`, `$depth`, `$fullStack`, `$msgFirst`, `$lineBreak`
- **SysLogFactory**: `createFromConfig()`
- **Levels**: `SysLog::DEBUG`, `SysLog::INFO`, `SysLog::WARNING`, `SysLog::ERROR`, `SysLog::CRITICAL`, `SysLog::ALERT`, `SysLog::EMERGENCY`

## Public API Reference

### `SysLog`

| Method / Property | Description |
| :--- | :--- |
| `__construct(string $logDirectory, string $logLevelThreshold = self::DEBUG, array $options = [])` | Initializes the logger, locking certain properties via `denyWrite`. |
| `sysLog(string $msg, string $level = LogLevel::DEBUG): void` | Logs a message with optional backtrace info. |
| `sysLogContext(string $msg, ?array $context = null, string $level = LogLevel::DEBUG): void` | Logs a message and context variables with optional backtrace info. |
| `emergency($msg, array $context = []): void` | PSR-3 log method for EMERGENCY level. |
| `alert($msg, array $context = []): void` | PSR-3 log method for ALERT level. |
| `critical($msg, array $context = []): void` | PSR-3 log method for CRITICAL level. |
| `error($msg, array $context = []): void` | PSR-3 log method for ERROR level. |
| `warning($msg, array $context = []): void` | PSR-3 log method for WARNING level. |
| `notice($msg, array $context = []): void` | PSR-3 log method for NOTICE level. |
| `info($msg, array $context = []): void` | PSR-3 log method for INFO level. |
| `debug($msg, array $context = []): void` | PSR-3 log method for DEBUG level. |
| `log($level, $msg, array $context = []): void` | Generic PSR-3 log method allowing level specification. Adds trace info like `sysLog()`. |
| `setThreshold(string $level): void` | Sets the minimum logging threshold. |
| `getThreshold(): string` | Retrieves the current minimum logging threshold. |
| `DEBUG`, `INFO`, `WARNING`, `ERROR`, `CRITICAL`, `ALERT`, `EMERGENCY` (const) | Log level constants mapping to `Psr\Log\LogLevel`. |
| `$enable` (bool) | Controls whether logging is enabled globally. Default `true`. |
| `$fullStack` (bool) | Includes the full tracking stack when appending trace info. Default `false`. |
| `$depth` (int) | Sets the tracking stack depth. Default `0` (unlimited). |
| `$backTrace` (bool) | Enables backtrace logging. Default `true`. |
| `$msgFirst` (bool) | Places the log message before the trace output. Default `false`. |
| `$lineBreak` (bool) | Adds a line break between tracking information and log message. Default `false`. |

#### Inherited from traits (see [`Trait.md`](Trait.md))

| Trait | Inherited Members |
| :--- | :--- |
| `PropertyCtrl` | `__get(string $prop): mixed`<br>`__set(string $prop, mixed $value): void`<br>`massGetter(array $propList): mixed`<br>`massSetter(array $propList): array`<br>`getElemByPath(string $prop, string $path = ""): mixed`<br>`setElemByPath(string $prop, string $path, mixed $value): bool`<br>`isTrue(mixed $value, mixed $matchValue = null): bool` |

### `SysLogFactory`

| Method | Description |
| :--- | :--- |
| `static createFromConfig(Config $config): SysLog` | Reads `Log` configurations and instantiates a `SysLog` object. |
| `static registerContainerBindings(Container $container): void` | Binds the `SysLog` instance to the DI container. |
| `static getDefinitionsFromContainer(): array` | Returns container definitions that resolve `SysLog` at runtime. |

## Config Reference

The SysLog group reads from the `Log` configuration array.

**Important Wiring Discrepancy:** The default configuration file is located at `meowbase-data/config/SysLog/000-SysLog.php`, which `Config::loadConfig()` automatically loads into `$config->data['SysLog']` based on the folder name. However, `SysLogFactory::createFromConfig()` looks for the `Log` configuration key (`$config->getConfigByName('Log')`). Users must be aware of this discrepancy when configuring the logger.

### `000-SysLog.php`

| Key | Type | Default | Purpose |
| :--- | :--- | :--- | :--- |
| `path` | string | `MEOWBASE_DATA_PATH."/log/".MEOWBASE_CONFIG_NAME.".log"` | Path to the directory or file where logs will be stored. |
| `level` | string | `SysLog::DEBUG` | The minimum severity threshold for saving logs. |
| `enable` | bool | `true` | Enables or disables all logging globally. |
| `lineBreak` | bool | `false` | Instructs the trace output to be separated from the message by a new line. |
| `fullStack` | bool | `false` | Instructs trace generation to include the complete call stack. |
| `backTrace` | bool | `true` | Global switch to include tracking information on messages. |
| `depth` | int | `0` | *(Optional, not in default config)* Limits the tracking stack depth. |
| `option` (or `options`) | array | `[]` | Additional configuration options passed directly to `KLogger`. |
