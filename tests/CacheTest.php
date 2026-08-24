<?php
/**
 * CacheTest.php - PHPUnit tests for Cache
 *
 * Covers findItem/set/save, tags, expiry, and adapter behaviour used by CachedDB and
 * MeowBase::clearAllCache().
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2
 */
declare(strict_types=1);

use Paheon\MeowBase2\Cache\Cache;
use Paheon\MeowBase2\Cache\CacheFactory;
use PHPUnit\Framework\TestCase;

final class CacheTest extends TestCase {

    /**
     * @return array<string, mixed>
     */
    private function arrayAdapterConfig(): array {
        return [
            'enable' => true,
            'lifeTime' => 3600,
            'adapter' => Cache::ADAPTER_ARRAY,
            'siteID' => 'test-site',
            'adapterList' => [
                'array' => [
                    'defaultLifetime' => 3600,
                    'storeSerialized' => true,
                    'maxLifetime' => 0,
                    'maxItems' => 0,
                ],
            ],
        ];
    }

    private function createCache(): Cache {
        return CacheFactory::create($this->arrayAdapterConfig());
    }

    public function testCreateUsesArrayAdapter(): void {
        $cache = $this->createCache();

        self::assertSame(Cache::ADAPTER_ARRAY, $cache->getAdapter());
        self::assertSame('test-site', $cache->getSiteID());
        self::assertTrue($cache->enable);
    }

    public function testSafeKeyIsDeterministicForSameInput(): void {
        $cache = $this->createCache();

        $first = $cache->safeKey('user:1');
        $second = $cache->safeKey('user:1');

        self::assertIsString($first);
        self::assertSame($first, $second);
    }

    public function testSafeKeyReturnsNullForInvalidInput(): void {
        $cache = $this->createCache();

        self::assertNull($cache->safeKey(null));
    }

    public function testSetSaveAndGetRoundTrip(): void {
        $cache = $this->createCache();
        $key = 'round-trip-key';

        self::assertNotNull($cache->findItem($key));
        $cache->set(['name' => 'MeowBase']);
        self::assertTrue($cache->save());

        self::assertNotNull($cache->findItem($key));
        self::assertTrue($cache->isHit($key));
        self::assertSame(['name' => 'MeowBase'], $cache->get());
    }

    public function testDelItemRemovesCachedValue(): void {
        $cache = $this->createCache();
        $key = 'delete-me';

        $cache->findItem($key);
        $cache->set('temporary');
        $cache->save();

        self::assertTrue($cache->isHit($key));

        $cache->delItem($key);

        self::assertNotNull($cache->findItem($key));
        self::assertFalse($cache->isHitBySafeKey((string)$cache->safeKey($key)));
    }

    public function testOperationsReturnNullWhenDisabled(): void {
        $cache = $this->createCache();
        $cache->enable = false;

        self::assertNull($cache->findItem('any-key'));
        self::assertNull($cache->isHit('any-key'));
        self::assertNull($cache->get());
    }

    public function testClearEmptiesCache(): void {
        $cache = $this->createCache();
        $key = 'clear-key';

        $cache->findItem($key);
        $cache->set('value');
        $cache->save();

        $cache->clear(prune: false);

        self::assertNotNull($cache->findItem($key));
        self::assertFalse($cache->isHitBySafeKey((string)$cache->safeKey($key)));
    }
}
