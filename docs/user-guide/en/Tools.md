# Tools — Environment, URL, and Path Utilities

[正體中文](../zh-Hant/Tools.md)

## Design Philosophy

The Tools namespace groups several independent, lightweight utilities designed for common infrastructure tasks. They provide object-oriented and static helpers for path manipulation, URL parsing, MIME type resolution, password generation, and PHP environment introspection. By organizing these utilities as separate classes with clear responsibilities, the framework avoids polluting the global namespace while ensuring these operations are robust, tested, and easy to use.

## How it works & when to use

- **File**: Manages directory paths, unique temp file generation, directory removal, and ZIP archive creation/extraction.
- **Url**: Parses and composes URLs, handling conversions between relative and absolute URLs based on a base "home" URL.
- **Mime**: Resolves MIME types and canonical aliases from file extensions or file contents using `finfo` and a built-in static mapping.
- **Password**: Configurable tool to generate random passwords based on strength rules (min uppercase, symbols, etc.) and validate/hash them securely.
- **PHPTools**: Static helpers to check environment state, such as verifying if the script is running in CLI mode, checking if a function is disabled by `php.ini`, extracting session info, or generating a class dump.
- **When to use**: Use these tools whenever you need standard, reliable manipulation of URLs, files, passwords, or system environment queries, rather than writing custom regex or shell commands.

## Lifecycle

Tools are not a single pipeline — pick a utility, configure its “home” or rules, then call helpers. Typical flows:

```text
Url          File              Mime              Password           PHPTools
────         ────              ────              ────────           ────────
setHome  →   setHome / path →  (optional DB) →   config rules →     (static)
genUrl /     uniqueFile /      ext2Mime /        genPassword /      isCLI /
rel2full     zip / unzip       file2Mime         hash + check       classDump
```

| Step | Who | What |
|------|-----|------|
| Choose tool | App | Url / File / Mime / Password / PHPTools |
| Configure | Constructor / setters | Home base, strength rules, optional MIME DB paths |
| Operate | Instance or static method | Build paths/URLs, resolve MIME, generate/verify passwords, probe SAPI |
| Side effects | File / Password | Temp files, ZIP archives, hashed credentials — clean up temps when done |

There is no framework-owned lifecycle event for Tools; call them from Models, CLI scripts, or other components as needed.

## Usage

```php
use Paheon\MeowBase2\Tools\File;
use Paheon\MeowBase2\Tools\Url;
use Paheon\MeowBase2\Tools\PHPTools;

// File usage
$temp = (new File())->uniqueFile('/tmp', 'my_prefix_');

// URL usage
$url = new Url('https://example.com/app', true);
$fullPath = $url->genUrl('user/profile', ['id' => 123]);

// PHPTools usage
$isCLI = PHPTools::isCLI();
```

## Examples

### 1. Url: home base → absolute / relative links

```php
use Paheon\MeowBase2\Tools\Url;

$url = new Url('https://example.com/app', true);
$full = $url->genUrl('users/profile', ['id' => 123, 'view' => 'full'], 'section1', true);
$rel  = $url->genUrl('users/profile', ['id' => 123], '', false);

echo $url->rel2full('users/list');                 // under home
echo $url->full2rel('https://example.com/app/x');  // relative to home
echo Url::composeUrl('https', 'example.com', 443, '/a', ['q' => 1]);
```

### 2. File: unique temp + zip / unzip

```php
use Paheon\MeowBase2\Tools\File;

$file = new File();
$unique = $file->uniqueFile(sys_get_temp_dir(), 'meowtest_');
file_put_contents($unique, "payload\n");

$file->zip([$unique], sys_get_temp_dir() . '/assets.zip');
$file->unzip(sys_get_temp_dir() . '/assets.zip', sys_get_temp_dir() . '/extracted');

echo File::getFileName('/var/www/index.html'); // "index.html"
echo File::getFileExt($unique);
```

### 3. Mime: extension, file content, alias

```php
use Paheon\MeowBase2\Tools\Mime;

$mime = new Mime(); // built-in MimeData map; empty paths skip system DB
echo $mime->ext2Mime('json');                      // application/json
echo $mime->file2Mime('/path/to/image.png');       // image/png (via finfo)
echo $mime->alias2Mime('application/javascript');  // text/javascript
echo $mime->mime2Icon('image/png');                // image-x-generic
```

### 4. Password: generate, validate, hash, verify

```php
use Paheon\MeowBase2\Tools\Password;

$pwd = new Password([
    'minLength' => 10,
    'maxLength' => 16,
    'algorithm' => 'sha256',
    'salt' => 'my-random-salt-string',
]);

$plain = $pwd->genPassword();
$pwd->validatePassword($plain);              // true if rules met
$hash = $pwd->getPasswordHash($plain);
$pwd->checkPassword($plain, $hash);          // true
$pwd->checkPassword('wrong', $hash);         // false
$pwd->validatePassword('short');             // false
```

### 5. PHPTools: CLI vs web and environment checks

