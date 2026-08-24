# Tools — 環境、URL 與路徑工具集

[English](../en/Tools.md)

## 設計理念 (Design Philosophy)

Tools 命名空間集結了數個獨立且輕量的通用基礎設施工具。它們提供了用於路徑操作、URL 解析、MIME 類型轉換、密碼產生以及 PHP 環境探測的物件導向與靜態輔助方法。透過將這些功能封裝成職責明確的獨立類別，框架避免了汙染全域命名空間，同時確保這些操作穩定、經過測試且易於使用。

## 運作原理及應用場景 (How it works & when to use)

- **File**: 負責目錄路徑處理、產生唯一暫存檔、刪除目錄以及建立與解壓縮 ZIP 檔案。
- **Url**: 解析與組合 URL，並能以設定好的基底 (home) URL 為基礎，在相對路徑與絕對 URL 之間進行轉換。
- **Mime**: 透過 `finfo` 以及內建的靜態對應表，從檔案副檔名或實際檔案內容中解析出 MIME 類型與標準別名。
- **Password**: 高度可設定的工具，能依據強度規則（最少大寫、符號等）產生隨機密碼，並安全地進行驗證與雜湊處理。
- **PHPTools**: 靜態輔助工具，用以檢查環境狀態，例如確認腳本是否運行於 CLI 模式、檢查特定函數是否被 `php.ini` 禁用、提取 session 資訊或產生類別的傾印 (class dump)。
- **應用場景 (When to use)**: 當你需要標準且可靠地處理 URL、檔案、密碼或查詢系統環境時，請使用這些工具，而非自行撰寫正規表示式 (regex) 或呼叫 shell 指令。

## 生命週期概覽 (Lifecycle)

Tools 不是單一管線 — 選定工具、設定 home / 規則，再呼叫輔助方法。常見流程：

```text
Url          File              Mime              Password           PHPTools
────         ────              ────              ────────           ────────
setHome  →   setHome / path →  （可選 DB）→      強度規則 →         （靜態）
genUrl /     uniqueFile /      ext2Mime /        genPassword /      isCLI /
rel2full     zip / unzip       file2Mime         hash + check       classDump
```

| 步驟 | 誰做 | 做什麼 |
|------|------|--------|
| 選擇工具 | 應用程式 | Url / File / Mime / Password / PHPTools |
| 設定 | 建構子 / setters | 基底路徑、密碼規則、可選 MIME DB 路徑 |
| 操作 | 實例或靜態方法 | 組路徑/URL、解析 MIME、產生/驗證密碼、探測 SAPI |
| 副作用 | File / Password | 暫存檔、ZIP、雜湊憑證 — 用完請清理暫存 |

Tools 沒有框架層事件；可在 Model、CLI 或其他元件中直接呼叫。

## 使用說明 (Usage)

```php
use Paheon\MeowBase2\Tools\File;
use Paheon\MeowBase2\Tools\Url;
use Paheon\MeowBase2\Tools\PHPTools;

// File 應用
$temp = (new File())->uniqueFile('/tmp', 'my_prefix_');

// URL 應用
$url = new Url('https://example.com/app', true);
$fullPath = $url->genUrl('user/profile', ['id' => 123]);

// PHPTools 應用
$isCLI = PHPTools::isCLI();
```

## 應用例子 (Examples)

### 1. Url：設定 home → 絕對 / 相對連結

```php
use Paheon\MeowBase2\Tools\Url;

$url = new Url('https://example.com/app', true);
$full = $url->genUrl('users/profile', ['id' => 123, 'view' => 'full'], 'section1', true);
$rel  = $url->genUrl('users/profile', ['id' => 123], '', false);

echo $url->rel2full('users/list');                 // 相對於 home
echo $url->full2rel('https://example.com/app/x');  // 轉成相對路徑
echo Url::composeUrl('https', 'example.com', 443, '/a', ['q' => 1]);
```

### 2. File：唯一暫存檔 + zip / unzip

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

