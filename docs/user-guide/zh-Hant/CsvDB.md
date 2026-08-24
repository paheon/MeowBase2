# CsvDB — 將 CSV 作為輕量級的資料表存儲

[English](../en/CsvDB.md)

## 設計理念 (Design Philosophy)

`CsvDB` 組件將標準的 CSV 檔案視為一個存在於記憶體中、類似資料庫資料表的結構。它提供了基本的查詢（搜尋、自訂搜尋、取得資料列）、修改（設定資料列，以及將新增、更新、刪除操作排入隊列）和走訪（Iteration）功能。為了在併發（Concurrent）存取時維持資料的一致性，它結合了佇列（Queue）機制和檔案鎖定（File locking）功能（透過 `runQueue`），確保批次寫入變更時的安全性。此外，它也是 [CachedDB](CachedDB.md) 組件中 `CachedDBCSV` 背後的底層存儲引擎。

## 運作原理及應用場景 (How it works & when to use)

當實例化時，`CsvDB` 會將 CSV 檔案映射為陣列結構並載入記憶體。它能原生處理 Header，並自動追蹤內建的系統欄位，例如資料列 ID (Row ID)、建立日期與更新日期（即 `csvRowID`、`csvCreate`、`csvUpdate`）。你可以使用 `load()` 將整個檔案載入記憶體，使用 `setRow()` 修改它，再用 `save()` 將變更永久寫入。

對於併發環境或典型的 Web 請求中，如果只是盲目地修改記憶體中的結構再呼叫 `save()`，有可能會覆蓋掉其他請求的資料。因此，建議使用佇列方法（`queueAppend`、`queueUpdate`、`queueDelete`），隨後呼叫 `runQueue()`。此方法會讀取最新的 CSV，使用獨佔檔案鎖定在記憶體中應用已排隊的變更，最後覆寫 CSV 檔案，從而避免競爭危害（Race conditions）。

**何時使用：**
- 當你需要一個輕量級、基於檔案的資料庫，而不想設置完整的 SQL 伺服器時。
- 當處理中小型且能夠完全載入記憶體的資料集時。
- 作為透過 `CachedDBCSV` 執行 `CachedDB` 操作的底層引擎。
- 當你需要以程式化方式來操作儲存為 CSV 格式的設定檔或日誌時。

*備註：此組件利用了 `PropertyCtrl` 來對受保護的屬性提供唯讀存取，並使用 `ErrorCtrl` 來管理錯誤狀態（如 `$csv->lastError`）。*

## 生命週期概覽 (Lifecycle)

兩種寫入風格：**記憶體**（`load` / `setRow` / `save`）與 **佇列**（`queue*` / `runQueue`，適合併發安全批次更新）。檔案通常放在 `MEOWBASE_DATA_PATH . '/db/'`（例如 `meowbase-data/db/…csv`）。

```text
new CsvDB($path, $header)
    │  若檔案不存在則建立空 CSV + 系統欄位
    │  (csvRowID, csvCreate, csvUpdate + 你的 header)
    ▼
┌─── 記憶體讀寫 ───────────────┐     ┌─── 併發安全寫入 ─────────────┐
│ load()                       │     │ queueAppend / queueUpdate    │
│ setRow() / search / orderBy  │     │ / queueDelete                │
│ save()                       │     │ runQueue()（獨佔鎖）          │
└──────────────────────────────┘     │ 重用前 clearQueue()           │
                                     └──────────────────────────────┘
```

| 步驟 | 誰做 | 做什麼 |
|------|------|--------|
| 開啟／綱要 | `new CsvDB($file, $header)` | 設定路徑；前置系統欄位；不存在則建立含 Header 的檔案 |
| 載入 | `load()` | 將整份 CSV 讀入記憶體（可 Iterator） |
| 單寫者修改 | `setRow` → `save` | 改記憶體後覆寫檔案（寫入時鎖定） |
| 查詢 | `search` / `customSearch` / `getRow` | 記憶體內篩選；可選排序欄位 |
| 排序 | `orderBy` / `orderByRowID` | Medoo 風格 `ORDER` 套用在記憶體列 |
| 佇列 | `queueAppend` / `queueUpdate` / `queueDelete` | 暫存變更，尚未寫檔 |
| 提交佇列 | `runQueue()` | 鎖定檔案、套用佇列、重寫 CSV；**不會**自動 `clearQueue()` |
| 清除 | `clearQueue()` / `clearRec()` | 重置佇列或記憶體紀錄 |

Web 併發請優先 `runQueue()`；單寫者腳本或 demo 可用 `load`/`save`。

## 使用說明 (Usage)

