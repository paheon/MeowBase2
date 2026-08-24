<?php
/**
 * CachedDBFactoryTest.php - PHPUnit tests for CachedDBFactory
 *
 * Covers csv vs SQL engine selection from config and container bindings.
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
use Paheon\MeowBase2\CachedDB\CachedDBInterface;
use Paheon\MeowBase2\CachedDB\CachedDBSQL;
use Paheon\MeowBase2\Config;
use Paheon\MeowBase2\Container;
use Paheon\MeowBase2\SysLog\SysLog;
use PHPUnit\Framework\TestCase;

final class CachedDBFactoryTest extends TestCase {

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
            'siteID' => 'cacheddb-factory-test',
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
        return CacheFactory::create($this->arrayCacheConfig());
    }

    private function createLog(): SysLog {
        return new SysLog(sys_get_temp_dir(), SysLog::DEBUG, ['filename' => 'cacheddb-factory-test.log']);
    }

    private function tempCsvPath(): string {
        $path = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'cacheddb-factory-' . uniqid('', true) . '.csv';
        $this->tempPaths[] = $path;
        return $path;
    }

    public function testCreateCsvEngineFromSettings(): void {
        $csvPath = $this->tempCsvPath();
        $db = CachedDBFactory::create([
            'engine' => CachedDBFactory::ENGINE_CSV,
            'csv' => [
                'path' => $csvPath,
                'header' => ['name', 'score'],
            ],
            'enableCache' => false,
        ], $this->createCache(), $this->createLog());

        self::assertInstanceOf(CachedDBCSV::class, $db);
        self::assertFalse($db->enableCache);
    }

    public function testCreateFromConfigUsesCachedDBSection(): void {
        $csvPath = $this->tempCsvPath();
        $config = new Config();
        $config->data = [
            'CachedDB' => [
                'engine' => 'csv',
                'csv' => [
                    'path' => $csvPath,
                    'header' => ['name'],
                ],
                'enableCache' => false,
            ],
        ];

        $db = CachedDBFactory::createFromConfig($config, $this->createCache(), $this->createLog());

        self::assertInstanceOf(CachedDBCSV::class, $db);
    }

    public function testCreateFromConfigFallsBackToDbSection(): void {
        $csvPath = $this->tempCsvPath();
        $config = new Config();
        $config->data = [
            'db' => [
                'engine' => 'csv',
                'path' => $csvPath,
                'header' => ['name'],
            ],
        ];

        $db = CachedDBFactory::createFromConfig($config, $this->createCache(), $this->createLog());

        self::assertInstanceOf(CachedDBCSV::class, $db);
    }

    public function testCreateSqlEngineFromSettings(): void {
        if (!in_array('sqlite', \PDO::getAvailableDrivers(), true)) {
            self::markTestSkipped('SQLite PDO driver is not available');
        }

        $db = CachedDBFactory::create([
            'engine' => CachedDBFactory::ENGINE_SQL,
            'sql' => [
                'type' => 'sqlite',
                'database' => ':memory:',
            ],
            'enableCache' => false,
        ], $this->createCache(), $this->createLog());

        self::assertInstanceOf(CachedDBSQL::class, $db);

        $db->create('users', [
            'id' => ['INTEGER', 'PRIMARY KEY', 'AUTOINCREMENT'],
            'name' => ['TEXT'],
        ]);
        $db->insert('users', ['name' => 'Meow']);

        self::assertSame('Meow', $db->get('users', null, ['name'], ['name' => 'Meow'])['name'] ?? null);
    }

    public function testUnsupportedEngineThrows(): void {
        $this->expectException(InvalidArgumentException::class);

        CachedDBFactory::create([
            'engine' => 'unknown',
        ], $this->createCache(), $this->createLog());
    }

    public function testSqlEngineRequiresSqlConfig(): void {
        $this->expectException(InvalidArgumentException::class);

        CachedDBFactory::create([
            'engine' => CachedDBFactory::ENGINE_SQL,
        ], $this->createCache(), $this->createLog());
    }

    public function testRegisterContainerBindingsResolvesCachedDB(): void {
        $csvPath = $this->tempCsvPath();
        $container = new Container();
        $config = $container->get(Config::class);
        $config->data = [
            'Cache' => $this->arrayCacheConfig(),
            'Log' => [
                'path' => sys_get_temp_dir(),
                'level' => SysLog::DEBUG,
            ],
            'CachedDB' => [
                'engine' => 'csv',
                'csv' => [
                    'path' => $csvPath,
                    'header' => ['name'],
                ],
                'enableCache' => false,
            ],
        ];

        CacheFactory::registerContainerBindings($container);
        CachedDBFactory::registerContainerBindings($container);

        $first = $container->get(CachedDBInterface::class);
        $second = $container->get(CachedDBInterface::class);

        self::assertInstanceOf(CachedDBCSV::class, $first);
        self::assertSame($first, $second);
    }
}
