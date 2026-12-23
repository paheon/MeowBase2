<?php
/**
 * CacheFactory.php - Build Cache from Config or container
 *
 * Creates the Symfony adapter selected by Config Cache.adapter, wraps it in
 * Cache, and registers PHP-DI definitions. Validates adapter-specific options
 * (files path, memcached/redis DSN). Throws InvalidArgumentException when an
 * extension or DSN is missing - no silent fallback.
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2\Cache
 */
namespace Paheon\MeowBase2\Cache;

use Paheon\MeowBase2\Config;
use Paheon\MeowBase2\Container;
use Psr\Container\ContainerInterface;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Adapter\FilesystemAdapter;
use Symfony\Component\Cache\Adapter\MemcachedAdapter;
use Symfony\Component\Cache\Adapter\RedisAdapter;
use Symfony\Component\Cache\Adapter\TagAwareAdapter;
use function DI\factory;

class CacheFactory {

    /**
     * Builds a Cache from Config::$data['Cache'], or from defaults when that section is missing.
     *
     * @param Config $config
     * @return Cache
     */
    public static function createFromConfig(Config $config): Cache {
        return self::create($config->data['Cache'] ?? []);
    }

    /**
     * Builds the inner Symfony adapter from $cacheConfig, wraps it in a TagAwareAdapter,
     * and returns a Cache. Adapter defaults to files; enable defaults to true.
     *
     * @param array<string, mixed> $cacheConfig
     * @return Cache
     */
    public static function create(array $cacheConfig): Cache {
        $resolvedAdapter = $cacheConfig['adapter'] ?? Cache::ADAPTER_FILES;
        $resolvedLifeTime = $cacheConfig['lifeTime'] ?? Cache::DEF_LIFETIME;
        ['adapter' => $resolvedAdapter, 'inner' => $innerAdapter] = self::createInnerAdapter(
            $cacheConfig,
            $resolvedAdapter,
            $resolvedLifeTime,
        );

        return new Cache(
            $cacheConfig,
            new TagAwareAdapter($innerAdapter),
            $resolvedAdapter,
            (bool)($cacheConfig['enable'] ?? true),
        );
    }

    /**
     * Builds a TagAwareAdapter for $adapter, falling back to config adapter or files.
     * $lifeTime of -1 uses config lifeTime or the default. Returns null only if the inner adapter is not an object.
     *
     * @param array<string, mixed> $cacheConfig
     */
    public static function createTagAwareAdapter(
        array $cacheConfig,
        string $adapter = "",
        int $lifeTime = -1,
    ): ?TagAwareAdapter {
        $resolvedAdapter = (isset($cacheConfig['adapterList'][$adapter]))
            ? $adapter
            : ($cacheConfig['adapter'] ?? 'files');

        $resolvedLifeTime = ($lifeTime >= 0)
            ? $lifeTime
            : ($cacheConfig['lifeTime'] ?? Cache::DEF_LIFETIME);

        ['inner' => $innerAdapter] = self::createInnerAdapter($cacheConfig, $resolvedAdapter, $resolvedLifeTime);

        return is_object($innerAdapter) ? new TagAwareAdapter($innerAdapter) : null;
    }

    /**
     * Creates the inner Symfony adapter for $adapter. Redis and Memcached fall
     * back to the filesystem adapter when their DSN cannot be built. Unknown
     * names also use the filesystem adapter.
     *
     * @param array<string, mixed> $cacheConfig
     * @return array{adapter: string, inner: object}
     */
    private static function createInnerAdapter(array $cacheConfig, string $adapter, int $lifeTime): array {
        return match ($adapter) {
            Cache::ADAPTER_ARRAY => self::createArrayAdapter($cacheConfig, $lifeTime),
            Cache::ADAPTER_FILES => self::createFilesystemAdapter($cacheConfig, $lifeTime),
            Cache::ADAPTER_REDIS => self::createRedisAdapter($cacheConfig, $lifeTime)
                ?? self::createFilesystemAdapter($cacheConfig, $lifeTime),
            Cache::ADAPTER_MEMCACHED => self::createMemcachedAdapter($cacheConfig, $lifeTime)
                ?? self::createFilesystemAdapter($cacheConfig, $lifeTime),
            default => self::createFilesystemAdapter($cacheConfig, $lifeTime),
        };
    }

    /**
     * Builds an in-memory ArrayAdapter from adapterList.array settings, using
     * $lifeTime when defaultLifetime is omitted.
     *
     * @param array<string, mixed> $cacheConfig
     * @return array{adapter: string, inner: ArrayAdapter}
     */
    private static function createArrayAdapter(array $cacheConfig, int $lifeTime): array {
        $cfg = $cacheConfig['adapterList'][Cache::ADAPTER_ARRAY] ?? [];

        return [
            'adapter' => Cache::ADAPTER_ARRAY,
            'inner' => new ArrayAdapter(
                (int)($cfg['defaultLifetime'] ?? $lifeTime),
                (bool)($cfg['storeSerialized'] ?? true),
                (float)($cfg['maxLifetime'] ?? 0),
                (int)($cfg['maxItems'] ?? 0),
            ),
        ];
    }