```php
use Paheon\MeowBase2\CsvDB\CsvDB;

$csvFile = MEOWBASE_DATA_PATH . '/db/demo_users.csv';
$header = ['name', 'age', 'email', 'status'];

// 實例化（如果檔案不存在，將會建立一個包含 Header 的空檔案）
$csv = new CsvDB($csvFile, $header);
```

## 應用例子 (Examples)

### 1. 在 `meowbase-data/db` 建立、setRow、save

```php
use Paheon\MeowBase2\CsvDB\CsvDB;

$path = MEOWBASE_DATA_PATH . '/db/demo_users.csv';
$header = ['name', 'age', 'email', 'status'];
$csv = new CsvDB($path, $header);

$csv->setRow([
    'name' => 'Alice',
    'age' => 25,
    'email' => 'alice@test.com',
    'status' => 'active',
]);
$exit = $csv->save(); // 成功為 0
```

### 2. 載入、走訪、搜尋、orderBy

```php
$csv = new CsvDB($path, $header);
$csv->load();

foreach ($csv as $index => $row) {
    echo $row['name'] . ' - ' . $row['status'] . "\n";
}

$activeUsers = $csv->search([
    'AND' => [
        'status' => 'active',
        'age[>=]' => 18,
        'name[~]' => 'John', // 包含
    ],
], 'name', true);

$maxAge = $csv->getMax('age');

// Medoo 風格 ORDER，作用於記憶體資料
$csv->orderBy(['status' => 'DESC', 'name' => 'ASC']);
```

### 3. 併發安全的佇列 CRUD

```php
$csv = new CsvDB($path, $header);

$csv->queueAppend([
    'name' => 'Bob',
    'age' => 30,
    'email' => 'bob@test.com',
    'status' => 'pending',
]);
$csv->queueUpdate(['status' => 'pending'], ['status' => 'active']);
$csv->queueDelete(['status' => 'banned']);

$result = $csv->runQueue();
// ['add' => [...], 'update' => [...], 'del' => [...], 'exitCode' => 0, 'lineCount' => …]

// 佇列不會自動清除
$csv->clearQueue();
```

### 4. 調整綱要：append / remove header

```php
$csv = new CsvDB($path, ['name', 'age']);
$csv->appendHeader('email');
$csv->appendHeader('status');
// 系統欄位仍在最前：csvRowID, csvCreate, csvUpdate, …

$csv->setRow(['name' => 'Cid', 'age' => 40, 'email' => 'c@x.com', 'status' => 'active']);
$csv->save();
```

### 5. customSearch 回呼

```php
$csv->load();
$matches = $csv->customSearch(static function (array $row): bool {
    return isset($row['email']) && str_ends_with((string)$row['email'], '@example.com');
});
```

## 常用 members（精簡）

- `load()`: 將 CSV 檔案載入至記憶體。回傳退出碼。
- `save()`: 將記憶體中的資料寫入至 CSV 檔案。回傳退出碼。
- `search($criteria, $field, $asc)`: 搜尋符合特定條件的記錄。
- `orderBy($column)`: 排序記憶體中的資料。
- `queueAppend($rowRec)`: 將新紀錄排入批次新增佇列。
- `runQueue($forceUseHeader)`: 在具備鎖定的狀態下將佇列的變更應用於檔案。

## Public API Reference

### `Paheon\MeowBase2\CsvDB\CsvDB`

