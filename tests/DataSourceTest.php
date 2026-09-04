<?php
declare(strict_types=1);

use Paheon\MeowBase2\Config;
use Paheon\MeowBase2\Container;
use Paheon\MeowBase2\DataSource\Adapter\ArraySourceAdapter;
use Paheon\MeowBase2\DataSource\Adapter\FileSourceAdapter;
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

final class ProtectedDateTransformHost {
    protected function inboundUnixTime(mixed $value, array $row = []): int {
        return 42;
    }

    public function arrayCallable(): array {
        return [$this, 'inboundUnixTime'];
    }

    public function closure(): \Closure {
        return fn (mixed $v, array $row): int => $this->inboundUnixTime($v, $row);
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

        self::assertSame(1, $ds->update(['id' => 50, 'email' => 'Z@Z.com', 'label' => 'ignored'], ['id' => 1]));
        $updated = $adapter->rows[0];
        self::assertArrayNotHasKey('label', $updated);
        self::assertSame(1, $updated['user_id']);
        self::assertSame('Z@Z.com', $updated['email']);
    }

    public function testPartialUpdateDoesNotRequireOmittedFields(): void {
        $schema = $this->schema();
        $schema['status'] = ['type' => 'string'];
        $adapter = new ArraySourceAdapter([
            ['user_id' => 1, 'email' => 'a@x.com', 'status' => 'busy'],
        ]);
        $ds = new DataSource($this->meow(), $adapter, $schema);
        self::assertSame(1, $ds->update(['status' => 'idle'], ['id' => 1]));
        self::assertSame('', $ds->lastError);
        self::assertSame('idle', $adapter->rows[0]['status']);
        self::assertSame('a@x.com', $adapter->rows[0]['email']);
        self::assertFalse($ds->insert(['status' => 'idle']));
        self::assertStringContainsString('required', $ds->lastError);
    }

    public function testDeleteThroughDataSource(): void {
        $adapter = new ArraySourceAdapter($this->seed());
        $ds = new DataSource($this->meow(), $adapter, $this->schema());
        self::assertSame(1, $ds->delete(['id' => 1]));
        self::assertSame('', $ds->lastError);
        self::assertSame(1, $adapter->count(null));
        self::assertSame(2, $adapter->get(null, ['user_id' => 2])['user_id'] ?? null);
    }

    public function testJsonFileSuccessfulEmptySelectClearsLastError(): void {
        $path = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ds-json-' . uniqid('', true) . '.json';
        file_put_contents($path, '{not json');
        try {
            $adapter = new FileSourceAdapter($path, FileSourceAdapter::JSON);
            $ds = new DataSource($this->meow(), $adapter);
            self::assertSame([], $ds->select());
            self::assertNotSame('', $ds->lastError);
            file_put_contents($path, '[]');
            self::assertSame([], $ds->select());
            self::assertSame('', $ds->lastError);
            self::assertSame('', $adapter->lastError);
        } finally {
            if (is_file($path)) {
                unlink($path);
            }
        }
    }

    public function testUpdateNoMatchDoesNotSetLastError(): void {
        $adapter = new ArraySourceAdapter($this->seed());
        $ds = new DataSource($this->meow(), $adapter, $this->schema());
        self::assertSame(0, $ds->update(['email' => 'z@z.com'], ['id' => 999]));
        self::assertSame('', $ds->lastError);
    }

    public function testDeleteNoMatchDoesNotSetLastError(): void {
        $adapter = new ArraySourceAdapter($this->seed());
        $ds = new DataSource($this->meow(), $adapter, $this->schema());
        self::assertSame(0, $ds->delete(['id' => 999]));
        self::assertSame('', $ds->lastError);
    }

    public function testUpdateAdapterFailureCopiesLastError(): void {
        $ds = new DataSource($this->meow(), new ErrorSelectAdapter(), $this->schema());
        self::assertSame(0, $ds->update(['email' => 'a@x.com'], ['id' => 1]));
        self::assertSame('boom', $ds->lastError);
    }

    public function testUpdateAdapterFailureThrowsWhenUseException(): void {
        $ds = new DataSource($this->meow(), new ErrorSelectAdapter(), $this->schema());
        $ds->useException = true;
        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('boom');
        $ds->update(['email' => 'a@x.com'], ['id' => 1]);
    }

    public function testDeleteAdapterFailureThrowsWhenUseException(): void {
        $ds = new DataSource($this->meow(), new ErrorSelectAdapter(), $this->schema());
        $ds->useException = true;
        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('boom');
        $ds->delete(['id' => 1]);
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

    public function testProtectedArrayCallableTransformIsSkipped(): void {
        $host = new ProtectedDateTransformHost();
        $ds = new DataSource($this->meow(), new ArraySourceAdapter([
            ['login_time' => 'keep-me'],
        ]), [
            'loginTime' => [
                'source' => 'login_time',
                'transform' => $host->arrayCallable(),
            ],
        ]);
        self::assertSame('keep-me', $ds->get()['loginTime'] ?? null);
    }

    public function testClosureWrappingProtectedMethodRunsTransform(): void {
        $host = new ProtectedDateTransformHost();
        $ds = new DataSource($this->meow(), new ArraySourceAdapter([
            ['login_time' => 'keep-me'],
        ]), [
            'loginTime' => [
                'source' => 'login_time',
                'transform' => $host->closure(),
            ],
        ]);
        self::assertSame(42, $ds->get()['loginTime'] ?? null);
    }
}