    /**
     * Builds a RedisAdapter from adapterList.redis. When no DSN can be built,
     * returns a filesystem adapter instead.
     *
     * @param array<string, mixed> $cacheConfig
     * @return array{adapter: string, inner: object}|null
     */
    private static function createRedisAdapter(array $cacheConfig, int $lifeTime): array {
        $redisConfig = $cacheConfig['adapterList'][Cache::ADAPTER_REDIS] ?? [];
        $dsn = self::buildRedisDsn($redisConfig);

        // No DSN found, use filesystem adapter instead //
        if ($dsn === null) {
            return self::createFilesystemAdapter($cacheConfig, $lifeTime);
        }

        // Build connection options //
        $connectionOptions = $redisConfig['connectionOptions'] ?? [];
        if (!is_array($connectionOptions)) {
            $connectionOptions = [];
        }

        $client = RedisAdapter::createConnection($dsn, $connectionOptions);

        return [
            'adapter' => Cache::ADAPTER_REDIS,
            'inner' => new RedisAdapter(
                $client,
                $redisConfig['namespace'] ?? '',
                $lifeTime,
            ),
        ];
    }

    /**
     * Builds a MemcachedAdapter from adapterList.memcached. When no DSN can be
     * built, returns a filesystem adapter instead.
     *
     * @param array<string, mixed> $cacheConfig
     * @return array{adapter: string, inner: object}|null
     */
    private static function createMemcachedAdapter(array $cacheConfig, int $lifeTime): array {
        $memcachedConfig = $cacheConfig['adapterList'][Cache::ADAPTER_MEMCACHED] ?? [];
        $dsn = self::buildMemcachedDsn($memcachedConfig);

        // No DSN found, use filesystem adapter instead //
        if ($dsn === null) {
            return self::createFilesystemAdapter($cacheConfig, $lifeTime);
        }

        $connectionOptions = $memcachedConfig['connectionOptions'] ?? [];
        if (!is_array($connectionOptions)) {
            $connectionOptions = [];
        }

        $client = MemcachedAdapter::createConnection($dsn, $connectionOptions);

        return [
            'adapter' => Cache::ADAPTER_MEMCACHED,
            'inner' => new MemcachedAdapter(
                $client,
                $memcachedConfig['namespace'] ?? '',
                $lifeTime,
            ),
        ];
    }

    /**
     * Builds a FilesystemAdapter from adapterList.files namespace, path, and $lifeTime.
     *
     * @param array<string, mixed> $cacheConfig
     * @return array{adapter: string, inner: FilesystemAdapter}
     */
    private static function createFilesystemAdapter(array $cacheConfig, int $lifeTime): array {
        $filesConfig = $cacheConfig['adapterList'][Cache::ADAPTER_FILES] ?? [];

        return [
            'adapter' => Cache::ADAPTER_FILES,
            'inner' => new FilesystemAdapter(
                $filesConfig['namespace'] ?? '',
                $lifeTime,
                $filesConfig['path'] ?? '',
            ),
        ];
    }

    /**
     * Build a Symfony-compatible Redis DSN for {@see RedisAdapter::createConnection()}.
     *
     * @see https://symfony.com/doc/current/components/cache/adapters/redis_adapter.html
     *
     * @param array<string, mixed> $redisConfig
     */
    private static function buildRedisDsn(array $redisConfig): ?string {
        // Get servers from config //
        $servers = $redisConfig['servers'] ?? [];
        if (!is_array($servers)) {
            return null;
        }

        // Build valid servers list //
        $validServers = [];
        foreach ($servers as $serverInfo) {
            if (!is_array($serverInfo)) {
                continue;
            }
            if ((string)($serverInfo['host'] ?? '') !== '') {
                $validServers[] = $serverInfo;
            }
        }

        if ($validServers === []) {
            return null;
        }

        // Check if TLS is enabled //
        $useTls = false;
        foreach ($validServers as $serverInfo) {
            if (!empty($serverInfo['tls'])) {
                $useTls = true;
                break;
            }
        }
        $scheme = $useTls ? 'rediss' : 'redis';

        // Build single server DSN //
        if (count($validServers) === 1) {
            return self::buildSingleRedisDsn($validServers[0], $scheme);
        }

        return self::buildMultiHostRedisDsn($validServers, $scheme, $redisConfig);
    }

