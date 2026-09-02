<?php
declare(strict_types=1);

use Paheon\MeowBase2\DataSource\Adapter\ArraySourceAdapter;
use PHPUnit\Framework\TestCase;

final class DataSourceTest extends TestCase {

    public function testArraySelectWhereAndGet(): void {
        $adapter = new ArraySourceAdapter([
            ['user_id' => 1, 'email' => 'a@x.com'],
            ['user_id' => 2, 'email' => 'b@x.com'],
        ]);
        $rows = $adapter->select(null, ['email' => 'b@x.com']);
        self::assertCount(1, $rows);
        self::assertSame(2, $rows[0]['user_id']);
        $one = $adapter->get(null, ['user_id' => 1]);
        self::assertSame('a@x.com', $one['email'] ?? null);
        self::assertTrue($adapter->has(['user_id' => 2]));
        self::assertSame(2, $adapter->count(null));
    }

    public function testArrayInsertUpdateDelete(): void {
        $adapter = new ArraySourceAdapter([['id' => 1, 'n' => 'a']]);
        self::assertTrue($adapter->insert(['id' => 2, 'n' => 'b']));
        self::assertSame(1, $adapter->update(['n' => 'c'], ['id' => 1]));
        self::assertSame(1, $adapter->delete(['id' => 2]));
        self::assertSame(1, $adapter->count(null));
        self::assertSame('c', $adapter->get(null, ['id' => 1])['n']);
    }

    public function testFromSerializedInvalidSetsLastError(): void {
        $adapter = ArraySourceAdapter::fromSerialized('not-serialized');
        self::assertSame([], $adapter->select());
        self::assertNotSame('', $adapter->lastError);
    }

    public function testLimitOffsetUpdateDeleteTargetSecondDuplicateRow(): void {
        $adapter = new ArraySourceAdapter([
            ['n' => 'dup'],
            ['n' => 'dup'],
        ]);
        self::assertSame(1, $adapter->update(['n' => 'second'], ['LIMIT' => [1, 1]]));
        self::assertSame(
            [['n' => 'dup'], ['n' => 'second']],
            $adapter->select()
        );
        self::assertSame(1, $adapter->delete(['LIMIT' => [1, 1]]));
        self::assertSame([['n' => 'dup']], $adapter->select());
    }
}
