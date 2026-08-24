# DTree — 樹狀資料結構與導覽

[English](../en/DTree.md)

## 設計理念 (Design Philosophy)

DTree 提供了一個在記憶體內運作的樹狀結構 (tree data structure)，用以管理諸如目錄、選單或組織架構等階層式資料。它能自動連結父子節點、支援絕對路徑與相對路徑解析，並提供強大的迭代器以進行深度優先 (DFS) 或廣度優先 (BFS) 的尋訪。DTree 也具備 HMAC 數位簽章的序列化功能，防止狀態存入 Session 或 Cookie 時被竄改。

## 運作原理及應用場景 (How it works & when to use)

- **DTree**: 代表樹中單一節點的核心類別。根節點 (root) 通常具有空名稱且沒有父節點。節點可以在 `data` 屬性中儲存任意資料。
- **DTreeIterator**: 實作了 `Iterator` 介面的尋訪工具。它支援全域 (global) 尋訪（從根節點開始）或局部尋訪（僅限當前子樹），並可選擇使用深度優先 (DFS) 或廣度優先 (BFS) 順序。
- **路徑解析**: 路徑使用正斜線 (`/`) 分隔。絕對路徑（例如 `/A/B2`）從根節點開始計算；相對路徑（例如 `B2/B2Y` 或 `../C`）則從當前節點開始。
- **應用場景 (When to use)**: 當你需要載入、操作（新增、重新命名、移動、刪除、複製、複製節點）、排序，或是安全地序列化/反序列化複雜的階層資料時。平坦清單或簡單鍵值對請用一般 `array`；需要父子連結、路徑導覽與有序尋訪時再用 DTree。

## 生命週期概覽 (Lifecycle)

建立樹 → 路徑導覽 → 迭代器尋訪 → 可選匯出或帶簽章序列化。

```text
new DTree()  （根節點）
    │
    ├─ createNode / createByPath / loadFromArray / addNode
    │
    ├─ findByPath / getChild / getPath / moveNode / …
    │
    ├─ foreach (new DTreeIterator($node, $global, $deepFirst))
    │       DFS (deepFirst=true) 或 BFS (false)
    │       global=true → 從根；false → 僅子樹
    │
    └─ saveToArray / serialize(+HMAC)  →  loadFromArray / unserialize
```

| 步驟 | 誰做 | 做什麼 |
|------|------|--------|
| 建立根 | 應用程式 | `new DTree()` — 空名稱、無父節點 |
| 成長 | `DTree` | `createNode`、`createByPath`、`loadFromArray` |
| 導覽 | `DTree` | 絕對路徑 `/A/B` 或相對 `B2/../C`（`findByPath`） |
| 尋訪 | `DTreeIterator` | 對整棵樹或局部子樹做 DFS/BFS |
| 持久化 | `DTree` | `saveToArray` 純資料；不可信儲存用 `serialize`/`unserialize`（HMAC） |

## 使用說明 (Usage)

```php
use Paheon\MeowBase2\DTree\DTree;

$tree = new DTree();
$tree->data = 'Root';

$nodeA = $tree->createNode(['name' => 'A', 'data' => 'Data A']);
$nodeB = $tree->createNode(['name' => 'B', 'data' => 'Data B']);

// 使用相對路徑
$nodeA->createByPath('A1', ['data' => 'Data A1']);

// 使用絕對路徑
$nodeB->createByPath('/A/A2', ['data' => 'Data A2']);
```

## 應用例子 (Examples)

### 1. 建立選單 / 目錄範例樹

與 `demo.php` Test 16 相同結構：

```php
use Paheon\MeowBase2\DTree\DTree;

$tree = new DTree();
$tree->data = 'Root';
$nodeA = $tree->createNode(['name' => 'A', 'data' => 'Data A']);
$nodeB = $tree->createNode(['name' => 'B', 'data' => 'Data B']);
$nodeB2 = new DTree('B2', 'Data B2');
$nodeB->addNode($nodeB2);
$nodeB2->createNode(['name' => 'B2X', 'data' => 'Data B2X']);
$nodeB2->createNode(['name' => 'B2Y', 'data' => 'Data B2Y']);

echo $nodeB2->getPath();                 // /B/B2
echo $tree->findByPath('/B/B2/B2X')->data;
```

### 2. DFS（全域）與 BFS（子樹）迭代

```php
use Paheon\MeowBase2\DTree\DTreeIterator;

// 整棵樹、深度優先
foreach (new DTreeIterator($tree, true, true) as $node) {
    echo $node->getPath() . ' => ' . $node->data . "\n";
}

// 僅 B 的子樹、廣度優先
foreach (new DTreeIterator($nodeB, false, false) as $node) {
    echo $node->name . "\n";
}
```

### 3. 移動 / 重新命名 / 刪除節點

```php
$tree->createByPath('/C', ['data' => 'Data C']);
$nodeB->moveNode('B2', $tree->findByPath('/C')); // B2 移到 C 下
$tree->findByPath('/C')->renameNode('B2', 'Moved');
$tree->delNode('A');
```

### 4. 匯出為陣列並重新載入

```php
$saved = $tree->saveToArray();
// ['/' => ['name' => '', 'data' => 'Root'], '/B' => [...], ...]

$newTree = new DTree();
$newTree->loadFromArray([
    '/C/C1' => ['data' => 'Data C1'],
    '/D/D1' => ['data' => 'Data D1'],
]);
```

### 5. 帶 HMAC 簽章的序列化（Session / Cookie）

```php
$serialized = $tree->serialize(false, 'my-secret-key');
$restored = (new DTree())->unserialize($serialized, [], 'my-secret-key');
// 錯誤金鑰或遭竄改 → 驗證失敗 / null
```

