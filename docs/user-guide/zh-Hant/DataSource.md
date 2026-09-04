# DataSource — 統一陣列資料層

[English](../en/DataSource.md)

## 設計理念 (Design Philosophy)

`DataSource` 把各種後端——經 [CachedDB](CachedDB.md) 的 SQL 或 CSV、JSON 檔、序列化或記憶體陣列、以及經 [JsonAPI](API.md) 的 HTTP JSON API——都呈現成**關聯陣列的陣列**。呼叫端型別提示 `DataSource`，並使用**應用欄位名稱**。類別負責欄位對應、驗證、轉換與計算欄位；實體 I/O 由可抽換的 adapter 負責。v1 沒有 `DataSourceInterface`。

寫入是選擇性的：讀取永遠可用；只有 adapter `canWrite()` 為真時才能寫。v1 沒有 factory、也沒有設定目錄——用一個 `MeowBase` 實例、一個 adapter、一份 schema 陣列直接建構 `DataSource`。

## 運作原理及應用場景 (How it works & when to use)

`DataSource` 是具體類別（沒有公開介面），並包裝一個 `SourceAdapterInterface`。每個實例綁定**一個資源**（一張表／一個檔／一個集合）。呼叫端不必傳資料表名稱。Join 留在 CachedDB；[Model](Model.md) 可以組合兩個 DataSource。

整檔 CSV/JSON/serialize 清單使用 `FileSourceAdapter`。表格型 CSV（快取、`csvRowID`、佇列寫入）仍使用 `CachedDBSourceAdapter` 搭配 CachedDB 的 CSV 引擎。

`$columns` 與 `$where` 使用**應用**欄位名稱。Medoo 風格的運算子後綴會保留（`age[>]` → `user_age[>]`）。保留的 `$where` 鍵（`AND`、`OR`、`ORDER`、`LIMIT`、`GROUP`、`HAVING`、`MATCH`）不當成欄位。Adapter 回傳原始陣列後，DataSource 把來源鍵對應成應用鍵、依 `type` 轉型、驗證 `required`、執行 `transform`，再執行 `calc`。`has()` 與 `count()` 走同一套擷取 + 管線，再計算剩下的列——被略過的無效列不計入，v1 也不走 CachedDB 的 `COUNT(*)` 捷徑。

**應用場景：**
- 當 [Model](Model.md) 或 controller 要用同一套陣列契約對 SQL、CSV、JSON 或 API 存取資料時。
- 當實體欄位名稱與應用欄位不同，或需要型別轉型、必填檢查、入站轉換、計算欄位時。
- 當寫入必須是選擇性的（`canWrite()`），例如唯讀 JSON API。

*注意：`DataSource` 與 adapters 使用 `PropertyCtrl` 防止動態建立屬性，並以 `ErrorCtrl` 處理 `lastError`／`useException`。*

## 生命週期概覽 (Lifecycle)

以 `MeowBase` + 一個 adapter + 一份 schema 建構。讀取一律經管線水合；寫入只在 `canWrite()` 時反向對應並持久化。

```text
new DataSource($meow, $adapter, $schema)
        │  應用欄位名稱
        ▼
    反向對應 $columns / $where
        │
        ▼
SourceAdapterInterface   （來源欄位名稱、原始陣列）
        │
   ┌────┼────────────┬──────────────┬─────────────┐
Array  CachedDB     File           Api
        │
        ▼
對應 → 型別 → 驗證 → transform → calc → 投影 $columns
        │
        ├─ 讀取  select / get / has / count
        └─ 寫入  insert / update / delete   （僅當 canWrite()）
```

| 步驟 | 誰做 | 做什麼 |
|------|------|--------|
| 建立 | 應用程式 | `new DataSource($meow, $adapter, $schema)`；v1 沒有 factory |
| 反向對應 | `DataSource` | `$where`／`$columns` 的應用名稱 → 來源名稱（保留運算子後綴） |
| 擷取 | Adapter | 帶來源鍵的原始陣列 |
| 管線 | `DataSource` | 對應 → 型別轉型 → required／type 驗證 → transform → calc → 投影 |
| `has`／`count` | `DataSource` | 與 `select` 同一管線，再計算剩下的列 |
| 寫入 | `DataSource` | 若 `canWrite()`：驗證應用 payload、去掉 calc／readonly、反向對應、adapter 持久化 |

空 schema 代表恆等對應（保留所有來源鍵）。非空 schema 是嚴格的：讀取時丟棄未列出的來源鍵；寫入時丟棄未列出的應用鍵。

