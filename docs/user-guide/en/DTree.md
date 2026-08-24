# DTree — Tree structure for hierarchical data

[正體中文](../zh-Hant/DTree.md)

## Design Philosophy

DTree provides an in-memory tree data structure for managing hierarchical data like directories, menus, or organizational charts. It natively links parent and child nodes, supports absolute and relative path resolution, and offers robust iterators for deep-first (DFS) or breadth-first (BFS) traversal. DTree includes serialization with HMAC signatures to prevent data tampering when storing state in external mediums like sessions or client cookies.

## How it works & when to use

- **DTree**: The core class representing a single node in the tree. The root node typically has an empty name and no parent. Nodes can store arbitrary data in the `data` property.
- **DTreeIterator**: An `Iterator` implementation for walking the tree. It supports global traversal (entire tree from root) or local traversal (current subtree only), in either deep-first (DFS) or breadth-first (BFS) order.
- **Path Resolution**: Paths use forward slashes (`/`). Absolute paths (e.g., `/A/B2`) start from the root node. Relative paths (e.g., `B2/B2Y` or `../C`) start from the current node.
- **When to use**: Use DTree when you need to load, manipulate (add, rename, move, delete, copy, duplicate nodes), sort, or safely serialize/unserialize complex hierarchical data. Prefer a plain `array` for flat lists or simple key/value maps; use DTree when parent/child links, path navigation, and ordered traversal matter.

## Lifecycle

Build the tree, navigate by path, walk with an iterator, optionally export or sign-serialize.

```text
new DTree()  (root)
    │
    ├─ createNode / createByPath / loadFromArray / addNode
    │
    ├─ findByPath / getChild / getPath / moveNode / …
    │
    ├─ foreach (new DTreeIterator($node, $global, $deepFirst))
    │       DFS (deepFirst=true) or BFS (false)
    │       global=true → from root; false → subtree only
    │
    └─ saveToArray / serialize(+HMAC)  →  loadFromArray / unserialize
```

| Step | Who | What |
|------|-----|------|
| Create root | App | `new DTree()` — empty name, no parent |
| Grow | `DTree` | `createNode`, `createByPath`, `loadFromArray` |
| Navigate | `DTree` | Absolute `/A/B` or relative `B2/../C` via `findByPath` |
| Traverse | `DTreeIterator` | DFS/BFS over whole tree or local subtree |
| Persist | `DTree` | `saveToArray` for plain data; `serialize`/`unserialize` with HMAC for untrusted storage |

## Usage

```php
use Paheon\MeowBase2\DTree\DTree;

$tree = new DTree();
$tree->data = 'Root';

$nodeA = $tree->createNode(['name' => 'A', 'data' => 'Data A']);
$nodeB = $tree->createNode(['name' => 'B', 'data' => 'Data B']);

// Use relative path
$nodeA->createByPath('A1', ['data' => 'Data A1']);

// Use absolute path
$nodeB->createByPath('/A/A2', ['data' => 'Data A2']);
```

## Examples

### 1. Build a sample menu / directory tree

Same shape as `demo.php` Test 16:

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

### 2. Iterate DFS (global) vs BFS (subtree)

```php
use Paheon\MeowBase2\DTree\DTreeIterator;

// Whole tree, depth-first
foreach (new DTreeIterator($tree, true, true) as $node) {
    echo $node->getPath() . ' => ' . $node->data . "\n";
}

// Subtree of B only, breadth-first
foreach (new DTreeIterator($nodeB, false, false) as $node) {
    echo $node->name . "\n";
}
```

### 3. Move / rename / delete nodes

```php
$tree->createByPath('/C', ['data' => 'Data C']);
$nodeB->moveNode('B2', $tree->findByPath('/C')); // B2 under C
$tree->findByPath('/C')->renameNode('B2', 'Moved');
$tree->delNode('A');
```

### 4. Export to array and reload

```php
$saved = $tree->saveToArray();
// ['/' => ['name' => '', 'data' => 'Root'], '/B' => [...], ...]

$newTree = new DTree();
$newTree->loadFromArray([
    '/C/C1' => ['data' => 'Data C1'],
    '/D/D1' => ['data' => 'Data D1'],
]);
```

### 5. HMAC-signed serialize for session / cookie

```php
$serialized = $tree->serialize(false, 'my-secret-key');
$restored = (new DTree())->unserialize($serialized, [], 'my-secret-key');
// Wrong key or tampered payload → verification fails / null
```

## Common members (concise)

- **DTree**: `createNode()`, `createByPath()`, `addNode()`, `delNode()`, `getPath()`, `findByPath()`, `sortNode()`, `serialize()`, `unserialize()`, `saveToArray()`, `loadFromArray()`
- **DTreeIterator**: `__construct()`, `__debugInfo()`

## Public API Reference

### `Paheon\MeowBase2\DTree\DTree`