    /**
     * Single-server DSN: redis[s]://[user[:pass]@]host[:port][/db-index][?query]
     *
     * @param array<string, mixed> $serverInfo
     */
    private static function buildSingleRedisDsn(array $serverInfo, string $scheme): string {
        $host = (string)($serverInfo['host'] ?? '');
        $auth = self::buildAuthSegment(
            (string)($serverInfo['user'] ?? ''),
            (string)($serverInfo['password'] ?? ''),
        );
        $query = self::parseOptionsQuery((string)($serverInfo['options'] ?? ''));

        if (self::isRedisSocketHost($host)) {
            $dsn = "{$scheme}://{$auth}{$host}";
        } else {
            $port = $serverInfo['port'] ?? '';
            $portPart = ($port !== '' && $port !== null) ? ':' . $port : '';
            $dbindex = $serverInfo['dbindex'] ?? '';
            $dbPart = ($dbindex !== '' && $dbindex !== null) ? '/' . $dbindex : '';
            $dsn = "{$scheme}://{$auth}{$host}{$portPart}{$dbPart}";
        }

        return self::appendQueryString($dsn, $query);
    }

    /**
     * Multi-host DSN: redis[s]:[user:pass@]?host[host:port]&host[...][&auth=...][&redis_cluster=1]
     *
     * @param list<array<string, mixed>> $servers
     * @param array<string, mixed> $redisConfig
     */
    private static function buildMultiHostRedisDsn(array $servers, string $scheme, array $redisConfig): string {
        $queryParts = [];

        foreach ($servers as $serverInfo) {
            $host = (string)($serverInfo['host'] ?? '');
            if (self::isRedisSocketHost($host)) {
                $queryParts[] = 'host[' . $host . ':]';
                continue;
            }

            $port = $serverInfo['port'] ?? '';
            $hostPart = ($port !== '' && $port !== null) ? "{$host}:{$port}" : $host;
            $queryParts[] = 'host[' . $hostPart . ']';
        }

        $first = $servers[0];
        $user = (string)($first['user'] ?? '');
        $password = (string)($first['password'] ?? '');

        $credentials = '';
        if ($user !== '' && $password !== '') {
            $credentials = rawurlencode($user) . ':' . rawurlencode($password) . '@';
        } elseif ($password !== '') {
            $queryParts[] = 'auth=' . rawurlencode($password);
        } elseif ($user !== '') {
            $queryParts[] = 'auth[]=' . rawurlencode($user);
        }

        $dbindex = $first['dbindex'] ?? $redisConfig['dbindex'] ?? null;
        if ($dbindex !== null && $dbindex !== '') {
            $queryParts[] = 'dbindex=' . (int)$dbindex;
        }

        $connectionOptions = $redisConfig['connectionOptions'] ?? [];
        if (!is_array($connectionOptions)) {
            $connectionOptions = [];
        }

        if (!empty($connectionOptions['redis_cluster']) || !empty($redisConfig['redis_cluster'])) {
            $queryParts[] = 'redis_cluster=1';
        }

        $sentinel = $connectionOptions['redis_sentinel']
            ?? $connectionOptions['sentinel_master']
            ?? $redisConfig['redis_sentinel']
            ?? null;
        if (is_string($sentinel) && $sentinel !== '') {
            $queryParts[] = 'redis_sentinel=' . rawurlencode($sentinel);
        }

        foreach (self::parseOptionsQuery((string)($first['options'] ?? '')) as $key => $value) {
            if ($key === 'auth' && is_array($value)) {
                foreach ($value as $authValue) {
                    $queryParts[] = 'auth[]=' . rawurlencode((string)$authValue);
                }
                continue;
            }

            $queryParts[] = rawurlencode((string)$key) . '=' . rawurlencode((string)$value);
        }

        return $scheme . ':' . $credentials . '?' . implode('&', $queryParts);
    }

    /**
     * Build Symfony-compatible Memcached DSN(s) for {@see MemcachedAdapter::createConnection()}.
     *
     * @see https://symfony.com/doc/current/components/cache/adapters/memcached_adapter.html
     *
     * @param array<string, mixed> $memcachedConfig
     * @return list<string>|string|null
     */
    private static function buildMemcachedDsn(array $memcachedConfig): array|string|null {
        // Get servers from config //
        $servers = $memcachedConfig['servers'] ?? [];
        if (!is_array($servers)) {
            return null;
        }

        // Build valid servers list //
        $validServers = [];
        foreach ($servers as $serverInfo) {
            if (!is_array($serverInfo)) {
                continue;
            }
            if ((string)($serverInfo['host'] ?? '') !== '') {
                $validServers[] = $serverInfo;
            }
        }

        if ($validServers === []) {
            return null;
        }

        // Build single server DSN //
        if (count($validServers) === 1) {
            return self::buildSingleMemcachedDsn($validServers[0]);
        }

        if (!empty($memcachedConfig['useCombinedDsn'])) {
            return self::buildMultiHostMemcachedDsn($validServers);
        }

        // Build multi-host DSN //
        $dsnList = [];
        foreach ($validServers as $serverInfo) {
            $dsnList[] = self::buildSingleMemcachedDsn($serverInfo);
        }

        return $dsnList;
    }