預設 `skipInvalid = true`：無效讀取列會被略過、寫入 SysLog，並設定 `lastError`——即使 `useException = true` 亦然。設 `skipInvalid = false` 則中止讀取（`select` → `[]`，`get` → `null`）；若 `useException = true`，該中止會丟例外。

## 使用說明 (Usage)

```php
use Paheon\MeowBase2\DataSource\DataSource;
use Paheon\MeowBase2\DataSource\Adapter\CachedDBSourceAdapter;

$adapter = new CachedDBSourceAdapter($cachedDb, 'users');
$ds = new DataSource($meow, $adapter, [
    'id'     => ['source' => 'user_id', 'type' => 'int', 'readonly' => true],
    'email'  => ['type' => 'string', 'required' => true],
    'status' => ['type' => 'string'],
]);
$ds->skipInvalid = true;   // 預設 true
$rows = $ds->select(null, ['status' => 'active']);
```

`$meow` 與 `$adapter` 禁止寫入。`schema` 與 `skipInvalid` 可經 PropertyCtrl 寫入。

v1 **沒有** `meowbase-data/config/DataSource/`。請自行建構 adapter 再傳入。

## Schema — 每個欄位能控制什麼

`$schema` 是關聯陣列。**鍵是應用欄位名稱**（`$where`／`$columns`／寫入 payload 使用的名字）。**值是該欄的 spec 陣列。** 建構後仍可寫入（`$ds->schema = …`）。

```php
$schema = [
    'id'     => ['source' => 'user_id', 'type' => 'int', 'readonly' => true],
    'email'  => ['type' => 'string', 'required' => true, 'transform' => $fn],
    'label'  => ['calc' => $fn],
];
```

v1 只認這些 spec 鍵：`source`、`type`、`required`、`readonly`、`transform`、`calc`。其他鍵會被忽略。

### 空 schema 與非空 schema

| Schema | 讀取 | 寫入 | `$where`／`$columns` |
| --- | --- | --- | --- |
| `[]`（空） | 恆等：保留所有來源鍵。沒有 type、required、transform、calc。 | 恆等：每個應用鍵以同名寫回來源。 | 不依欄位清單驗證。 |
| 非空 | **嚴格。** 只出現已列出的應用欄位。未列出的來源鍵會被丟棄。 | **嚴格。** 未列出的應用鍵會被丟棄，再反向對應剩下的鍵。 | 未知應用名稱會失敗（`lastError`、空結果）。Calc 名稱不能用在 `$where`。 |

非空 schema 時，adapter 會被要求取出**每一個**非 calc 的 schema `source` 欄，而不只是 `$columns` 裡的名稱。`$columns` 只負責把水合後的列**投影**出來。不要把僅引擎才有的鍵（例如 CSV 的 `csvRowID`）放進 schema，除非 SQL 上也有該欄。

### Spec 鍵（單一欄位）

每個應用欄位對應一份 spec。省略某鍵即用預設值。沒有 `calc` 的欄位會**持久化**。

#### `source`（字串，可選）

Adapter 上的實體欄、JSON 鍵或陣列鍵。

- 省略、未設或 `''` → 來源名稱等於**應用**名稱（`email` ↔ `email`）。
- 設成其他字串 → 對應那個實體名稱（`id` ↔ `user_id`）。
- Medoo 運算子後綴留在來源名稱上：`id[>]` → `user_id[>]`。
- Calc 欄位忽略 `source`（沒有後端欄）。不能對它們做過濾或 `ORDER`／`GROUP`。

#### `type`（字串，可選）

先轉型再檢查型別。**讀取：** 對應之後、`required`／`transform` 之前。**寫入：** payload 裡有該鍵才轉（insert 整份；update 只轉你送出的鍵）。沒有 `type` 則不轉型、也不做型別檢查。

允許的值：

| `type` | 轉型 | 轉型後視為合法 |
| --- | --- | --- |
| `int` | `(int)`；值為陣列或物件則原樣保留 | PHP integer |
| `float` | `(float)`；陣列或物件原樣保留 | PHP float（`double`） |
| `string` | `(string)`；陣列或物件原樣保留 | PHP string |
| `bool` | `null`、`false`、`0`、`0.0`、`''`、`'0'`、`'false'`、`'no'`（不分大小寫）為 `false`；其餘為 `true` | PHP boolean |
| `array` | 已是陣列則保留；字串若 JSON decode 成陣列則採用，否則不變 | PHP array |
| `datetime` | 數字（int／float／數字字串）→ `date('Y-m-d H:i:s', (int) $v)`；其他字串原樣保留 | 非空字串 |