## 常用 members（精簡）

- **DTree**: `createNode()`, `createByPath()`, `addNode()`, `delNode()`, `getPath()`, `findByPath()`, `sortNode()`, `serialize()`, `unserialize()`, `saveToArray()`, `loadFromArray()`
- **DTreeIterator**: `__construct()`, `__debugInfo()`

## Public API Reference

### `Paheon\MeowBase2\DTree\DTree`

| Type | Member | Description |
| ---- | ------ | ----------- |
| `method` | `__construct(string $name = "", mixed $data = null, ?DTree $parent = null, bool $replace = true)` | 初始化節點。若名稱為空且無父節點，則視為根節點。 |
| `method` | `buildNode(array $param): ?DTree` | 透過參數陣列建立新節點的輔助方法。 |
| `method` | `addNode(DTree $child, bool $clone = false, bool $replace = true): bool` | 將已存在的子節點掛載至當前節點。 |
| `method` | `createNode(array $param): ?DTree` | 建立並附加新的子節點。 |
| `method` | `createByPath(string $path, array $param): ?DTree` | 依照絕對或相對路徑遞迴建立節點。 |
| `method` | `loadFromArray(array $recList): array` | 從包含路徑與設定的陣列中批次建立節點。 |
| `method` | `saveToArray(?DTree $startNode = null): array` | 將樹狀結構匯出成以路徑為鍵值的陣列。 |
| `method` | `delNode(string $name): bool` | 依名稱刪除直屬子節點。 |
| `method` | `renameNode(string $srcName, string $dstName, bool $replace = true): bool` | 重新命名直屬子節點。 |
| `method` | `dupNode(string $srcName, ?DTree $dstNode = null, ?string $dstName = null, bool $clone = false, bool $replace = true): ?DTree` | 複製子節點（可選擇是否深拷貝資料）。 |
| `method` | `copyNode(string $srcName, DTree $dstNode, ?string $dstName = null, bool $replace = false): ?DTree` | 將子節點（包含複製的資料）複製到目標父節點之下。 |
| `method` | `moveNode(string $srcName, DTree $dstNode, bool $replace = false): ?DTree` | 將子節點移動至新的目標父節點。 |
| `method` | `serialize(bool $currentNode = false, string $key = 'secret', string $algo = 'sha256'): string` | 將根節點或當前節點序列化為帶有 HMAC 簽章的 JSON 字串。 |
| `method` | `unserialize(string $serializedData, array $options = [], string $key = 'secret', string $algo = 'sha256'): ?DTree` | 反序列化並驗證簽章，回傳新的 DTree 實例。 |
| `method` | `sortNode(bool $asc = true, int $sortFlag = SORT_REGULAR): ?DTree` | 排序當前節點的直屬子節點。 |
| `method` | `getRoot(): DTree` | 往上尋訪並回傳根節點。 |
| `method` | `getChild(string $name): ?DTree` | 依名稱取得直屬子節點。 |
| `method` | `isRoot(): bool` | 檢查當前節點是否為根節點。 |
| `method` | `getPath(): string` | 取得當前節點的絕對路徑。 |
| `method` | `findByPath(string $path): ?DTree` | 透過絕對或相對路徑尋找節點。 |
| `method` | `findByData(mixed $data, bool $singleResult = false, bool $global = true): array\|DTree\|null` | 在樹（或子樹）中搜尋包含特定資料的節點。 |
| `method` | `__toString(): string` | 回傳節點的名稱。 |

#### 繼承自 traits (參考 [`Trait.md`](Trait.md))

| Trait | Inherited Members |
| :--- | :--- |
| `PropertyCtrl` | `__get(string $prop): mixed`<br>`__set(string $prop, mixed $value): void`<br>`massGetter(array $propList): mixed`<br>`massSetter(array $propList): array`<br>`getElemByPath(string $prop, string $path = ""): mixed`<br>`setElemByPath(string $prop, string $path, mixed $value): bool`<br>`isTrue(mixed $value, mixed $matchValue = null): bool` |
| `ErrorCtrl` | `throwException(string $message = "", int $code = 0, ?\Throwable $previous = null): void`<br>`$exceptionClass` (string) |

*備註: 可透過 `PropertyCtrl` 讀取 `$lastError` (例如 `$tree->lastError`)。*

### `Paheon\MeowBase2\DTree\DTreeIterator`

實作了 `\Iterator`。

| Type | Member | Description |
| ---- | ------ | ----------- |
| `method` | `__construct(DTree $tree, bool $global = true, bool $deepFirst = true)` | 從指定節點開始初始化迭代器。 |
| `method` | `current(): mixed` | 回傳當前節點。 |
| `method` | `key(): mixed` | 回傳當前迭代位置。 |
| `method` | `next(): void` | 依照 DFS 或 BFS 規則前進至下一個節點。 |
| `method` | `rewind(): void` | 將迭代器重設回起始節點。 |
| `method` | `valid(): bool` | 檢查當前位置是否有效。 |
| `method` | `__debugInfo(): array` | 導出迭代器狀態以供除錯 (`global`, `deepFirst`, `position`, `currLevel` 等)。 |

#### 繼承自 traits (參考 [`Trait.md`](Trait.md))

| Trait | Inherited Members |
| :--- | :--- |
| `PropertyCtrl` | `__get(string $prop): mixed`<br>`__set(string $prop, mixed $value): void`<br>`massGetter(array $propList): mixed`<br>`massSetter(array $propList): array`<br>`getElemByPath(string $prop, string $path = ""): mixed`<br>`setElemByPath(string $prop, string $path, mixed $value): bool`<br>`isTrue(mixed $value, mixed $matchValue = null): bool` |

## Config Reference

DTree 沒有專屬設定檔。
