<?php
/**
 * CachedDBCSVTest.php - PHPUnit tests for CachedDBCSV
 *
 * Covers Medoo-style select/get/has/count, ORDER/LIMIT, cache-aside hits, and autoClear of
 * table tags on writes.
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
use Paheon\MeowBase2\SysLog\SysLog;
use PHPUnit\Framework\TestCase;

final class CachedDBCSVTest extends TestCase {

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
            'siteID' => 'cacheddb-csv-test',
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

    private function createCsvDb(bool $enableCache = false): CachedDBCSV {
        $path = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'cacheddb-csv-' . uniqid('', true) . '.csv';
        $this->tempPaths[] = $path;

        $db = CachedDBFactory::create([
            'engine' => CachedDBFactory::ENGINE_CSV,
            'csv' => [
                'path' => $path,
                'header' => ['name', 'score'],
            ],
            'enableCache' => $enableCache,
        ], CacheFactory::create($this->arrayCacheConfig()), new SysLog(sys_get_temp_dir(), SysLog::DEBUG));

        self::assertInstanceOf(CachedDBCSV::class, $db);

        return $db;
    }

    public function testCrudOperations(): void {
        $db = $this->createCsvDb();

        $db->create('users', ['name', 'score']);

        $rowInsert = 0;
        $db->insert('users', ['name' => 'Alice', 'score' => '10'], null, $rowInsert);
        $db->insert('users', ['name' => 'Bob', 'score' => '20'], null, $rowInsert);

        self::assertSame(2, $db->count('users', null, '*'));
        self::assertTrue($db->has('users', null, ['name' => 'Alice']));

        $alice = $db->get('users', null, ['name', 'score'], ['name' => 'Alice']);
        self::assertSame('Alice', $alice['name'] ?? null);
        self::assertSame('10', $alice['score'] ?? null);

        $rows = $db->select('users', null, ['name', 'score'], ['score[>=]' => '10']);
        self::assertCount(2, $rows);
        self::assertSame('20', $db->max('users', null, 'score'));

        $rowUpdate = 0;
        $db->update('users', ['score' => '15'], ['name' => 'Alice'], $rowUpdate);
        self::assertSame(1, $rowUpdate);
        self::assertSame('15', $db->get('users', null, ['score'], ['name' => 'Alice'])['score'] ?? null);

        $rowDelete = 0;
        $db->delete('users', ['name' => 'Bob'], $rowDelete);
        self::assertSame(1, $rowDelete);
        self::assertSame(1, $db->count('users', null, '*'));
    }

    public function testReplaceInsertsOrUpdates(): void {
        $db = $this->createCsvDb();
        $db->create('users', ['name', 'score']);
        $db->insert('users', ['name' => 'Alice', 'score' => '1']);

        $rowReplace = 0;
        $db->replace('users', ['name' => 'Alice', 'score' => '9'], ['name' => 'Alice'], $rowReplace);
        self::assertSame('9', $db->get('users', null, ['score'], ['name' => 'Alice'])['score'] ?? null);

        $db->replace('users', ['name' => 'Bob', 'score' => '2'], ['name' => 'Bob'], $rowReplace);
        self::assertSame(2, $db->count('users', null, '*'));
    }

    public function testSelectUsesCacheWhenEnabled(): void {
        $db = $this->createCsvDb(enableCache: true);
        $db->create('users', ['name']);
        $db->insert('users', ['name' => 'Cached']);

        $first = $db->select('users', null, ['name']);
        $second = $db->select('users', null, ['name']);

        self::assertCount(1, $first);
        self::assertSame($first, $second);

        $db->delTableCache('users');
        $rowInsert = 0;
        $db->insert('users', ['name' => 'Fresh'], null, $rowInsert, false);
        $third = $db->select('users', null, ['name']);
        self::assertCount(2, $third);
    }

    public function testRandReturnsMatchingRows(): void {
        $db = $this->createCsvDb();
        $db->create('users', ['name']);
        $db->insert('users', ['name' => 'A']);
        $db->insert('users', ['name' => 'B']);

        $rows = $db->rand('users', null, ['name'], ['name' => 'A']);
        self::assertCount(1, $rows);
        self::assertSame('A', $rows[0]['name'] ?? null);
    }

    public function testIdReturnsLastInsertedRowId(): void {
        $db = $this->createCsvDb();
        $db->create('users', ['name']);
        $db->insert('users', ['name' => 'First']);
        $db->insert('users', ['name' => 'Second']);

        self::assertNotNull($db->id());
    }

    public function testSelectOrderBySingleColumn(): void {
        $db = $this->createCsvDb();
        $db->create('users', ['name', 'score']);
        $db->insert('users', ['name' => 'Bob', 'score' => '20']);
        $db->insert('users', ['name' => 'Amy', 'score' => '10']);
        $db->insert('users', ['name' => 'Cid', 'score' => '30']);

        $asc = $db->select('users', null, ['name', 'score'], ['ORDER' => ['name' => 'ASC']]);
        self::assertSame(['Amy', 'Bob', 'Cid'], array_column($asc ?? [], 'name'));

        $byString = $db->select('users', null, ['name', 'score'], ['ORDER' => 'name']);
        self::assertSame(['Amy', 'Bob', 'Cid'], array_column($byString ?? [], 'name'));

        $desc = $db->select('users', null, ['name', 'score'], ['ORDER' => ['name' => 'DESC']]);
        self::assertSame(['Cid', 'Bob', 'Amy'], array_column($desc ?? [], 'name'));
    }

    public function testSelectOrderByMultiColumnAndLimit(): void {
        $db = $this->createCsvDb();
        $db->create('users', ['name', 'score']);
        $db->insert('users', ['name' => 'Bob', 'score' => '10']);
        $db->insert('users', ['name' => 'Amy', 'score' => '10']);
        $db->insert('users', ['name' => 'Cid', 'score' => '20']);

        $rows = $db->select('users', null, ['name', 'score'], [
            'ORDER' => ['score' => 'ASC', 'name' => 'ASC'],
            'LIMIT' => 2,
        ]);
        self::assertSame(['Amy', 'Bob'], array_column($rows ?? [], 'name'));
    }

    public function testSelectOrderByListDefaultsToAsc(): void {
        $db = $this->createCsvDb();
        $db->create('users', ['name', 'score']);
        $db->insert('users', ['name' => 'Bob', 'score' => '20']);
        $db->insert('users', ['name' => 'Amy', 'score' => '10']);

        $rows = $db->select('users', null, ['name'], ['ORDER' => ['name']]);
        self::assertSame(['Amy', 'Bob'], array_column($rows ?? [], 'name'));
    }

    public function testFormatCsvStatement(): void {
        $db = $this->createCsvDb();
        $method = new \ReflectionMethod(CachedDBCSV::class, 'formatCsvStatement');
        $method->setAccessible(true);

        self::assertSame(
            "SELECT `name`, `score` FROM `users` WHERE `name` = 'Amy' ORDER BY `name` ASC LIMIT 1",
            $method->invoke($db, 'Sel', 'users', null, ['name', 'score'], [
                'name' => 'Amy',
                'ORDER' => ['name' => 'ASC'],
                'LIMIT' => 1,
            ])
        );

        self::assertSame(
            "SELECT * FROM `demo_test` WHERE `value` >= 500",
            $method->invoke($db, 'Sel', 'demo_test', null, null, ['value[>=]' => 500])
        );

        self::assertSame(
            "SELECT * FROM `demo_test` WHERE `name` = 'name-00050' LIMIT 1",
            $method->invoke($db, 'Get', 'demo_test', null, ['*'], ['name' => 'name-00050'])
        );

        self::assertSame(
            "SELECT EXISTS(SELECT 1 FROM `demo_test` WHERE `name` = 'name-00001')",
            $method->invoke($db, 'Has', 'demo_test', null, ['name' => 'name-00001'], ['name' => 'name-00001'])
        );

        self::assertSame(
            'SELECT COUNT(*) FROM `demo_test`',
            $method->invoke($db, 'Cnt', 'demo_test', null, '*', null)
        );

        self::assertSame(
            'SELECT AVG(`value`) FROM `demo_test`',
            $method->invoke($db, 'Avg', 'demo_test', null, 'value', null)
        );
    }
}