未知的 `type` 字串不會轉型，也不會驗證失敗。

**讀寫同一套轉型。** 沒有寫出端 `transform`。`datetime` 會把 Unix `0` 變成 `1970-01-01 00:00:00`（伺服器時區）。若應用把 `0` 當成「空時間」，不要用 `datetime`；改用入站 `transform` 轉成時間戳，寫出時自行轉回（[UserCtrl](UserCtrl.md) 即是如此）。

對 datetime **字串**（如 `'2026-01-15 12:00:00'`）設 `type` => `int` 會得到截斷後的整數，不是時間戳。這種情況請用 `transform`，不要用 `int`。

#### `required`（bool，預設 `false`）

轉型之後，欄位必須存在且不是 `null` 或 `''`。**`0` 與 `false` 算有值。**

- **讀取：** 必填欄缺漏或空白 → 該列無效（接著看 `skipInvalid`）。
- **Insert：** payload 必須含該鍵且非空。
- **Update：** 沒送出的鍵會跳過（部分更新）。只對你實際送出的鍵檢查 `required`。

#### `readonly`（bool，預設 `false`）

只影響寫入。**讀取**仍會對應。**insert／update** 在反向對應前會去掉它，呼叫端無法寫回。仍可用在 `$where`（例如用 `id` 更新）。

#### `transform`（callable，可選）— 僅入站

在型別轉型與 `required`／`type` 驗證**之後**、`calc` **之前**，依 schema 宣告順序執行。該欄必須已出現在對應後的列上。

```php
'transform' => function (mixed $value, array $mappedRow): mixed {
    return strtolower((string) $value);
},
```

`$mappedRow` 是對應並轉型後、以**應用**名稱為鍵的列。同列已轉型的欄位看得到；calc 欄位此時還沒算。

**必須從 `DataSource` 來看是 `is_callable`。** Closure 與 public／static callable 可以。**protected** 實例方法存成 `[$this, 'method']` 從 DataSource **不可呼叫**（`is_callable` 為 false），會被默默跳過。請包一層 Closure：

```php
'transform' => fn (mixed $v, array $row): int => $this->inboundUnixTime($v, $row),
```

`transform` **不會**在寫入時執行。寫出轉換請在呼叫 `insert`／`update` 之前自行處理。

#### `calc`（callable，可選）— 只計算、永不寫入

```php
'calc' => function (array $mappedRow): mixed {
    return $mappedRow['email'] ?? '';
},
```

- 沒有後端來源。不會向 adapter 要求該欄。每次寫入都會被丟掉。
- 在**所有** `transform` 之後、依宣告順序執行。看得到已對應並 transform 過的同列欄位。
- 可以出現在 `$columns`（算出後再投影）。**不能**出現在 `$where`、`ORDER`、`GROUP`（`DataSource: cannot filter on calc field: …`）。
- 只要有 `calc`，該欄就只計算，即使同時設了 `source`。

### 管線順序

**讀取：** 反向對應 `$where`／取出來源欄 → `source` 對應成應用名 → 轉型 `type` → `required` + 型別驗證 → `transform` → `calc` → 投影 `$columns`。

**寫入：** 只保留 payload 裡有的 schema 鍵 → 對那些鍵轉型 `type` → `required`（insert：所有必填；update：只檢查送出的鍵）→ 去掉 `calc` 與 `readonly` → 反向對應成來源名稱 → adapter。

無效讀取列：預設 `skipInvalid = true` 會略過該列、SysLog、設 `lastError` 後繼續。`skipInvalid = false` 則中止整次讀取（`select` → `[]`，`get` → `null`）；若 `useException = true`，該中止會丟例外。`skipInvalid` 是 DataSource 屬性，不是 schema 鍵。

### Schema 不管的事

- Adapter、資料表、檔案或 API 路徑（建構子／adapter 選項）。
- `skipInvalid`／`useException`／`lastError`。
- 寫出端 transform 或預設值（v1 沒有 `default` 鍵）。
- Join（留在 CachedDB）。儲存體是否可寫（`adapter->canWrite()`）。

## 應用例子 (Examples)

### 1. 記憶體 Array adapter

