# Cache — 多驅動標籤快取系統

[English](../en/Cache.md)

## 設計理念 (Design Philosophy)

`Cache` 模組封裝了 Symfony 的 Cache 組件（特別是 `TagAwareAdapter`），為不同的儲存後端（File, Array, Memcached, Redis）提供統一且簡化的快取介面。其設計著重於透過 `siteID` 標籤實現強大的站點隔離，自動過濾及雜湊 Key 以防止衝突，並採用 Active-record 風格的流暢介面（Fluent Interface）來操作單一快取項目。

## 運作原理及應用場景 (How it works & when to use)

`Cache` 物件本身具有 Active-record 的特性，代表當前正在操作的快取項目，同時也負責管理底層的快取池（Cache Pool）。當您呼叫 `findItem()` 時，它會將對應的 `CacheItem` 載入其內部狀態。後續呼叫的 `set()`、`tag()`、`expiresAfter()` 及 `save()` 等方法，皆會直接作用於這個當前啟用的項目。

系統原生支援標籤（Tags），允許您一次性使多個相關的快取失效（例如，清除所有與「用戶」或特定「siteID」相關的快取）。

**應用場景：**
- 儲存高耗時的資料庫查詢結果（若需自動化的資料庫查詢快取，請參閱 [CachedDB](CachedDB.md)）。
- 快取 API 回應或密集的運算結果。
- 跨 Request 共享狀態（當使用 Memcached / Redis 時）。
- 透過 `siteID` 安全地隔離快取項目，防止不同環境之間的資料外洩。

*注意：`Cache` 類別繼承自 `PropertyCtrl`，可防止動態屬性建立並保護其內部狀態。*

## 生命週期概覽 (Lifecycle)

對該 key 呼叫 `set`／`get`／`save` 之前，務必先 `findItem()`。同時操作多個項目時，請從容器 `clone`。

```text
findItem($key)
    │
isHit? ──yes──► get()
    │
   no
    ▼
set($value) → tag(...) → expiresAfter(...) → save()
    │
需要失效時：delItemByTag／clearSite（siteID 標籤）
```

| 步驟 | 誰做 | 做什麼 |
|------|------|--------|
| 解析 | `CacheFactory` | 依 `config/Cache/000-Cache.php` 建立 TagAware 池（`adapter`、`siteID`…） |
| 載入項目 | `findItem($key)` | 以 `siteID` 雜湊 key，設為內部 `$item` |
| 讀取 | `isHit`／`get` | 命中則回傳快取值 |
| 寫入 | `set` → `tag` → `expires*` → `save` | `save()` 會自動加上 `siteID` 標籤 |
| 失效 | `delItemByTag`／`clearSite` | 依標籤失效；`clearSite` = 刪除目前 `siteID` 標籤 |
| 隔離 | `clone $cache` | 並行 key 各自保有獨立的 current-item 狀態 |

**降級：** 若無法建立 Redis／Memcached DSN（無有效 servers），`CacheFactory` 會退回 **files** 驅動。

## 使用說明 (Usage)

```php
use Paheon\MeowBase2\Cache\CacheFactory;
use Paheon\MeowBase2\Config;

// 方法 1：使用 DI 容器（推薦）
$cache = clone $container->get(\Paheon\MeowBase2\Cache\Cache::class);

// 方法 2：透過 Factory 手動實例化
$config = $container->get(Config::class);
$cache = CacheFactory::createFromConfig($config);
```

*注意：因為 `Cache` 會保存「當前項目」的狀態，如果需要在複雜邏輯中同時操作多個不同的快取項目，或甚至只是循序操作，建議先 `clone` 從容器取得的實例，以免互相干擾。*

## 應用例子 (Examples)

### 1. 基本 hit／miss

```php
$key = 'app_settings';

$cache->findItem($key);
if ($cache->isHit($key)) {
    $settings = $cache->get();
} else {
    $settings = loadSettingsFromDB(); // 你的載入邏輯
    $cache->set($settings)->expiresAfter(3600)->save();
}
```

### 2. 標籤 + `delItemByTag`

```php
$cache->findItem('user_123_profile');
$cache->set($profileData)
    ->tag(['users', 'user_123'])
    ->expiresAfter(3600)
    ->save();

// 之後：讓所有帶 "users" 標籤的項目失效
$cache->delItemByTag('users');
```

### 3. 透過 `siteID` 的 `clearSite` 隔離