```php
use Paheon\MeowBase2\Tools\PHPTools;

if (PHPTools::isCLI()) {
    PHPTools::startCLISession();
}
if (PHPTools::isWeb()) {
    // Request / Response available when MeowBase webAccess
}
PHPTools::chkDisabledFunction('exec'); // 0 = enabled
echo PHPTools::classDump(Url::class);
```

## Common members (concise)

- **File**: `trimPath()`, `getFileName()`, `uniqueFile()`, `zip()`, `unzip()`
- **Url**: `rel2full()`, `full2rel()`, `genUrl()`, `composeUrl()`
- **Mime**: `ext2Mime()`, `file2Mime()`, `alias2Mime()`
- **Password**: `genPassword()`, `getPasswordHash()`, `checkPassword()`, `validatePassword()`
- **PHPTools**: `isCLI()`, `isWeb()`, `classDump()`, `chkDisabledFunction()`

## Public API Reference

### `Paheon\MeowBase2\Tools\File`

| Type | Member | Description |
| ---- | ------ | ----------- |
| `method` | `__construct(?string $home = null)` | Initializes the File tool with an optional base directory. |
| `method` | `setHome(?string $home = null): void` | Sets or unsets the base directory path. |
| `method` | `setHomeToCurrent(): void` | Sets the base directory to the current working directory. |
| `method` | `static trimPath(string $path): string` | Normalizes slashes in a file path. |
| `method` | `static isAbsolutePath(string $path): bool` | Checks if a given path is an absolute path. |
| `method` | `genFile(string $relativePath, array $substituteList = []): string` | Builds an absolute file path from the base directory, replacing placeholders. |
| `method` | `static getFilePath(string $fileWithPath): string` | Returns the directory portion of a path. |
| `method` | `static getFileName(string $fileWithPath): string` | Returns the base file name of a path. |
| `method` | `static getFileExt(string $fileWithPath): string` | Returns the file extension. |
| `method` | `removeAll(string $directory = "", bool $removeDir = true, bool $recursive = true, bool $underHome = true, bool $ignoreError = true): bool` | Recursively removes a directory or file. |
| `method` | `uniqueFile(string $path = "", string $prefix = ""): mixed` | Creates and returns a unique temporary file path. |
| `method` | `tempFile(?string &$filePath = null): mixed` | Returns a temporary file resource stream (auto-deleted on close). |
| `method` | `zip(string\|array $sources, string $destination, bool $overwrite = true): bool` | Compresses files or directories into a ZIP archive. |
| `method` | `unzip(string $zipFile, string $destination, array\|string\|null $fileList = null, bool $createDir = true): bool` | Extracts a ZIP archive to a destination directory. |
| `method` | `unzipFromString(string $zipString, string $destination, array\|string\|null $fileList = null, bool $createDir = true): bool` | Extracts a ZIP archive provided as a raw string. |
| `method` | `__toString(): string` | Returns the base home path. |

#### Inherited from traits (see [`Trait.md`](Trait.md))

| Trait | Inherited Members |
| :--- | :--- |
| `ErrorCtrl` | `throwException(string $message = "", int $code = 0, ?\Throwable $previous = null): void`<br>`$exceptionClass` (string) |

*Note: Access `$lastError` via `PropertyCtrl` mapping if mixed in elsewhere, but `File` only uses `ErrorCtrl` directly. In `File`, `$lastError` is protected but may be read by children.*

### `Paheon\MeowBase2\Tools\Url`

| Type | Member | Description |
| ---- | ------ | ----------- |
| `method` | `__construct(?string $home = null, bool $fullUrl = false)` | Initializes the Url tool with a base URL. |
| `method` | `setHome(?string $home = null): void` | Sets the home base URL. |
| `method` | `full2rel(string $fullUrl): ?string` | Converts an absolute URL to a relative path against the home URL. |
| `method` | `rel2full(string $relUrl): ?string` | Converts a relative path into an absolute URL using the home URL. |
| `method` | `static joinPath(string $path1, ?string $path2 = null): string` | Combines two URL path segments cleanly. |
| `method` | `genUrl(string $path, array $query = [], string $fragment = "", ?bool $fullUrl = null): string` | Builds a complete URL with query string and fragment. |
| `method` | `static composeUrl(string $scheme = "", string $host = "", ?int $port = null, string $path = "", string\|array $query = "", string $fragment = ""): string` | Statically constructs a URL from its distinct components. |
| `method` | `static modifyUrl(string $srcUrl, array $replace): string` | Modifies parts of an existing URL (e.g. updating the query string). |
| `method` | `urlInfo(string $url, array $curlOptList = []): array\|false` | Fetches URL header metadata using cURL. |
| `method` | `__toString(): string` | Returns the home base URL. |

#### Inherited from traits (see [`Trait.md`](Trait.md))

| Trait | Inherited Members |
| :--- | :--- |
| `ErrorCtrl` | `throwException(string $message = "", int $code = 0, ?\Throwable $previous = null): void`<br>`$exceptionClass` (string) |