```php
use Paheon\MeowBase2\DataSource\DataSource;
use Paheon\MeowBase2\DataSource\Adapter\ArraySourceAdapter;

$adapter = new ArraySourceAdapter([
    ['user_id' => 1, 'email' => 'Ada@Example.com'],
    ['user_id' => 2, 'email' => 'bob@example.com'],
]);
$users = new DataSource($meow, $adapter, [
    'id'    => ['source' => 'user_id', 'type' => 'int', 'readonly' => true],
    'email' => [
        'type'      => 'string',
        'required'  => true,
        'transform' => fn(mixed $v, array $row): string => strtolower((string) $v),
    ],
    'label' => ['calc' => fn(array $row): string => $row['email']],
]);

$list = $users->select(['id', 'label'], ['email[~]' => '%@example.com']);
$users->insert(['email' => 'cara@example.com']);   // canWrite() 為 true
$snapshot = $adapter->allRows();                   // 若要持久化 serialize，請自行處理
```

`fromSerialized()`／`fromSerializedFile()` 載入 PHP `unserialize` 的陣列清單。序列化檔**不會**自動存回；要持久化請用 `FileSourceAdapter($path, FileSourceAdapter::SERIALIZE)`（或 `::JSON` / `::CSV`）。

### 2. CachedDB `users` 資料表（SQL 或 CSV 引擎）

```php
use Paheon\MeowBase2\DataSource\DataSource;
use Paheon\MeowBase2\DataSource\Adapter\CachedDBSourceAdapter;

$adapter = new CachedDBSourceAdapter($cachedDb, 'users');
$users = new DataSource($meow, $adapter, [
    'id'    => ['source' => 'user_id', 'type' => 'int', 'readonly' => true],
    'email' => ['type' => 'string', 'required' => true],
    'label' => ['calc' => fn(array $row): string => $row['email']],
]);

$list = $users->select(null, [
    'email[~]' => '%@example.com',
    'ORDER'    => ['id' => 'DESC'],
    'LIMIT'    => 20,
]);
```

`$cachedDb` 可以是 `CachedDBSQL` 或 `CachedDBCSV`——同一個 adapter。引擎設定見 [CachedDB](CachedDB.md)。

### 3. POST JSON API（讀取集合，在 PHP 過濾）

```php
use Paheon\MeowBase2\API\JsonAPI;
use Paheon\MeowBase2\DataSource\DataSource;
use Paheon\MeowBase2\DataSource\Adapter\ApiSourceAdapter;

$adapter = new ApiSourceAdapter($jsonApi, [
    'path'        => '/search',
    'readMethod'  => JsonAPI::METHOD_POST,
    'readPayload' => ['q' => 'active'],
    'listPath'    => 'data/items',
    'canWrite'    => false,   // 預設；僅讀取
]);
$ds = new DataSource($meow, $adapter, [
    'id'    => ['type' => 'int'],
    'title' => ['type' => 'string'],
]);

$rows = $ds->select(null, ['title[~]' => '%report%']);
// v1 不會把 DataSource $where 送進 HTTP body；擷取後由 WhereMatcher 過濾。
```

主機、標頭與請求組裝見 [JsonAPI](API.md)。設 `canWrite` => `true`，並可選 `insertMethod`／`updateMethod`／`deleteMethod`，即可對同一 `path` 做 POST／PUT／DELETE。

## 常用 members（精簡）

- `canWrite()`：adapter 是否接受寫入。
- `select($columns, $where)`：對應後的列（永遠是陣列；無列或失敗時為空陣列）。
- `get($columns, $where)`：第一筆符合的對應列，或 `null`。
- `has($where)`／`count($where)`：先走管線再判斷存在／計數（略過無效列）。
- `insert($row)`：插入一列；成功回傳 `true`。
- `update($data, $where)`／`delete($where)`：受影響列數（失敗或無符合時為 `0`）。

## Public API Reference

### `Paheon\MeowBase2\DataSource\DataSource`

請型別提示此類別。v1 沒有 `DataSourceInterface`。`$columns` 與 `$where` 使用**應用**欄位名稱。`ORDER` 與 `LIMIT` 放在 `$where` 內，與 Medoo／[CachedDB](CachedDB.md) 相同。

