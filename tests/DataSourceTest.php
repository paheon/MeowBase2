<?php
declare(strict_types=1);

use Paheon\MeowBase2\Config;
use Paheon\MeowBase2\Container;
use Paheon\MeowBase2\DataSource\Adapter\ArraySourceAdapter;
use Paheon\MeowBase2\DataSource\Adapter\SourceAdapterInterface;
use Paheon\MeowBase2\DataSource\DataSource;
use Paheon\MeowBase2\MeowBase;
use PHPUnit\Framework\TestCase;

final class ReadOnlyAdapter implements SourceAdapterInterface {

    public bool $called = false;

    public function canWrite(): bool {
        return false;
    }

    public function select(?array $columns = null, ?array $where = null): array {
        return [];
    }

    public function get(?array $columns = null, ?array $where = null): ?array {
        return null;
    }

    public function has(?array $where = null): bool {
        return false;
    }

    public function count(?array $where = null): int {
        return 0;
    }

    public function insert(array $row): bool {
        $this->called = true;
        return false;
    }

    public function update(array $data, ?array $where = null): int {
        $this->called = true;
        return 0;
    }

    public function delete(?array $where = null): int {
        $this->called = true;
        return 0;
    }
}

final class ErrorSelectAdapter implements SourceAdapterInterface {

    public string $lastError = 'boom';

    public function canWrite(): bool {
        return true;
    }

    public function select(?array $columns = null, ?array $where = null): array {
        return [];
    }

    public function get(?array $columns = null, ?array $where = null): ?array {
        return null;
    }

    public function has(?array $where = null): bool {
        return false;
    }

    public function count(?array $where = null): int {
        return 0;
    }

    public function insert(array $row): bool {
        return false;
    }

    public function update(array $data, ?array $where = null): int {
        return 0;
    }

    public function delete(?array $where = null): int {
        return 0;
    }
}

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

    private function meow(): MeowBase {
        $container = new Container();
        return new MeowBase($container, $container->get(Config::class), [], false);
    }

    /** @return array<string, array<string, mixed>> */
    private function schema(): array {
        return [
            'id' => ['source' => 'user_id', 'type' => 'int', 'readonly' => true],
            'email' => [
                'type' => 'string',
                'required' => true,
                'transform' => fn(mixed $v, array $row): string => strtolower((string) $v),
            ],
            'label' => ['calc' => fn(array $row): string => (string) ($row['email'] ?? '')],
        ];
    }

    /** @return list<array<string, mixed>> */
    private function seed(): array {
        return [
            ['user_id' => 1, 'email' => 'A@X.com'],
            ['user_id' => 2, 'email' => 'b@x.com'],
        ];
    }

    public function testMapAndReverseMapWhereOperator(): void {
        $ds = new DataSource($this->meow(), new ArraySourceAdapter($this->seed()), $this->schema());
        $rows = $ds->select(null, ['id[>]' => 1]);
        self::assertCount(1, $rows);
        self::assertSame(2, $rows[0]['id']);
    }

    public function testTypeTransformCalc(): void {
        $schema = $this->schema();
        $schema['age'] = ['type' => 'int'];
        $adapter = new ArraySourceAdapter([
            ['user_id' => 1, 'email' => 'A@X.com', 'age' => '21'],
            ['user_id' => 2, 'email' => 'b@x.com', 'age' => '22'],
        ]);
        $ds = new DataSource($this->meow(), $adapter, $schema);
        $rows = $ds->select();
        self::assertSame('a@x.com', $rows[0]['email']);
        self::assertSame('a@x.com', $rows[0]['label']);
        self::assertSame(21, $rows[0]['age']);
    }

    public function testSkipInvalidTrueDropsBadRow(): void {
        $adapter = new ArraySourceAdapter([
            ['user_id' => 1, 'email' => 'A@X.com'],
            ['user_id' => 2],
        ]);
        $ds = new DataSource($this->meow(), $adapter, $this->schema());
        $rows = $ds->select();
        self::assertCount(1, $rows);
        self::assertSame(1, $rows[0]['id']);
        self::assertNotSame('', $ds->lastError);
    }

    public function testSkipInvalidFalseAborts(): void {
        $adapter = new ArraySourceAdapter([
            ['user_id' => 1, 'email' => 'A@X.com'],
            ['user_id' => 2],
        ]);
        $ds = new DataSource($this->meow(), $adapter, $this->schema());
        $ds->skipInvalid = false;
        self::assertSame([], $ds->select());
    }

    public function testColumnsProjectionIncludesCalc(): void {
        $ds = new DataSource($this->meow(), new ArraySourceAdapter($this->seed()), $this->schema());
        $rows = $ds->select(['label']);
        self::assertCount(2, $rows);
        self::assertSame(['label' => 'a@x.com'], $rows[0]);
        self::assertSame(['label' => 'b@x.com'], $rows[1]);
    }

    public function testWriteDropsReadonlyAndCalc(): void {
        $adapter = new ArraySourceAdapter($this->seed());
        $ds = new DataSource($this->meow(), $adapter, $this->schema());
        self::assertTrue($ds->insert(['id' => 99, 'email' => 'C@X.com', 'label' => 'ignored']));
        $inserted = $adapter->rows[2];
        self::assertArrayNotHasKey('label', $inserted);
        self::assertArrayNotHasKey('id', $inserted);
        self::assertArrayNotHasKey('user_id', $inserted);
        self::assertSame('C@X.com', $inserted['email']);
    }

    public function testReadOnlyAdapterDoesNotCallWrite(): void {
        $adapter = new ReadOnlyAdapter();
        $ds = new DataSource($this->meow(), $adapter, $this->schema());
        self::assertFalse($ds->insert(['email' => 'a@x.com']));
        self::assertFalse($adapter->called);
        self::assertSame('DataSource: adapter is read-only', $ds->lastError);
    }

    public function testUnknownWhereFieldFails(): void {
        $ds = new DataSource($this->meow(), new ArraySourceAdapter($this->seed()), $this->schema());
        self::assertSame([], $ds->select(null, ['nope' => 1]));
        self::assertNotSame('', $ds->lastError);
    }

    public function testOrderReverseMapsAppFieldToSource(): void {
        $ds = new DataSource($this->meow(), new ArraySourceAdapter($this->seed()), $this->schema());
        $rows = $ds->select(null, ['ORDER' => ['id' => 'DESC']]);
        self::assertSame([2, 1], array_column($rows, 'id'));
    }

    public function testSelectCopiesAdapterLastErrorOnEmptyRead(): void {
        $ds = new DataSource($this->meow(), new ErrorSelectAdapter(), $this->schema());
        self::assertSame([], $ds->select());
        self::assertSame('boom', $ds->lastError);
    }
}