### 3. Mime：副檔名、檔案內容、別名

```php
use Paheon\MeowBase2\Tools\Mime;

$mime = new Mime(); // 內建 MimeData；空路徑則略過系統 DB
echo $mime->ext2Mime('json');                      // application/json
echo $mime->file2Mime('/path/to/image.png');       // image/png（經 finfo）
echo $mime->alias2Mime('application/javascript');  // text/javascript
echo $mime->mime2Icon('image/png');                // image-x-generic
```

### 4. Password：產生、驗證規則、雜湊、比對

```php
use Paheon\MeowBase2\Tools\Password;

$pwd = new Password([
    'minLength' => 10,
    'maxLength' => 16,
    'algorithm' => 'sha256',
    'salt' => 'my-random-salt-string',
]);

$plain = $pwd->genPassword();
$pwd->validatePassword($plain);              // 符合規則則 true
$hash = $pwd->getPasswordHash($plain);
$pwd->checkPassword($plain, $hash);          // true
$pwd->checkPassword('wrong', $hash);         // false
$pwd->validatePassword('short');             // false
```

### 5. PHPTools：CLI / Web 與環境檢查

```php
use Paheon\MeowBase2\Tools\PHPTools;

if (PHPTools::isCLI()) {
    PHPTools::startCLISession();
}
if (PHPTools::isWeb()) {
    // MeowBase webAccess 時可用 Request / Response
}
PHPTools::chkDisabledFunction('exec'); // 0 = 啟用
echo PHPTools::classDump(Url::class);
```

## 常用 members（精簡）

- **File**: `trimPath()`, `getFileName()`, `uniqueFile()`, `zip()`, `unzip()`
- **Url**: `rel2full()`, `full2rel()`, `genUrl()`, `composeUrl()`
- **Mime**: `ext2Mime()`, `file2Mime()`, `alias2Mime()`
- **Password**: `genPassword()`, `getPasswordHash()`, `checkPassword()`, `validatePassword()`
- **PHPTools**: `isCLI()`, `isWeb()`, `classDump()`, `chkDisabledFunction()`

## Public API Reference

### `Paheon\MeowBase2\Tools\File`

| Type | Member | Description |
| ---- | ------ | ----------- |
| `method` | `__construct(?string $home = null)` | 透過可選的基底目錄初始化 File 工具。 |
| `method` | `setHome(?string $home = null): void` | 設定或移除基底目錄路徑。 |
| `method` | `setHomeToCurrent(): void` | 將基底目錄設為當前工作目錄。 |
| `method` | `static trimPath(string $path): string` | 格式化路徑中的斜線。 |
| `method` | `static isAbsolutePath(string $path): bool` | 判斷給定路徑是否為絕對路徑。 |
| `method` | `genFile(string $relativePath, array $substituteList = []): string` | 結合基底目錄建立絕對路徑，並替換佔位符。 |
| `method` | `static getFilePath(string $fileWithPath): string` | 回傳路徑中的目錄部分。 |
| `method` | `static getFileName(string $fileWithPath): string` | 回傳路徑中的主檔名。 |
| `method` | `static getFileExt(string $fileWithPath): string` | 回傳副檔名。 |
| `method` | `removeAll(string $directory = "", bool $removeDir = true, bool $recursive = true, bool $underHome = true, bool $ignoreError = true): bool` | 遞迴刪除目錄或檔案。 |
| `method` | `uniqueFile(string $path = "", string $prefix = ""): mixed` | 建立並回傳一個唯一的暫存檔案路徑。 |
| `method` | `tempFile(?string &$filePath = null): mixed` | 回傳一個暫存檔案資源流（關閉時會自動刪除）。 |
| `method` | `zip(string\|array $sources, string $destination, bool $overwrite = true): bool` | 將檔案或目錄壓縮成 ZIP 檔。 |
| `method` | `unzip(string $zipFile, string $destination, array\|string\|null $fileList = null, bool $createDir = true): bool` | 將 ZIP 壓縮檔解壓縮至目標目錄。 |
| `method` | `unzipFromString(string $zipString, string $destination, array\|string\|null $fileList = null, bool $createDir = true): bool` | 將字串格式的 ZIP 壓縮內容解壓縮。 |
| `method` | `__toString(): string` | 回傳基底 (home) 路徑。 |