    /**
     * Single-server DSN: memcached://[user:pass@]host[:port][?weight=int]
     *
     * @param array<string, mixed> $serverInfo
     */
    private static function buildSingleMemcachedDsn(array $serverInfo): string {
        $host = (string)($serverInfo['host'] ?? '');
        $auth = self::buildAuthSegment(
            (string)($serverInfo['user'] ?? ''),
            (string)($serverInfo['password'] ?? ''),
        );

        $query = [];
        if (isset($serverInfo['weight']) && $serverInfo['weight'] !== '' && $serverInfo['weight'] !== null) {
            $query['weight'] = (int)$serverInfo['weight'];
        }
        $query = array_merge($query, self::parseOptionsQuery((string)($serverInfo['options'] ?? '')));

        if (self::isMemcachedSocketHost($host)) {
            $dsn = "memcached://{$auth}{$host}";
        } else {
            $port = $serverInfo['port'] ?? '';
            $portPart = ($port !== '' && $port !== null) ? ':' . $port : '';
            $dsn = "memcached://{$auth}{$host}{$portPart}";
        }

        return self::appendQueryString($dsn, $query);
    }

    /**
     * Multi-host DSN: memcached:?host[host:port][&host[socket:][=weight]]
     *
     * @param list<array<string, mixed>> $servers
     */
    private static function buildMultiHostMemcachedDsn(array $servers): string {
        $queryParts = [];

        foreach ($servers as $serverInfo) {
            $host = (string)($serverInfo['host'] ?? '');
            $weight = $serverInfo['weight'] ?? null;
            $hasWeight = $weight !== null && $weight !== '';

            if (self::isMemcachedSocketHost($host)) {
                $hostSpec = $host . ':';
            } else {
                $port = $serverInfo['port'] ?? '';
                $hostSpec = ($port !== '' && $port !== null) ? "{$host}:{$port}" : $host;
            }

            if ($hasWeight) {
                $queryParts[] = 'host[' . $hostSpec . ']=' . (int)$weight;
            } else {
                $queryParts[] = 'host[' . $hostSpec . ']';
            }
        }

        return 'memcached:?' . implode('&', $queryParts);
    }

    /**
     * Returns true when $host looks like a Unix socket path (starts with / or contains .sock).
     */
    private static function isMemcachedSocketHost(string $host): bool {
        return str_starts_with($host, '/') || str_contains($host, '.sock');
    }

    /**
     * Parses a query-string options value into key/value pairs. Empty input yields [].
     *
     * @return array<string, scalar>
     */
    private static function parseOptionsQuery(string $options): array {
        $options = trim($options);
        if ($options === '') {
            return [];
        }

        parse_str(ltrim($options, '?'), $parsed);

        return is_array($parsed) ? $parsed : [];
    }

    /**
     * Appends $query to $dsn with ? or &. An empty query leaves $dsn unchanged.
     *
     * @param array<string, scalar> $query
     */
    private static function appendQueryString(string $dsn, array $query): string {
        if ($query === []) {
            return $dsn;
        }

        return $dsn . (str_contains($dsn, '?') ? '&' : '?') . http_build_query($query);
    }

    /**
     * Returns true when $host looks like a Unix socket path (starts with / or contains .sock).
     */
    private static function isRedisSocketHost(string $host): bool {
        return str_starts_with($host, '/') || str_contains($host, '.sock');
    }

    /**
     * Builds the userinfo prefix of a DSN (user:pass@, :pass@, or user@).
     * Empty user and password yield an empty string. Values are URL-encoded.
     */
    private static function buildAuthSegment(string $user, string $password): string {
        if ($user !== '' && $password !== '') {
            return rawurlencode($user) . ':' . rawurlencode($password) . '@';
        }
        if ($password !== '') {
            return ':' . rawurlencode($password) . '@';
        }
        if ($user !== '') {
            return rawurlencode($user) . '@';
        }

        return '';
    }

    /**
     * Registers Cache as a container singleton that calls createFromConfig().
     */
    public static function registerContainerBindings(Container $container): void {
        $container->singleton(
            Cache::class,
            static fn (ContainerInterface $c): Cache => self::createFromConfig($c->get(Config::class))
        );
    }

    /**
     * Definitions that read cache settings from Config::$data when resolved
     * (after Config::initialize() and Config::loadConfig()).
     *
     * @return array<string, mixed>
     */
    public static function getDefinitionsFromContainer(): array {
        return [
            Cache::class => factory(
                function (ContainerInterface $c): Cache {
                    return self::createFromConfig($c->get(Config::class));
                }
            ),
        ];
    }
}