```php
// 每次 save() 都會加上設定中的 siteID 標籤（例如 "meowbase2"）
$cache->findItem('nav.menu')->set($menu)->save();

// 只清除此站點的標籤項目（不影響其他 siteID）
$cache->clearSite();

// 設定不同 siteID ⇒ 不同的 key salt 與標籤命名空間
```

### 4. Clone 以同時操作多個項目

```php
$cacheA = clone $container->get(\Paheon\MeowBase2\Cache\Cache::class);
$cacheB = clone $cacheA;

$cacheA->findItem('key_a')->set('A')->save();
$cacheB->findItem('key_b')->set('B')->save(); // 不會覆寫 A 的 current item
```

### 5. Redis／Memcached 與 files 降級

```php
use Paheon\MeowBase2\Cache\Cache;
use Paheon\MeowBase2\Cache\CacheFactory;

// 在 000-Cache.php：'adapter' => Cache::ADAPTER_REDIS（或 MEMCACHED）
$cache = CacheFactory::createFromConfig($config);

echo $cache->getAdapter(); // DSN 正常時為 "redis"；缺 DSN／servers 時為 "files"

$cache->findItem('hot.key')->set(['v' => 1])->save();
```

## 常用 members（精簡）

- `findItem($key)`: 將指定 Key 的快取載入為當前操作項目。
- `isHit($key)`: 檢查指定 Key 的項目是否存在於快取中（會自動載入該項目）。
- `get()`: 取得當前項目的資料。
- `set($value)`: 設定當前項目的資料。
- `save()`: 將當前項目儲存至快取池中。
- `delItem($key)`: 刪除指定的快取項目。

## Public API Reference

### `Paheon\MeowBase2\Cache\Cache`

| Type | Member | Description |
| ---- | ------ | ----------- |
| `const` | `DEF_LIFETIME` | 預設快取壽命（86400 秒 / 1 天）。 |
| `const` | `DEF_MAX_LIFETIME` | 預設最大快取壽命（0 代表永久）。 |
| `const` | `ADAPTER_FILES` | 檔案系統驅動標識（`'files'`）。 |
| `const` | `ADAPTER_ARRAY` | 記憶體 Array 驅動標識（`'array'`）。 |
| `const` | `ADAPTER_MEMCACHED` | Memcached 驅動標識（`'memcached'`）。 |
| `const` | `ADAPTER_REDIS` | Redis 驅動標識（`'redis'`）。 |
| `bool` | `$enable` | 啟用或停用快取操作（預設為 `true`）。 |
| `method` | `__construct(array $cacheConfig, ?TagAwareAdapter $pool, string $adpater, bool $enable)` | 建構子。 |
| `method` | `getSiteID(): string` | 取得設定的站點 ID（Site ID）。 |
| `method` | `getAdapter(): string` | 取得當前使用的 Adapter 名稱。 |
| `method` | `getKey(): ?string` | 取得當前項目的已雜湊安全 Key（非原始 Key）。 |
| `method` | `getMetadata(): ?array` | 取得當前項目的 Metadata。 |
| `method` | `clear(bool $prune = true): void` | 清空整個快取池（可選擇一併清理過期項目）。 |
| `method` | `clearSite(bool $prune = true): ?bool` | 清除所有帶有當前 `siteID` 標籤的項目。 |
| `method` | `safeKey(mixed $key): ?string` | 結合 `siteID` 與傳入值並生成安全的 MD5 雜湊 Key。 |
| `method` | `safeTag(mixed $tag): mixed` | 透過 `safeKey()` 為單一標籤或陣列生成安全的標籤。 |
| `method` | `findItem(mixed $key): ?CacheItem` | 透過原始 Key 尋找項目，並設為當前操作項目。 |
| `method` | `findItemBySafeKey(string $key): ?CacheItem` | 透過已雜湊的安全 Key 載入項目。 |
| `method` | `delItem(mixed $key = null, bool $prune = false): ?bool` | 刪除指定 Key 的項目（若為 null 則刪除當前項目）。 |
| `method` | `delItemByTag(mixed $tags, bool $prune = false): ?bool` | 讓符合指定標籤的項目失效。 |
| `method` | `isHit(mixed $key = null): ?bool` | 回傳項目是否存在（必須傳入 Key，會自動載入該項目）。 |
| `method` | `isHitBySafeKey(string $key): ?bool` | 回傳該安全 Key 的項目是否存在。 |
| `method` | `get(): mixed` | 取得當前項目的快取資料。 |
| `method` | `set(mixed $value): static` | 設定當前項目的快取資料。 |
| `method` | `tag(mixed $tags): static` | 為當前項目新增標籤。 |
| `method` | `expiresAfter(mixed $time): static` | 設定項目的過期時間 TTL（秒數或 `\DateInterval`）。 |
| `method` | `expiresAt(?\DateTimeInterface $expiration): static` | 設定確切的過期時間。 |
| `method` | `save(bool $defer = false): bool` | 儲存當前項目。系統會自動附加 `siteID` 標籤。 |
| `method` | `commit(): bool` | 提交所有延遲（Deferred）的儲存操作。 |