#### 繼承自 traits (參考 [`Trait.md`](Trait.md))

| Trait | Inherited Members |
| :--- | :--- |
| `ErrorCtrl` | `throwException(string $message = "", int $code = 0, ?\Throwable $previous = null): void`<br>`$exceptionClass` (string) |

### `Paheon\MeowBase2\Tools\Url`

| Type | Member | Description |
| ---- | ------ | ----------- |
| `method` | `__construct(?string $home = null, bool $fullUrl = false)` | 使用基底 URL 初始化 Url 工具。 |
| `method` | `setHome(?string $home = null): void` | 設定基底 (home) URL。 |
| `method` | `full2rel(string $fullUrl): ?string` | 將絕對 URL 轉換為基於 home 的相對路徑。 |
| `method` | `rel2full(string $relUrl): ?string` | 將相對路徑轉換為包含 home 的絕對 URL。 |
| `method` | `static joinPath(string $path1, ?string $path2 = null): string` | 乾淨地連接兩個 URL 路徑片段。 |
| `method` | `genUrl(string $path, array $query = [], string $fragment = "", ?bool $fullUrl = null): string` | 建立包含 query string 與 fragment 的完整 URL。 |
| `method` | `static composeUrl(string $scheme = "", string $host = "", ?int $port = null, string $path = "", string\|array $query = "", string $fragment = ""): string` | 透過組件靜態組合出一個 URL。 |
| `method` | `static modifyUrl(string $srcUrl, array $replace): string` | 修改現有 URL 的特定部分（例如更新 query string）。 |
| `method` | `urlInfo(string $url, array $curlOptList = []): array\|false` | 透過 cURL 獲取 URL 的 Header 資訊。 |
| `method` | `__toString(): string` | 回傳基底 (home) URL。 |

#### 繼承自 traits (參考 [`Trait.md`](Trait.md))

| Trait | Inherited Members |
| :--- | :--- |
| `ErrorCtrl` | `throwException(string $message = "", int $code = 0, ?\Throwable $previous = null): void`<br>`$exceptionClass` (string) |

### `Paheon\MeowBase2\Tools\Mime`

| Type | Member | Description |
| ---- | ------ | ----------- |
| `method` | `__construct(?string $globs2File = null, ?string $aliasesFile = null, ?string $genericIconsFile = null)` | 透過可選的 freedesktop DB 檔案初始化 MIME 解析器。 |
| `method` | `static detectMimeInfoPath(string $name): string` | 自動偵測 Linux 系統中的 Shared MIME-Info 路徑。 |
| `method` | `file2Mime(mixed $file): string\|false` | 使用 `finfo` 依據實際內容或副檔名解析檔案的 MIME 類型。 |
| `method` | `ext2Mime(string $extension): string\|false` | 單純從副檔名解析 MIME 類型。 |
| `method` | `mime2Icon(string $mime): string\|false` | 回傳適用於該 MIME 類型的通用 freedesktop 圖示名稱。 |
| `method` | `alias2Mime(string $alias, bool $reverse = false): string\|false` | 在傳統/別名 MIME 類型與標準類型之間進行轉換。 |

#### 繼承自 traits (參考 [`Trait.md`](Trait.md))

| Trait | Inherited Members |
| :--- | :--- |
| `PropertyCtrl` | `__get(string $prop): mixed`<br>`__set(string $prop, mixed $value): void`<br>`massGetter(array $propList): mixed`<br>`massSetter(array $propList): array`<br>`getElemByPath(string $prop, string $path = ""): mixed`<br>`setElemByPath(string $prop, string $path, mixed $value): bool`<br>`isTrue(mixed $value, mixed $matchValue = null): bool` |
| `ErrorCtrl` | `throwException(string $message = "", int $code = 0, ?\Throwable $previous = null): void`<br>`$exceptionClass` (string) |

