<?php
/**
 * QueueDsn.php - Parse Memcached/Redis DSN strings
 *
 * Normalizes Symfony-style DSNs and server arrays for queue stores so Queue
 * config can share the same DSN shape as Cache without coupling the two
 * driverLists.
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2\Queue\Transport
 */
declare(strict_types=1);

namespace Paheon\MeowBase2\Queue\Transport;

class QueueDsn {

    /**
     * Build a Symfony-compatible Redis DSN for {@see \Symfony\Component\Cache\Adapter\RedisAdapter::createConnection()}.
     *
     * @see https://symfony.com/doc/current/components/cache/adapters/redis_adapter.html
     *
     * @param array<string, mixed> $redisConfig
     */
    public static function buildRedisDsn(array $redisConfig): ?string {
        $servers = $redisConfig['servers'] ?? [];
        if (!is_array($servers)) {
            return null;
        }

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

        $useTls = false;
        foreach ($validServers as $serverInfo) {
            if (!empty($serverInfo['tls'])) {
                $useTls = true;
                break;
            }
        }
        $scheme = $useTls ? 'rediss' : 'redis';

        if (count($validServers) === 1) {
            return self::buildSingleRedisDsn($validServers[0], $scheme);
        }

        return self::buildMultiHostRedisDsn($validServers, $scheme, $redisConfig);
    }

    /**
     * Build Symfony-compatible Memcached DSN(s) for {@see \Symfony\Component\Cache\Adapter\MemcachedAdapter::createConnection()}.
     *
     * @see https://symfony.com/doc/current/components/cache/adapters/memcached_adapter.html
     *
     * @param array<string, mixed> $memcachedConfig
     * @return list<string>|string|null
     */
    public static function buildMemcachedDsn(array $memcachedConfig): array|string|null {
        $servers = $memcachedConfig['servers'] ?? [];
        if (!is_array($servers)) {
            return null;
        }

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

        if (count($validServers) === 1) {
            return self::buildSingleMemcachedDsn($validServers[0]);
        }

        if (!empty($memcachedConfig['useCombinedDsn'])) {
            return self::buildMultiHostMemcachedDsn($validServers);
        }

        $dsnList = [];
        foreach ($validServers as $serverInfo) {
            $dsnList[] = self::buildSingleMemcachedDsn($serverInfo);
        }

        return $dsnList;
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
     * Return true when the Redis host is a Unix socket path (starts with `/` or contains `.sock`).
     */
    private static function isRedisSocketHost(string $host): bool {
        return str_starts_with($host, '/') || str_contains($host, '.sock');
    }

    /**
     * Return true when the Memcached host is a Unix socket path (starts with `/` or contains `.sock`).
     */
    private static function isMemcachedSocketHost(string $host): bool {
        return str_starts_with($host, '/') || str_contains($host, '.sock');
    }

    /**
     * Parse an options query string into key/value pairs. Empty input yields an empty array.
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
     * Append query parameters to a DSN, using `?` or `&` as needed. Returns the
     * original DSN when the query array is empty.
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
     * Build the URL auth prefix (`user:pass@`, `:pass@`, or `user@`) for a DSN.
     * Returns an empty string when both user and password are empty.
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
}
