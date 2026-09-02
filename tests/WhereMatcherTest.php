<?php
declare(strict_types=1);

use Paheon\MeowBase2\DataSource\WhereMatcher;
use PHPUnit\Framework\TestCase;

final class WhereMatcherTest extends TestCase {

    /** @return list<array<string, mixed>> */
    private function rows(): array {
        return [
            ['id' => 1, 'status' => 'active', 'age' => 20],
            ['id' => 2, 'status' => 'idle', 'age' => 30],
            ['id' => 3, 'status' => 'active', 'age' => 40],
        ];
    }

    public function testEquality(): void {
        $out = (new WhereMatcher())->filter($this->rows(), ['status' => 'active']);
        self::assertSame([1, 3], array_column($out, 'id'));
    }

    public function testGreaterThanOperator(): void {
        $out = (new WhereMatcher())->filter($this->rows(), ['age[>]' => 25]);
        self::assertSame([2, 3], array_column($out, 'id'));
    }

    public function testInOperator(): void {
        $out = (new WhereMatcher())->filter($this->rows(), ['id[IN]' => [1, 3]]);
        self::assertSame([1, 3], array_column($out, 'id'));
    }

    public function testLikeOperator(): void {
        $out = (new WhereMatcher())->filter($this->rows(), ['status[~]' => 'act%']);
        self::assertSame([1, 3], array_column($out, 'id'));
    }

    public function testOrderAndLimit(): void {
        $out = (new WhereMatcher())->filter($this->rows(), [
            'ORDER' => ['age' => 'DESC'],
            'LIMIT' => 2,
        ]);
        self::assertSame([3, 2], array_column($out, 'id'));
    }

    public function testLimitOffset(): void {
        $out = (new WhereMatcher())->filter($this->rows(), [
            'ORDER' => ['id' => 'ASC'],
            'LIMIT' => [1, 2],
        ]);
        self::assertSame([2, 3], array_column($out, 'id'));
    }

    public function testAndOrGroups(): void {
        $out = (new WhereMatcher())->filter($this->rows(), [
            'OR' => [
                'id' => 1,
                'AND' => ['status' => 'active', 'age[>]' => 35],
            ],
        ]);
        self::assertSame([1, 3], array_column($out, 'id'));
    }

    public function testNullWhereReturnsAll(): void {
        $out = (new WhereMatcher())->filter($this->rows(), null);
        self::assertCount(3, $out);
    }

    public function testUnsupportedOperatorIsNonMatch(): void {
        $out = (new WhereMatcher())->filter($this->rows(), ['age[BETWEEN]' => [20, 30]]);
        self::assertSame([], array_column($out, 'id'));
    }

    public function testUnsupportedOperatorWithNullValueDoesNotMatch(): void {
        $out = (new WhereMatcher())->filter($this->rows(), ['age[BETWEEN]' => null]);
        self::assertSame([], array_column($out, 'id'));
    }
}
