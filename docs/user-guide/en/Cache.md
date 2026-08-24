# Cache — Multi-adapter tag-aware caching system

[正體中文](../zh-Hant/Cache.md)

## Design Philosophy

The `Cache` component wraps Symfony's Cache component (specifically `TagAwareAdapter`) to provide a unified, simplified interface for caching data across different storage backends (File, Array, Memcached, Redis). It emphasizes strong isolation between sites via `siteID` tags, automatic key sanitization to prevent collisions, and an active-record style fluent interface for manipulating single cache items.

## How it works & when to use

The `Cache` object acts as an active record for the current cache item being manipulated, while also managing the underlying cache pool. When you call `findItem()`, it loads a `CacheItem` into its internal state. Subsequent calls to `set()`, `tag()`, `expiresAfter()`, and `save()` operate on this currently active item.

The system natively supports tags, allowing you to invalidate groups of related cache entries at once (e.g., clearing all caches related to "users" or a specific "siteID").

**When to use:**
- Storing expensive database query results (for automated query caching, see [CachedDB](CachedDB.md)).
- Caching API responses or heavy computations.
- Sharing state across requests (when using Memcached/Redis).
- Scoping cache entries securely using `siteID` to prevent leakage between environments.

*Note: The `Cache` class inherits from `PropertyCtrl`, which prevents dynamic property creation and protects its internal state.*

## Lifecycle

Always call `findItem()` before `set` / `get` / `save` on that key. Clone from the container when juggling concurrent items.

```text
findItem($key)
    │
isHit? ──yes──► get()
    │
   no
    ▼
set($value) → tag(...) → expiresAfter(...) → save()
    │
delItemByTag / clearSite (siteID tag) when invalidating
```

| Step | Who | What |
|------|-----|------|
| Resolve | `CacheFactory` | Build TagAware pool from `config/Cache/000-Cache.php` (`adapter`, `siteID`, …) |
| Load item | `findItem($key)` | Hash key with `siteID`, set internal `$item` |
| Read | `isHit` / `get` | Hit → return cached value |
| Write | `set` → `tag` → `expires*` → `save` | `save()` also tags `siteID` automatically |
| Invalidate | `delItemByTag` / `clearSite` | Tag invalidation; `clearSite` = delete by current `siteID` tag |
| Isolate | `clone $cache` | Separate current-item state for parallel keys |

**Fallback:** if Redis/Memcached DSN cannot be built (no valid servers), `CacheFactory` falls back to the **files** adapter.

## Usage

```php
use Paheon\MeowBase2\Cache\CacheFactory;
use Paheon\MeowBase2\Config;

// Method 1: Using DI Container (recommended)
$cache = clone $container->get(\Paheon\MeowBase2\Cache\Cache::class);

// Method 2: Manual instantiation via factory
$config = $container->get(Config::class);
$cache = CacheFactory::createFromConfig($config);
```

*Note: Since `Cache` holds the state of the "current item", it is recommended to `clone` the container instance if you need to manipulate multiple cache items simultaneously in complex logic, or simply perform operations sequentially.*

## Examples

### 1. Basic hit / miss

```php
$key = 'app_settings';

$cache->findItem($key);
if ($cache->isHit($key)) {
    $settings = $cache->get();
} else {
    $settings = loadSettingsFromDB(); // your loader
    $cache->set($settings)->expiresAfter(3600)->save();
}
```

### 2. Tags + `delItemByTag`

```php
$cache->findItem('user_123_profile');
$cache->set($profileData)
    ->tag(['users', 'user_123'])
    ->expiresAfter(3600)
    ->save();

// Later: invalidate every item tagged "users"
$cache->delItemByTag('users');
```

### 3. `clearSite` isolation via `siteID`

```php
// Each save() tags the configured siteID (e.g. "meowbase2")
$cache->findItem('nav.menu')->set($menu)->save();

// Drop only this site's tagged entries (not the entire pool of other sites)
$cache->clearSite();

// Different siteID in config ⇒ different key salt + tag namespace
```

### 4. Clone for concurrent items

```php
$cacheA = clone $container->get(\Paheon\MeowBase2\Cache\Cache::class);
$cacheB = clone $cacheA;

$cacheA->findItem('key_a')->set('A')->save();
$cacheB->findItem('key_b')->set('B')->save(); // does not overwrite A's current item
```

### 5. Redis / Memcached with files fallback

```php
use Paheon\MeowBase2\Cache\Cache;
use Paheon\MeowBase2\Cache\CacheFactory;

// In 000-Cache.php: 'adapter' => Cache::ADAPTER_REDIS (or MEMCACHED)
$cache = CacheFactory::createFromConfig($config);

echo $cache->getAdapter(); // "redis" when DSN ok; "files" if DSN/servers missing

$cache->findItem('hot.key')->set(['v' => 1])->save();
```

## Common members (concise)

- `findItem($key)`: Loads a cache item into the active state.
- `isHit($key)`: Checks if the item for the given key exists in the cache (automatically loads it).
- `get()`: Retrieves the active item's value.
- `set($value)`: Sets the value of the active item.
- `save()`: Persists the active item to the storage pool.
- `delItem($key)`: Deletes an item from the cache.

## Public API Reference

### `Paheon\MeowBase2\Cache\Cache`