| Type | Member | Description |
| ---- | ------ | ----------- |
| `method` | `__construct(MeowBase $meow, SourceAdapterInterface $adapter, array $schema = [])` | 綁定一個 adapter 與一份 schema。 |
| `method` | `canWrite(): bool` | 是否允許寫入（委派給 adapter）。 |
| `method` | `select(?array $columns = null, ?array $where = null): array` | 多筆對應列。永遠是陣列。 |
| `method` | `get(?array $columns = null, ?array $where = null): ?array` | 第一筆對應列，或 `null`。 |
| `method` | `has(?array $where = null): bool` | 管線後至少剩一列則為 true。 |
| `method` | `count(?array $where = null): int` | 管線後剩下的列數。 |
| `method` | `insert(array $row): bool` | 插入一筆應用欄位列。 |
| `method` | `update(array $data, ?array $where = null): int` | 更新符合的列；回傳受影響列數。 |
| `method` | `delete(?array $where = null): int` | 刪除符合的列；回傳受影響列數。 |
| `bool` | `$skipInvalid` | 略過無效讀取列（預設 `true`）。可寫。 |
| `array` | `$schema` | 應用欄位 schema。可寫。 |
| `string` | `$lastError` | 最後錯誤（ErrorCtrl，經 PropertyCtrl）。 |
| `bool` | `$useException` | 為 `true` 時 DataSource `fail()` 會丟例外；不覆寫 `skipInvalid`。 |

`$columns = null` 表示：完整管線後回傳每個 schema 欄位（schema 為空則回傳所有鍵）。`$columns` 中的 calc 欄位名稱不會送給 adapter；管線完成後再套用並投影。即使那些欄位沒出現在回傳的 `$columns` 裡，calc 閉包仍看得到同列已對應的欄位。

若 `$where` 指名僅 calc 的欄位，或 `$where`／`$columns` 指名非空 schema 中不存在的名稱，呼叫失敗（`lastError`，空／`null`／`false`／`0`）。`$columns` 中的 calc 名稱會保留，經管線計算後再投影。

`denyWrite` 包含 `meow` 與 `adapter`。`useException = true` 時，DataSource `fail()` 會丟例外（錯誤 `$where`／`$columns`、唯讀寫入、空讀取時 adapter 的 `lastError`、insert adapter 失敗）。Adapter `update()`／`delete()` 回傳 `0` 時只複製 `lastError`，不丟例外。`skipInvalid` 為真時，DataSource 會對每一筆被略過的無效讀取列 SysLog：`__METHOD__ . " - " . $message`。

唯讀 adapter：`insert`／`update`／`delete` 把 `lastError` 設為 `DataSource: adapter is read-only`，回傳 `false`／`0`，且不呼叫 adapter。

### Schema 鍵（摘要）