| Type | Member | Description |
| ---- | ------ | ----------- |
| `method` | `__construct(string $name = "", mixed $data = null, ?DTree $parent = null, bool $replace = true)` | Initializes a new node. Empty name and null parent indicates a root node. |
| `method` | `buildNode(array $param): ?DTree` | Helper to instantiate a new node with parameters. |
| `method` | `addNode(DTree $child, bool $clone = false, bool $replace = true): bool` | Hooks an existing child node to the current node. |
| `method` | `createNode(array $param): ?DTree` | Creates and attaches a new child node to the current node. |
| `method` | `createByPath(string $path, array $param): ?DTree` | Creates nodes recursively along a given absolute or relative path. |
| `method` | `loadFromArray(array $recList): array` | Creates multiple nodes from an associative array of paths and metadata. |
| `method` | `saveToArray(?DTree $startNode = null): array` | Exports the tree into a path-indexed array. |
| `method` | `delNode(string $name): bool` | Removes a direct child node by name. |
| `method` | `renameNode(string $srcName, string $dstName, bool $replace = true): bool` | Renames a direct child node. |
| `method` | `dupNode(string $srcName, ?DTree $dstNode = null, ?string $dstName = null, bool $clone = false, bool $replace = true): ?DTree` | Duplicates a child node (optionally cloning its data). |
| `method` | `copyNode(string $srcName, DTree $dstNode, ?string $dstName = null, bool $replace = false): ?DTree` | Copies a child node (including cloned data) to a destination node. |
| `method` | `moveNode(string $srcName, DTree $dstNode, bool $replace = false): ?DTree` | Moves a child node to a new destination parent. |
| `method` | `serialize(bool $currentNode = false, string $key = 'secret', string $algo = 'sha256'): string` | Serializes the root or current node into a JSON string with an HMAC signature. |
| `method` | `unserialize(string $serializedData, array $options = [], string $key = 'secret', string $algo = 'sha256'): ?DTree` | Unserializes and verifies a signed JSON string, returning a new DTree. |
| `method` | `sortNode(bool $asc = true, int $sortFlag = SORT_REGULAR): ?DTree` | Sorts the current node's direct children. |
| `method` | `getRoot(): DTree` | Traverses upward to return the root node. |
| `method` | `getChild(string $name): ?DTree` | Retrieves a direct child by name. |
| `method` | `isRoot(): bool` | Checks if the current node is the root node. |
| `method` | `getPath(): string` | Returns the absolute path string for the current node. |
| `method` | `findByPath(string $path): ?DTree` | Locates a node based on an absolute or relative path. |
| `method` | `findByData(mixed $data, bool $singleResult = false, bool $global = true): array\|DTree\|null` | Searches the tree (or subtree) for nodes containing specific data. |
| `method` | `__toString(): string` | Returns the node's name. |

#### Inherited from traits (see [`Trait.md`](Trait.md))

| Trait | Inherited Members |
| :--- | :--- |
| `PropertyCtrl` | `__get(string $prop): mixed`<br>`__set(string $prop, mixed $value): void`<br>`massGetter(array $propList): mixed`<br>`massSetter(array $propList): array`<br>`getElemByPath(string $prop, string $path = ""): mixed`<br>`setElemByPath(string $prop, string $path, mixed $value): bool`<br>`isTrue(mixed $value, mixed $matchValue = null): bool` |
| `ErrorCtrl` | `throwException(string $message = "", int $code = 0, ?\Throwable $previous = null): void`<br>`$exceptionClass` (string) |

*Note: Access `$lastError` via `PropertyCtrl` (`$tree->lastError`).*

### `Paheon\MeowBase2\DTree\DTreeIterator`

Implements `\Iterator`.

| Type | Member | Description |
| ---- | ------ | ----------- |
| `method` | `__construct(DTree $tree, bool $global = true, bool $deepFirst = true)` | Initializes the iterator starting from the specified node. |
| `method` | `current(): mixed` | Returns the current node. |
| `method` | `key(): mixed` | Returns the iteration position. |
| `method` | `next(): void` | Advances to the next node according to DFS or BFS rules. |
| `method` | `rewind(): void` | Rewinds the iterator to the starting node. |
| `method` | `valid(): bool` | Checks if the current position is valid. |
| `method` | `__debugInfo(): array` | Exposes iterator state for debugging (`global`, `deepFirst`, `position`, `currLevel`, etc.). |

#### Inherited from traits (see [`Trait.md`](Trait.md))

| Trait | Inherited Members |
| :--- | :--- |
| `PropertyCtrl` | `__get(string $prop): mixed`<br>`__set(string $prop, mixed $value): void`<br>`massGetter(array $propList): mixed`<br>`massSetter(array $propList): array`<br>`getElemByPath(string $prop, string $path = ""): mixed`<br>`setElemByPath(string $prop, string $path, mixed $value): bool`<br>`isTrue(mixed $value, mixed $matchValue = null): bool` |

## Config Reference

There is no dedicated configuration file for DTree.
