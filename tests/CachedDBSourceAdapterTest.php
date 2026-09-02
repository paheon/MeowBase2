<?php
/**
 * CachedDBSourceAdapterTest.php - PHPUnit tests for CachedDBSourceAdapter
 *
 * Uses CachedDBFactory ENGINE_CSV (same factory + temp CSV setup as
 * CachedDBCSVTest) as the backing store. Table name is `users`.
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2
 */
declare(strict_types=1);

use Paheon\MeowBase2\Cache\Cache;
use Paheon\MeowBase2\Cache\CacheFactory;
use Paheon\MeowBase2\CachedDB\CachedDBCSV;
use Paheon\MeowBase2\CachedDB\CachedDBFactory;
use Paheon\MeowBase2\DataSource\Adapter\CachedDBSourceAdapter;
use Paheon\MeowBase2\SysLog\SysLog;
use PHPUnit\Framework\TestCase;

final class CachedDBSourceAdapterTest extends TestCase {

    private array $tempPaths = [];

    protected function tearDown(): void {
        foreach ($this->tempPaths as $path) {
            if (is_file($path)) {
                @unlink($path);
            }
        }
        $this->tempPaths = [];
        parent::tearDown();
    }

    /**
     * @return array<string, mixed>
     */
    private function arrayCacheConfig(): array {
        return [
            'enable' => true,
            'lifeTime' => 3600,
            'adapter' => Cache::ADAPTER_ARRAY,
            'siteID' => 'cacheddb-src-adapter-test',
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

    private function createCsvDb(): CachedDBCSV {
        $path = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'cacheddb-src-' . uniqid('', true) . '.csv';
        $this->tempPaths[] = $path;

        $db = CachedDBFactory::create([
            'engine' => CachedDBFactory::ENGINE_CSV,
            'csv' => [
                'path' => $path,
                'header' => ['email'],
            ],
            'enableCache' => false,
        ], CacheFactory::create($this->arrayCacheConfig()), new SysLog(sys_get_temp_dir(), SysLog::DEBUG));

        self::assertInstanceOf(CachedDBCSV::class, $db);

        return $db;
    }

    public function testSelectByEmailAfterTwoInserts(): void {
        $db = $this->createCsvDb();
        $db->create('users', ['email']);
        $adapter = new CachedDBSourceAdapter($db, 'users');

        self::assertTrue($adapter->insert(['email' => 'a@x.com']));
        self::assertTrue($adapter->insert(['email' => 'b@x.com']));

        $rows = $adapter->select(null, ['email' => 'b@x.com']);
        self::assertCount(1, $rows);
        self::assertSame('b@x.com', $rows[0]['email'] ?? null);
    }

    public function testCanWriteIsTrue(): void {
        $db = $this->createCsvDb();
        $db->create('users', ['email']);
        $adapter = new CachedDBSourceAdapter($db, 'users');
        self::assertTrue($adapter->canWrite());
    }

    public function testGetHasCountUpdateDelete(): void {
        $db = $this->createCsvDb();
        $db->create('users', ['email']);
        $adapter = new CachedDBSourceAdapter($db, 'users');

        $adapter->insert(['email' => 'a@x.com']);
        $adapter->insert(['email' => 'b@x.com']);

        self::assertSame('a@x.com', $adapter->get(null, ['email' => 'a@x.com'])['email'] ?? null);
        self::assertTrue($adapter->has(['email' => 'b@x.com']));
        self::assertFalse($adapter->has(['email' => 'missing@x.com']));
        self::assertSame(2, $adapter->count());
        self::assertSame(1, $adapter->count(['email' => 'a@x.com']));

        self::assertSame(1, $adapter->update(['email' => 'c@x.com'], ['email' => 'a@x.com']));
        self::assertSame('c@x.com', $adapter->get(null, ['email' => 'c@x.com'])['email'] ?? null);

        self::assertSame(1, $adapter->delete(['email' => 'b@x.com']));
        self::assertSame(1, $adapter->count());
        self::assertSame([], $adapter->select(null, ['email' => 'b@x.com']));
    }

    public function testSelectNullColumnsReturnsAllFields(): void {
        $db = $this->createCsvDb();
        $db->create('users', ['email']);
        $adapter = new CachedDBSourceAdapter($db, 'users');
        $adapter->insert(['email' => 'a@x.com']);

        $rows = $adapter->select();
        self::assertCount(1, $rows);
        self::assertSame('a@x.com', $rows[0]['email'] ?? null);
        self::assertSame('', $adapter->lastError);
    }
}