### `Paheon\MeowBase2\Cache\CacheFactory`

| Type | Member | Description |
| ---- | ------ | ----------- |
| `method` | `static createFromConfig(Config $config): Cache` | 使用主 `Config` 建立 `Cache` 實例。 |
| `method` | `static create(array $cacheConfig): Cache` | 使用特定的設定陣列建立 `Cache` 實例。 |
| `method` | `static createTagAwareAdapter(array $cacheConfig, string $adapter = "", int $lifeTime = -1): ?TagAwareAdapter` | 建立原生的 Symfony `TagAwareAdapter`。 |
| `method` | `static registerContainerBindings(Container $container): void` | 將 `Cache::class` 註冊為 DI 容器內的 Singleton。 |
| `method` | `static getDefinitionsFromContainer(): array` | 取得供 PHP-DI Builder 使用的定義陣列。 |

## Config Reference

獨立設定檔：`meowbase-data/config/Cache/000-Cache.php`。該設定會合併至 `Config::$data['Cache']` 之中。

| Key | Type | Default | Description |
| --- | ---- | ------- | ----------- |
| `enable` | `bool` | `true` | 於全域啟用或停用快取操作。 |
| `lifeTime` | `int` | `86400` | 全域的預設快取壽命（以秒為單位）。 |
| `adapter` | `string` | `'memcached'` | 預設使用的 Adapter（`files`, `array`, `memcached`, `redis`）。 |
| `siteID` | `string` | `'meowbase2'` | 唯一的站點標識。用作 Key 的 Salt 及標籤，以防跨站快取衝突。 |
| `adapterList` | `array` | *(Array)* | 設定陣列，包含各種 Adapter 類型的專屬設定。 |

*注意：如果 Redis 或 Memcached 連線/DSN 建立失敗（例如缺少有效的伺服器設定），工廠將自動降級（Fallback）使用 `files` 檔案系統驅動。*

### `adapterList` 子設定 (Sub-keys)：

- **`files`**:
  - `namespace`: 目錄的 Namespace 前綴。
  - `path`: 快取目錄的絕對路徑（預設 `MEOWBASE_DATA_PATH . '/cache/data'`）。
- **`array`**:
  - `defaultLifetime`: 記憶體內的快取壽命。
  - `storeSerialized`: 若為 `true`，會以序列化方式儲存項目以防止 Reference 互相影響。
  - `maxLifetime`: 強制的硬限制過期時間。
  - `maxItems`: LRU 淘汰機制的最大項目數（`0` 代表無限制）。
- **`memcached`**:
  - `namespace`: Key 的 Namespace。
  - `useCombinedDsn`: 是否將多個伺服器建立為單一 DSN（預設 `false`）。
  - `servers`: 伺服器陣列清單（格式為 `['host' => '127.0.0.1', 'port' => 11211, 'user' => '', 'password' => '', 'weight' => null, 'options' => '']`）。
  - `connectionOptions`: 傳遞給 Memcached 的直接連線選項（例如 `libketama_compatible`）。
- **`redis`**:
  - `namespace`: Key 的 Namespace。
  - `dbindex`: 全域資料庫索引（亦可於個別伺服器設定）。
  - `redis_cluster`: 設為 `true` 以啟用 Redis 叢集模式。
  - `redis_sentinel`: 高可用性架構下的 Sentinel Master 名稱。
  - `servers`: 伺服器陣列清單（格式為 `['host' => '127.0.0.1', 'port' => 6379, 'user' => '', 'password' => '', 'dbindex' => 0, 'tls' => false, 'options' => 'timeout=30']`）。
  - `connectionOptions`: 傳遞給 Redis 的直接連線選項。
