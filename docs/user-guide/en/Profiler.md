# Profiler — Performance Measurement

[正體中文](../zh-Hant/Profiler.md)

## Design Philosophy

The Profiler group provides tools to measure and analyze the performance of your application. It allows you to record timestamps at various execution points (tags) and generate a detailed report showing the duration and percentage of time spent between these points. The system supports two drivers: a fast, memory-based profiler (`Profiler`) suitable for time-critical applications, and a file-based profiler (`ProfilerFile`) designed for large-scale applications where keeping all records in memory might be too consuming.

## How it works & when to use

- **Profiler**: Stores all timing records in memory. This is the default and recommended driver for most applications because it adds minimal overhead to the execution time.
- **ProfilerFile**: Writes timing records directly to a file as they occur, and rebuilds them from the file when generating the report. Use this only for long-running or highly memory-intensive processes where in-memory profiling is not feasible, keeping in mind that file I/O operations will slightly affect the measured times.
- **ProfilerFactory**: Centralized factory used by the Dependency Injection `Container` to build the appropriate profiler instance based on your configuration.

You will use this class when you need to identify performance bottlenecks, measure the execution time of specific code blocks, or generate an overall performance report for a request.

## Lifecycle

```text
$prgStartTime = microtime(true);     // first line of index.php / demo.php
        │
MeowBase constructs → Container resolves ProfilerInterface
        │               (ProfilerFactory + config/Profiler/000-Profiler.php)
        │
record("tag") around work …
        │
report() → formatted duration / ratio string
```

| Step | Who | What |
|------|-----|------|
| Start marker | App bootstrap | Set `$prgStartTime` (and optional `$_SERVER['REQUEST_TIME_FLOAT']`) before MeowBase |
| Resolve | `ProfilerFactory` | Read `driver` (`memory`\|`file`) + `enable` from `Profiler` config |
| Bind | `MeowBase` | `$meow->profiler` = `ProfilerInterface` from Container |
| Measure | `record()` | Stamp tags (and optional groups) around expensive work |
| Summarize | `report()` | Sort by time, print duration + ratio per group |

With `enable=false`, `record()` is a no-op. `ProfilerFile` writes each stamp to `recordFile` and persists `report()` output to `reportFile`.

## Usage

1. **Access via MeowBase**: Get the profiler instance directly from the initialized `MeowBase` object.
2. **Record Timestamps**: Call `$profiler->record('tag_name')` at various points in your code to mark the time.
3. **Group Records**: Use `$profiler->setGroup('group_name')` to organize related records, or pass the group name directly to `record()`.
4. **Generate Report**: Call `$profiler->report()` at the end of your script to get a formatted string detailing the execution times and durations.

## Examples

### 1. Basic record / report via MeowBase

```php
// First line of the entry script (before MeowBase):
$prgStartTime = microtime(true);

// After MeowBase bootstrap:
$profiler = $meow->profiler;

$profiler->record('Start Database Query');
// ... perform database operations ...
$profiler->record('End Database Query');

echo $profiler->report(); // includes Application Initialization from $prgStartTime when recSysTime is on
```

### 2. Groups for related work

```php
$profiler = $meow->profiler;

$profiler->setGroup('API_Calls');
$profiler->record('Fetch User Data');
// ... fetch data ...
$profiler->record('Process User Data');

$profiler->resetGroup(); // back to GROUP_ALL
$profiler->record('Render Page');

// Or pass group on the call: $profiler->record('DB open', 'Database');
echo $profiler->report();
```

### 3. ProfilerFile for long-running / memory-heavy jobs

```php
use Paheon\MeowBase2\Profiler\ProfilerFile;

// Or set driver => "file" in meowbase-data/config/Profiler/000-Profiler.php
$fileProfiler = new ProfilerFile(
    MEOWBASE_DATA_PATH . '/cache/profiler/job-record.log',
    MEOWBASE_DATA_PATH . '/cache/profiler/job-report.log',
    true
);
$fileProfiler->record('Task 1 begin');
// ... long batch work ...
$fileProfiler->record('Task 1 end');
$report = $fileProfiler->report(); // also written to reportFile
```

### 4. `enable=false` is a no-op

```php
use Paheon\MeowBase2\Profiler\Profiler;

$profiler = new Profiler(false);
$profiler->record('This will not be recorded');
echo $profiler->report(); // still builds a minimal start/end report shell

// Config equivalent: "enable" => false in 000-Profiler.php
```