完整規則見 [Schema — 每個欄位能控制什麼](#schema--每個欄位能控制什麼)。`$schema` 的鍵是**應用**欄位名稱。v1 spec 鍵：

| Key | Meaning |
| --- | --- |
| `source` | 實體欄位／JSON 鍵。省略或 `''` 時來源名稱等於應用名稱。Calc 欄位會忽略它。 |
| `type` | `int` \| `string` \| `float` \| `bool` \| `array` \| `datetime`。對應之後、驗證之前。寫入時若 payload 有該鍵，用同一套轉型。 |
| `required` | 缺漏或空值（`''`、`null`）失敗。`0` 與 `false` 不算空。Update 只檢查你送出的鍵。 |
| `readonly` | insert／update 時去掉；讀取仍對應；可用在 `$where`。 |
| `transform` | 僅入站：`function (mixed $value, array $mappedRow): mixed`。型別轉型後執行；寫入不跑。必須從 `DataSource` 可呼叫（用 Closure，不要用 protected 的 `[$this, 'method']`）。 |
| `calc` | `function (array $mappedRow): mixed`。沒有後端來源、永不持久化。所有 `transform` 之後執行。不能過濾。 |

有 `calc` 的欄位只計算。沒有 `calc` 的欄位會持久化。未知 spec 鍵會被忽略。未知 `type` 字串不轉型、也不驗證失敗。

### `Paheon\MeowBase2\DataSource\Adapter\SourceAdapterInterface`

方法名稱與 `DataSource` 相同，但 `$columns`／`$where`／列鍵是**來源**欄位名稱。沒有 schema、對應或驗證。`canWrite()` 具權威性。

### `Paheon\MeowBase2\DataSource\Adapter\ArraySourceAdapter`

| Type | Member | Description |
| ---- | ------ | ----------- |
| `method` | `__construct(array $rows)` | 記憶體中的關聯陣列清單。 |
| `method` | `static fromSerialized(string $payload): self` | `unserialize` 陣列清單；無效 payload → `rows = []` 並設 `lastError`。 |
| `method` | `static fromSerializedFile(string $path): self` | 讀檔後呼叫 `fromSerialized`；檔案不存在時 `lastError` 含路徑。 |
| `method` | `allRows(): array` | 目前記憶體清單（含寫入後）。 |
| `method` | `canWrite(): bool` | 永遠 `true`。寫入會改清單；序列化檔不會自動存回。 |

讀寫使用 `WhereMatcher`。

### `Paheon\MeowBase2\DataSource\Adapter\CachedDBSourceAdapter`

| Type | Member | Description |
| ---- | ------ | ----------- |
| `method` | `__construct(CachedDBInterface $db, string $table)` | 一張 CachedDB 資料表（SQL 或 CSV 引擎）。 |
| `method` | `canWrite(): bool` | 永遠 `true`。 |

委派給 CachedDB，使用綁定的 `$table` 且 `join = null`。空的 `$columns` 變成 `'*'`。DataSource 的 `has`／`count` 仍走管線，不呼叫 `CachedDB::count`。

### `Paheon\MeowBase2\DataSource\Adapter\FileSourceAdapter`

| Type | Member | Description |
| ---- | ------ | ----------- |
| `method` | `__construct(string $path, string $format)` | File = list of rows. `$format` is `FileSourceAdapter::JSON`, `::CSV`, or `::SERIALIZE`. Required; not inferred from the extension. |
| `const` | `JSON` / `CSV` / `SERIALIZE` | `'json'`, `'csv'`, `'serialize'`. |
| `method` | `canWrite(): bool` | Always `true`. |

讀取時檔案不存在視為 `[]`。每次寫入會載入、以 `ArraySourceAdapter`／`WhereMatcher` 修改，再整檔覆寫。僅單行程；不是併發儲存。

- **JSON：** 物件陣列，`JSON_UNESCAPED_UNICODE`。無效 JSON 或非物件清單 → `lastError`。
- **CSV：** UTF-8 含 BOM。表頭 = 鍵的聯集（先出現者優先）。巢狀陣列／物件以 JSON 存於儲存格，若儲存格為 JSON 陣列／物件則解碼回來。空儲存格為 `''`。純量讀回為字串（`true`／`false` → `'1'`／`'0'`）。這**不是** CachedDB CSV。
- **Serialize：** PHP `serialize` 的陣列清單；`unserialize` 使用 `allowed_classes => false`。寫入時自動存檔（與 `ArraySourceAdapter::fromSerializedFile()` 不同）。

### `Paheon\MeowBase2\DataSource\Adapter\ApiSourceAdapter`

| Type | Member | Description |
| ---- | ------ | ----------- |
| `method` | `__construct(JsonAPI $api, array $options)` | 擷取 JSON 集合；`path` 必填。 |
| `method` | `canWrite(): bool` | 來自 `$options['canWrite']`（預設 `false`）。 |

**讀取選項：** `path`（必填）、`readMethod`（預設 `JsonAPI::METHOD_GET`）、`readPayload`（預設 `[]`）、`listPath`（預設 `''`；斜線路徑如 `data/items`）。空的 `listPath` 表示回應本文本身就是清單（或單一物件包成一列）。解碼後由 `WhereMatcher` 套用 DataSource `$where`。v1 **不會**把 `$where` 合併進 HTTP 請求。

**寫入選項**（僅當 `canWrite` 為真）：`insertMethod`／`updateMethod`／`deleteMethod`（預設 `POST`／`PUT`／`DELETE`）。Payload 是來源鍵列（insert／update）或反向對應後的 `$where`（delete），送到同一個 `path`。JsonAPI 傳輸錯誤會成為 adapter 的 `lastError`。

### `Paheon\MeowBase2\DataSource\WhereMatcher`

僅 Array、File、Api adapter 使用。CachedDB **不**使用它：反向對應後的 `$where` 直接傳給 CachedDB／Medoo。

支援的 Medoo 子集：相等；運算子 `[>]`、`[>=]`、`[<]`、`[<=]`、`[!]`、`[~]`（SQL LIKE；`%`／`_`）、`[IN]`（值必須是陣列）；`AND`／`OR` 群組；`ORDER` => `['field' => 'ASC'|'DESC']` 或單一欄位名稱（ASC）；`LIMIT` => `int` 或 `[offset, length]`。

不支援的運算子一律讓該條件視為不符合（列被排除）；即使 `useException` 為真也不丟例外。