| Type | Member | Description |
| ---- | ------ | ----------- |
| `const` | `DEF_LIFETIME` | Default cache life time (86400 seconds / 1 day). |
| `const` | `DEF_MAX_LIFETIME` | Default cache max life time (0 = forever). |
| `const` | `ADAPTER_FILES` | Filesystem adapter identifier (`'files'`). |
| `const` | `ADAPTER_ARRAY` | In-memory array adapter identifier (`'array'`). |
| `const` | `ADAPTER_MEMCACHED` | Memcached adapter identifier (`'memcached'`). |
| `const` | `ADAPTER_REDIS` | Redis adapter identifier (`'redis'`). |
| `bool` | `$enable` | Toggle cache operations (`true` by default). |
| `method` | `__construct(array $cacheConfig, ?TagAwareAdapter $pool, string $adpater, bool $enable)` | Constructor. |
| `method` | `getSiteID(): string` | Returns the configured site ID. |
| `method` | `getAdapter(): string` | Returns the active adapter name. |
| `method` | `getKey(): ?string` | Returns the hashed/safe key of the current item (not the raw key). |
| `method` | `getMetadata(): ?array` | Returns metadata for the current item. |
| `method` | `clear(bool $prune = true): void` | Clears the entire cache pool (optionally prunes expired). |
| `method` | `clearSite(bool $prune = true): ?bool` | Clears all items tagged with the current `siteID`. |
| `method` | `safeKey(mixed $key): ?string` | Generates an MD5 hashed key combining `siteID` and the input. |
| `method` | `safeTag(mixed $tag): mixed` | Generates safe tags via `safeKey()` for a single tag or array. |
| `method` | `findItem(mixed $key): ?CacheItem` | Loads an item by raw key into the current state. |
| `method` | `findItemBySafeKey(string $key): ?CacheItem` | Loads an item using an already safe-hashed key. |
| `method` | `delItem(mixed $key = null, bool $prune = false): ?bool` | Deletes an item by raw key (or current item if null). |
| `method` | `delItemByTag(mixed $tags, bool $prune = false): ?bool` | Invalidates items matching given tags. |
| `method` | `isHit(mixed $key = null): ?bool` | Returns `true` if item exists (requires a key, automatically loads it). |
| `method` | `isHitBySafeKey(string $key): ?bool` | Returns `true` if the safe-hashed key exists. |
| `method` | `get(): mixed` | Returns the data of the current item. |
| `method` | `set(mixed $value): static` | Updates the data of the current item. |
| `method` | `tag(mixed $tags): static` | Adds tags to the current item. |
| `method` | `expiresAfter(mixed $time): static` | Sets item expiration TTL (seconds or `\DateInterval`). |
| `method` | `expiresAt(?\DateTimeInterface $expiration): static` | Sets exact expiration time. |
| `method` | `save(bool $defer = false): bool` | Persists current item. Automatically appends `siteID` tag. |
| `method` | `commit(): bool` | Commits all deferred cache saves. |

### `Paheon\MeowBase2\Cache\CacheFactory`

| Type | Member | Description |
| ---- | ------ | ----------- |
| `method` | `static createFromConfig(Config $config): Cache` | Creates a `Cache` instance using main `Config`. |
| `method` | `static create(array $cacheConfig): Cache` | Creates a `Cache` instance from a specific config array. |
| `method` | `static createTagAwareAdapter(array $cacheConfig, string $adapter = "", int $lifeTime = -1): ?TagAwareAdapter` | Creates a raw Symfony `TagAwareAdapter`. |
| `method` | `static registerContainerBindings(Container $container): void` | Registers `Cache::class` singleton in the DI container. |
| `method` | `static getDefinitionsFromContainer(): array` | Returns DI definitions for PHP-DI builder. |

## Config Reference

Dedicated configuration file: `meowbase-data/config/Cache/000-Cache.php`. This merges into `Config::$data['Cache']`.

| Key | Type | Default | Description |
| --- | ---- | ------- | ----------- |
| `enable` | `bool` | `true` | Globally enables or disables cache operations. |
| `lifeTime` | `int` | `86400` | Global default lifetime (in seconds) for cache items. |
| `adapter` | `string` | `'memcached'` | Default adapter to use (`files`, `array`, `memcached`, `redis`). |
| `siteID` | `string` | `'meowbase2'` | Unique site identifier. Used to salt keys and tag items to prevent cross-site collisions. |
| `adapterList` | `array` | *(Array)* | Settings array containing sub-arrays for each adapter type. |

*Note: If Redis or Memcached connection/DSN building fails (e.g., missing valid servers), the factory will automatically fall back to the `files` adapter.*

### `adapterList` sub-keys:

- **`files`**:
  - `namespace`: Directory namespace prefix.
  - `path`: Absolute path to the cache directory (`MEOWBASE_DATA_PATH . '/cache/data'`).
- **`array`**:
  - `defaultLifetime`: In-memory lifetime.
  - `storeSerialized`: `true` stores items serialized to prevent reference sharing.
  - `maxLifetime`: Hard limit lifetime.
  - `maxItems`: Max items before LRU eviction (`0` = unlimited).
- **`memcached`**:
  - `namespace`: Key namespace.
  - `useCombinedDsn`: Build a single DSN with multiple hosts (`false` by default).
  - `servers`: Array of server arrays (`['host' => '127.0.0.1', 'port' => 11211, 'user' => '', 'password' => '', 'weight' => null, 'options' => '']`).
  - `connectionOptions`: Direct Memcached connection options (e.g., `libketama_compatible`).
- **`redis`**:
  - `namespace`: Key namespace.
  - `dbindex`: Global database index (can also be set per-server).
  - `redis_cluster`: Set to `true` to enable Redis cluster mode.
  - `redis_sentinel`: Sentinel master name for high availability.
  - `servers`: Array of server arrays (`['host' => '127.0.0.1', 'port' => 6379, 'user' => '', 'password' => '', 'dbindex' => 0, 'tls' => false, 'options' => 'timeout=30']`).
  - `connectionOptions`: Direct Redis connection options.