### `Paheon\MeowBase2\Tools\Password`

| Type | Member | Description |
| ---- | ------ | ----------- |
| `method` | `__construct(array $config)` | 依照規則初始化密碼產生/驗證器。 |
| `method` | `setMinLength(int $minLength): void` | 設定密碼長度下限。 |
| `method` | `setMaxLength(int $maxLength): void` | 設定密碼長度上限。 |
| `method` | `setMinUppercase(int $minUppercase): void` | 設定最少需要的大寫字母數量。 |
| `method` | `setMinLowercase(int $minLowercase): void` | 設定最少需要的小寫字母數量。 |
| `method` | `setMinNumber(int $minNumber): void` | 設定最少需要的數字數量。 |
| `method` | `setMinSpecial(int $minSpecial): void` | 設定最少需要的特殊符號數量。 |
| `method` | `setAlgorithm(string $algorithm): void` | 設定雜湊演算法（如 `sha256`）。 |
| `method` | `setSalt(string $salt = ""): void` | 設定靜態雜湊鹽值 (salt)。 |
| `method` | `getPasswordHash(string $password, ?string $algorithm = null): string` | 替明文密碼產生雜湊字串。 |
| `method` | `genPassword(): string` | 產生一組符合所有設定規則的安全隨機密碼。 |
| `method` | `validatePassword(string $password): bool` | 驗證明文密碼是否符合長度與字元規則。 |
| `method` | `checkPassword(string $password, string $hash): bool` | 安全地比對明文密碼與雜湊字串。 |
| `method` | `genSalt(int $length = 0): string` | 產生一段隨機的鹽值 (salt) 字串。 |

#### 繼承自 traits (參考 [`Trait.md`](Trait.md))

| Trait | Inherited Members |
| :--- | :--- |
| `PropertyCtrl` | `__get(string $prop): mixed`<br>`__set(string $prop, mixed $value): void`<br>`massGetter(array $propList): mixed`<br>`massSetter(array $propList): array`<br>`getElemByPath(string $prop, string $path = ""): mixed`<br>`setElemByPath(string $prop, string $path, mixed $value): bool`<br>`isTrue(mixed $value, mixed $matchValue = null): bool` |

### `Paheon\MeowBase2\Tools\PHPTools`

所有方法皆為 `static`。

| Type | Member | Description |
| ---- | ------ | ----------- |
| `method` | `static chkDisabledFunction(string $funcName): int` | 檢查 PHP 函數是否被禁用 (0 = 啟用, 1 = 遺失/被禁用)。 |
| `method` | `static checkPwdHashCost(float $timeTarget = 0.350): string` | 評估達到目標回應時間所需的最佳 bcrypt cost factor。 |
| `method` | `static showPHPError(bool $show = false): void` | 動態開啟或關閉 PHP 執行期錯誤報告。 |
| `method` | `static valueType(mixed $value): string` | 回傳任意變數具可讀性的型別描述字串。 |
| `method` | `static classDump(object\|string $class, bool $html = false): string` | 透過 Reflection 導出類別的方法、屬性與常數。 |
| `method` | `static startCLISession(?string $sessionID = null, ?string $savePath = null): string\|false` | 在 CLI 模式下啟動標準的 PHP Session 處理機制。 |
| `method` | `static isCLI(): bool` | 判斷腳本是否透過 PHP CLI SAPI 執行。 |
| `method` | `static isWeb(): bool` | 判斷腳本是否運行在 Web 伺服器環境中。 |
| `method` | `static getSessionInfo(): array` | 回傳當前 Session 狀態與設定的 Metadata。 |

## Config Reference

Tools 沒有專屬設定檔。`Password` 的規則在實例化時以陣列直接注入。
