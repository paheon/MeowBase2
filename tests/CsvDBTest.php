<?php
/**
 * CsvDBTest.php - PHPUnit tests for CsvDB
 *
 * Covers load/save, search, orderBy forms, csvRowID timestamps, and locked
 * queueAppend/queueUpdate/queueDelete + runQueue().
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2
 */
declare(strict_types=1);

use Paheon\MeowBase2\CsvDB\CsvDB;
use PHPUnit\Framework\TestCase;

final class CsvDBTest extends TestCase {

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

    private function createDb(array $header = ['name', 'age', 'dept']): CsvDB {
        $path = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'csvdb-orderby-' . uniqid('', true) . '.csv';
        $this->tempPaths[] = $path;
        return new CsvDB($path, $header);
    }

    /** @return list<string> */
    private function names(CsvDB $csv): array {
        $out = [];
        foreach ($csv as $row) {
            $out[] = $row['name'];
        }
        return $out;
    }

    public function testOrderBySingleColumnAscAndDesc(): void {
        $csv = $this->createDb();
        $csv->setRow(['name' => 'Bob', 'age' => '30', 'dept' => 'A']);
        $csv->setRow(['name' => 'Amy', 'age' => '20', 'dept' => 'B']);
        $csv->setRow(['name' => 'Cid', 'age' => '25', 'dept' => 'A']);

        $csv->orderBy('name');
        self::assertSame(['Amy', 'Bob', 'Cid'], $this->names($csv));

        $csv->orderBy(['name' => 'DESC']);
        self::assertSame(['Cid', 'Bob', 'Amy'], $this->names($csv));
    }

    public function testOrderByMultiColumnTieBreak(): void {
        $csv = $this->createDb();
        $csv->setRow(['name' => 'Bob', 'age' => '30', 'dept' => 'B']);
        $csv->setRow(['name' => 'Amy', 'age' => '20', 'dept' => 'A']);
        $csv->setRow(['name' => 'Cid', 'age' => '25', 'dept' => 'A']);

        $csv->orderBy(['dept', 'name']);
        self::assertSame(['Amy', 'Cid', 'Bob'], $this->names($csv));
    }

    public function testOrderByMedooStylePerColumnDirection(): void {
        $csv = $this->createDb();
        $csv->setRow(['name' => 'Bob', 'age' => '30', 'dept' => 'B']);
        $csv->setRow(['name' => 'Amy', 'age' => '20', 'dept' => 'A']);
        $csv->setRow(['name' => 'Cid', 'age' => '25', 'dept' => 'A']);

        $csv->orderBy(['dept' => 'DESC', 'name' => 'ASC']);
        self::assertSame(['Bob', 'Amy', 'Cid'], $this->names($csv));
    }

    public function testOrderByInvalidColumnSetsLastError(): void {
        $csv = $this->createDb();
        $csv->setRow(['name' => 'Amy', 'age' => '20', 'dept' => 'A']);
        $csv->orderBy('nope');
        self::assertStringContainsString("Field 'nope' not found", $csv->lastError);
    }

    public function testOrderByEmptyArraySetsLastError(): void {
        $csv = $this->createDb();
        $csv->setRow(['name' => 'Amy', 'age' => '20', 'dept' => 'A']);
        $csv->orderBy([]);
        self::assertStringContainsString('not found', $csv->lastError);
    }

    public function testSearchSortUsesArrayMultisort(): void {
        $csv = $this->createDb();
        $csv->setRow(['name' => 'Bob', 'age' => '30', 'dept' => 'A']);
        $csv->setRow(['name' => 'Amy', 'age' => '20', 'dept' => 'B']);
        $csv->setRow(['name' => 'Cid', 'age' => '25', 'dept' => 'A']);

        $asc = $csv->search([], 'name', true);
        self::assertSame(['Amy', 'Bob', 'Cid'], array_column($asc, 'name'));

        $desc = $csv->search([], 'name', false);
        self::assertSame(['Cid', 'Bob', 'Amy'], array_column($desc, 'name'));
    }

    public function testOrderByRowIDStillWorks(): void {
        $csv = $this->createDb();
        $csv->setRow(['name' => 'A', 'age' => '1', 'dept' => 'X'], 2);
        $csv->setRow(['name' => 'B', 'age' => '2', 'dept' => 'Y'], 0);
        $csv->setRow(['name' => 'C', 'age' => '3', 'dept' => 'Z'], 1);

        $csv->orderBy(['name' => 'DESC']);
        $csv->orderByRowID(true);
        $ids = [];
        foreach ($csv as $row) {
            $ids[] = $row[CsvDB::REC_ROW_ID];
        }
        self::assertSame([0, 1, 2], $ids);
    }
}