### 5. Factory from Profiler config

```php
use Paheon\MeowBase2\Profiler\ProfilerFactory;

$settings = $config->getConfigByName('Profiler');
$factory = new ProfilerFactory($settings);

$memoryProfiler = $factory->createProfiler();
$fileProfiler = $factory->createProfilerFile();
$default = $factory->createDefaultProfiler(); // respects driver memory|file
```

## Common members (concise)

- **ProfilerInterface**: `record()`, `report()`, `setGroup()`, `resetGroup()`, `GROUP_ALL`
- **Profiler**: `$enable`, `$currGroup`, `$zeroPad`
- **ProfilerFactory**: `createDefaultProfiler()`, `createProfiler()`, `createProfilerFile()`

## Public API Reference

### `ProfilerInterface`

| Method / Constant | Description |
| :--- | :--- |
| `GROUP_ALL` (const) | The default group name (`'all'`). |
| `setGroup(string $group): void` | Sets the current group for subsequent records. |
| `resetGroup(): void` | Resets the current group to `GROUP_ALL`. |
| `record(string $tag, ?string $group = null, ?float $forceTime = null): void` | Records a timestamp with a specific tag. Optionally specify a group or force a specific microtime. If `$group` is non-null, it updates the `$currGroup`. |
| `report(?bool $webLayout = null): string` | Generates and returns the performance report. If `$webLayout` is true, newlines are converted to `<br>`. |

### `Profiler` (implements `ProfilerInterface`)

| Method / Property | Description |
| :--- | :--- |
| `__construct(bool $enable = false, bool $recSysTime = true)` | Initializes the memory profiler. If `$recSysTime` is true, it attempts to record the PHP request time and global `$prgStartTime`. |
| `$enable` (bool) | Enables or disables the profiler. |
| `$currGroup` (?string) | The current group for the record. Default is `GROUP_ALL`. |
| `$zeroPad` (int) | Zero padding for the serial number in the report. Default is `5`. |

### `ProfilerFile` (extends `Profiler`)

Inherits `$enable`, `$currGroup`, and `$zeroPad` properties, as well as `setGroup()` and `resetGroup()` methods from `Profiler`.

| Method | Description |
| :--- | :--- |
| `__construct(string $recordFile, string $reportFile, bool $enable = false, bool $recSysTime = true)` | Initializes the file-based profiler, clearing the `$recordFile` to prepare for new data. |
| `record(string $tag, ?string $group = null, ?float $forceTime = null): void` | Writes the timestamp to the file. Updates `$currGroup` if `$group` is non-null. |
| `report(?bool $webLayout = null): string` | Rebuilds records from `$recordFile`, generates the report, writes it to `$reportFile`, and returns the report string. Can return error strings on failure. |

### `ProfilerFactory`

| Method | Description |
| :--- | :--- |
| `__construct(array $setting = [])` | Initializes the factory with the given settings. |
| `createProfiler(): Profiler` | Creates a memory-based `Profiler` instance. |
| `createProfilerFile(): ProfilerFile` | Creates a file-based `ProfilerFile` instance. |
| `createDefaultProfiler(): ProfilerInterface` | Creates the default profiler based on the `driver` setting (`memory` or `file`). |
| `static getDefinitions(array $setting = []): array` | Returns PHP-DI definitions using the provided settings. |
| `static registerContainerBindings(Container $container): void` | Binds the profiler instances to the DI container. |
| `static getDefinitionsFromContainer(): array` | Returns container definitions that resolve profiler settings at runtime. |

## Config Reference

The Profiler group reads from the `Profiler` configuration array.

### `000-Profiler.php`

| Key | Type | Default | Purpose |
| :--- | :--- | :--- | :--- |
| `driver` | string | `"memory"` | The profiler driver to use. Can be `"memory"` or `"file"`. |
| `enable` | bool | `true` | Enables or disables the profiler globally. |
| `recordFile` | string | `MEOWBASE_DATA_PATH."/cache/profiler/".MEOWBASE_CONFIG_NAME."-record.log"` | The file path used to store timing records (for the `file` driver only). |
| `reportFile` | string | `MEOWBASE_DATA_PATH."/cache/profiler/".MEOWBASE_CONFIG_NAME."-report.log"` | The file path used to save the generated report (for the `file` driver only). |
| `recSysTime` | bool | `true` | (Optional) If true, records PHP request time and `$prgStartTime`. Not included in the shipped config file by default. |