| Type | Member | Description |
| ---- | ------ | ----------- |
| `const` | `REC_ROW_ID` | 系統欄位名稱，用於儲存 Row ID（`csvRowID`）。 |
| `const` | `REC_CREATE_DATE` | 系統欄位名稱，用於儲存建立日期（`csvCreate`）。 |
| `const` | `REC_UPDATE_DATE` | 系統欄位名稱，用於儲存更新日期（`csvUpdate`）。 |
| `const` | `HEADER_UTF8_BOM` | UTF-8 BOM 序列。 |
| `method` | `__construct(string $csvFile, ?array $header = null)` | 初始化 CsvDB 物件；若檔案不存在則會建立之。 |
| `method` | `current(): mixed` | 回傳 Iterator 目前位置的元素。 |
| `method` | `key(): mixed` | 回傳 Iterator 目前元素的鍵值 (Key)。 |
| `method` | `next(): void` | 將 Iterator 往前移動至下一個元素。 |
| `method` | `rewind(): void` | 將 Iterator 重設至第一個元素。 |
| `method` | `valid(): bool` | 檢查 Iterator 目前的位置是否有效。 |
| `method` | `getRow(int $rowID = 0): array\|false` | 透過 Row ID 取得資料列。 |
| `method` | `setSeperator(string $seperator): void` | 設定 CSV 分隔字元（預設為 `,`）。 |
| `method` | `setEnclosure(string $enclosure): void` | 設定 CSV 括號字元（預設為 `"`）。 |
| `method` | `setEscape(string $escape): void` | 設定 CSV 跳脫字元（預設為 `\`）。 |
| `method` | `setTerminator(string $terminator): void` | 設定 CSV 換行字元（預設為 `\n`）。 |
| `method` | `setCsvFile(string $fileName): void` | 設定 CSV 檔案路徑，若無副檔名會自動補上 `.csv`。 |
| `method` | `setHeader(?array $header = null): void` | 設定 CSV 的欄位標頭 (Header)。會自動在最前面加入系統欄位（`csvRowID`, `csvCreate`, `csvUpdate`）。 |
| `method` | `setRow(array $rowRec, ?int $rowID = null): int` | 在記憶體中新增或更新一筆資料列，並回傳該筆的 Row ID。 |
| `method` | `genEmptyRec(mixed $value = ""): array` | 產生一個含有 Header 鍵值的空記錄。 |
| `method` | `createCSVFile(bool $overwrite = false): bool` | 建立一個僅包含 Header 的空 CSV 檔案。 |
| `method` | `appendHeader(string $label): void` | 將新標籤附加至 Header。 |
| `method` | `removeHeader(string $label): void` | 移除 Header 中的指定標籤。 |
| `method` | `clearRec(): void` | 清除記憶體中的所有資料紀錄。 |
| `method` | `clearQueue(): void` | 清除處理佇列 (Queue)。 |
| `method` | `queueAppend(array $rowRec): void` | 將記錄排入附加佇列。 |
| `method` | `queueDelete(array $criteria): void` | 將符合條件的記錄排入刪除佇列。 |
| `method` | `queueUpdate(array $criteria, array $rowRec): void` | 將符合條件的記錄排入更新佇列。 |
| `method` | `runQueue(bool $forceUseHeader = false): array` | 在鎖定檔案的情況下處理佇列。回傳包含 `add`, `update`, `del`, `exitCode`, 及 `lineCount` 的操作結果陣列。若 `$forceUseHeader` 為 true，則強制將目前的類別 Header 寫入檔案，而非保留檔案原有的 Header。 |
| `method` | `load(?string $fileName = null): int` | 從 CSV 檔案中讀取所有資料到記憶體。回傳退出碼（0 代表成功）。 |
| `method` | `save(?string $fileName = null): int` | 將記憶體中的所有資料寫入到 CSV 檔案。回傳退出碼（0 代表成功）。 |
| `method` | `search(array $criteria = [], ?string $field = null, bool $asc = true): array\|false` | 依照條件搜尋紀錄，可選依特定欄位排序。實務上必定回傳 `array`（無符合時為空陣列）。 |
| `method` | `getMin(string $field): mixed` | 取得特定欄位的最小值。 |
| `method` | `getMax(string $field): mixed` | 取得特定欄位的最大值。 |
| `method` | `customSearch(callable $function): array\|false` | 使用自訂的 Callback 函數搜尋。實務上必定回傳 `array`（無符合時為空陣列）。 |
| `method` | `orderByRowID(bool $asc = true): void` | 以 Row ID 對記憶體資料進行排序。 |
| `method` | `orderBy(string\|array $column): void` | 依照一個或多個欄位排序記憶體中的資料（Medoo 風格的 `ORDER` 陣列格式）。 |

#### 繼承自 Traits (Inherited from traits，參見 [`Trait.md`](Trait.md))

| Trait | 繼承的 Members |
| :--- | :--- |
| `PropertyCtrl` | `__get(string $prop): mixed`（可讀取 `$lastError`）<br>`__set(string $prop, mixed $value): void`<br>`massGetter(array $propList): mixed`<br>`massSetter(array $propList): array`<br>`getElemByPath(string $prop, string $path = ""): mixed`<br>`setElemByPath(string $prop, string $path, mixed $value): bool`<br>`isTrue(mixed $value, mixed $matchValue = null): bool` |
| `ErrorCtrl` | `throwException(string $message, int $code = 0, ?\Throwable $previous = null): void` |

## Config Reference

`CsvDB` 沒有專用的設定檔。

如果想在統一的資料庫抽象層中使用它並利用依賴注入 (DI)，請參閱 [CachedDB](CachedDB.md) 的設定說明。否則，您可以直接透過建構子參數（傳入檔案路徑及 Header 陣列）實例化並管理 `CsvDB`。