### `Paheon\MeowBase2\Tools\Mime`

| Type | Member | Description |
| ---- | ------ | ----------- |
| `method` | `__construct(?string $globs2File = null, ?string $aliasesFile = null, ?string $genericIconsFile = null)` | Initializes MIME resolver with optional freedesktop DB files. |
| `method` | `static detectMimeInfoPath(string $name): string` | Auto-detects Linux shared MIME-Info paths. |
| `method` | `file2Mime(mixed $file): string\|false` | Resolves MIME type using `finfo` based on physical file contents or fallback to extension. |
| `method` | `ext2Mime(string $extension): string\|false` | Resolves MIME type solely from a file extension. |
| `method` | `mime2Icon(string $mime): string\|false` | Returns a generic freedesktop icon name for the MIME type. |
| `method` | `alias2Mime(string $alias, bool $reverse = false): string\|false` | Converts legacy/alias MIME types to canonical types (or vice-versa). |

#### Inherited from traits (see [`Trait.md`](Trait.md))

| Trait | Inherited Members |
| :--- | :--- |
| `PropertyCtrl` | `__get(string $prop): mixed`<br>`__set(string $prop, mixed $value): void`<br>`massGetter(array $propList): mixed`<br>`massSetter(array $propList): array`<br>`getElemByPath(string $prop, string $path = ""): mixed`<br>`setElemByPath(string $prop, string $path, mixed $value): bool`<br>`isTrue(mixed $value, mixed $matchValue = null): bool` |
| `ErrorCtrl` | `throwException(string $message = "", int $code = 0, ?\Throwable $previous = null): void`<br>`$exceptionClass` (string) |

### `Paheon\MeowBase2\Tools\Password`

| Type | Member | Description |
| ---- | ------ | ----------- |
| `method` | `__construct(array $config)` | Initializes the password generator/validator with rules. |
| `method` | `setMinLength(int $minLength): void` | Sets minimum password length. |
| `method` | `setMaxLength(int $maxLength): void` | Sets maximum password length. |
| `method` | `setMinUppercase(int $minUppercase): void` | Sets minimum required uppercase letters. |
| `method` | `setMinLowercase(int $minLowercase): void` | Sets minimum required lowercase letters. |
| `method` | `setMinNumber(int $minNumber): void` | Sets minimum required digits. |
| `method` | `setMinSpecial(int $minSpecial): void` | Sets minimum required special symbols. |
| `method` | `setAlgorithm(string $algorithm): void` | Sets hashing algorithm (e.g. `sha256`). |
| `method` | `setSalt(string $salt = ""): void` | Sets the static hashing salt. |
| `method` | `getPasswordHash(string $password, ?string $algorithm = null): string` | Generates a hashed string for a plaintext password. |
| `method` | `genPassword(): string` | Generates a random secure password matching all configured rules. |
| `method` | `validatePassword(string $password): bool` | Validates if a plaintext password meets length and character rules. |
| `method` | `checkPassword(string $password, string $hash): bool` | Compares a plaintext password against a hash securely. |
| `method` | `genSalt(int $length = 0): string` | Generates a random salt string. |

#### Inherited from traits (see [`Trait.md`](Trait.md))

| Trait | Inherited Members |
| :--- | :--- |
| `PropertyCtrl` | `__get(string $prop): mixed`<br>`__set(string $prop, mixed $value): void`<br>`massGetter(array $propList): mixed`<br>`massSetter(array $propList): array`<br>`getElemByPath(string $prop, string $path = ""): mixed`<br>`setElemByPath(string $prop, string $path, mixed $value): bool`<br>`isTrue(mixed $value, mixed $matchValue = null): bool` |

### `Paheon\MeowBase2\Tools\PHPTools`

All methods are `static`.

| Type | Member | Description |
| ---- | ------ | ----------- |
| `method` | `static chkDisabledFunction(string $funcName): int` | Checks if a PHP function is disabled (0 = enabled, 1 = missing/disabled). |
| `method` | `static checkPwdHashCost(float $timeTarget = 0.350): string` | Benchmarks the optimal bcrypt cost factor for a target response time. |
| `method` | `static showPHPError(bool $show = false): void` | Toggles PHP runtime error reporting on/off dynamically. |
| `method` | `static valueType(mixed $value): string` | Returns a human-readable string type description of any variable. |
| `method` | `static classDump(object\|string $class, bool $html = false): string` | Reflects and dumps a class's methods, properties, and constants. |
| `method` | `static startCLISession(?string $sessionID = null, ?string $savePath = null): string\|false` | Starts a standard PHP session handler when running in CLI mode. |
| `method` | `static isCLI(): bool` | Returns true if the script is executing via the PHP CLI SAPI. |
| `method` | `static isWeb(): bool` | Returns true if the script is running in a web server context. |
| `method` | `static getSessionInfo(): array` | Returns metadata regarding the current session state and settings. |

## Config Reference

There is no dedicated configuration file for Tools. Rules for `Password` are passed directly via array injection upon instantiation.
