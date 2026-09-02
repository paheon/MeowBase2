<?php
/**
 * ApiSourceAdapterTest.php - PHPUnit tests for ApiSourceAdapter
 *
 * JsonAPI is mocked with getMockBuilder()->disableOriginalConstructor().
 * Reads fetch the collection then filter in PHP; writes are optional.
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2
 */
declare(strict_types=1);

use Paheon\MeowBase2\API\JsonAPI;
use Paheon\MeowBase2\DataSource\Adapter\ApiSourceAdapter;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

final class ApiSourceAdapterTest extends TestCase {

    public function testGetReadFiltersInMemory(): void {
        $api = $this->mockApi();
        $api->expects($this->once())
            ->method('request')
            ->with('/users', JsonAPI::METHOD_GET, [])
            ->willReturn(['header' => '', 'body' => '[{"id":1},{"id":2}]']);

        $adapter = new ApiSourceAdapter($api, ['path' => '/users']);
        $rows = $adapter->select(null, ['id' => 2]);

        self::assertCount(1, $rows);
        self::assertSame(2, $rows[0]['id']);
    }

    public function testPostReadMethod(): void {
        $api = $this->mockApi();
        $api->expects($this->once())
            ->method('request')
            ->with($this->anything(), JsonAPI::METHOD_POST, $this->anything())
            ->willReturn(['header' => '', 'body' => '[]']);

        $adapter = new ApiSourceAdapter($api, [
            'path' => '/users',
            'readMethod' => JsonAPI::METHOD_POST,
        ]);
        $adapter->select();
    }

    public function testListPath(): void {
        $api = $this->mockApi();
        $api->expects($this->once())
            ->method('request')
            ->willReturn(['header' => '', 'body' => '{"data":{"items":[{"id":9}]}}']);

        $adapter = new ApiSourceAdapter($api, [
            'path' => '/users',
            'listPath' => 'data/items',
        ]);
        $rows = $adapter->select();

        self::assertCount(1, $rows);
        self::assertSame(9, $rows[0]['id']);
    }

    public function testWriteDisabledDoesNotRequest(): void {
        $api = $this->mockApi();
        $api->expects($this->never())->method('request');

        $adapter = new ApiSourceAdapter($api, ['path' => '/users']);
        self::assertFalse($adapter->canWrite());
        self::assertFalse($adapter->insert(['id' => 1]));
        self::assertSame(0, $adapter->update(['n' => 'x'], ['id' => 1]));
        self::assertSame(0, $adapter->delete(['id' => 1]));
    }

    public function testMissingPathSetsLastErrorAndEmptyReads(): void {
        $api = $this->mockApi();
        $api->expects($this->never())->method('request');

        $adapter = new ApiSourceAdapter($api, []);
        self::assertSame([], $adapter->select());
        self::assertNotSame('', $adapter->lastError);
        self::assertNull($adapter->get());
        self::assertFalse($adapter->has());
        self::assertSame(0, $adapter->count());
    }

    public function testEmptyJsonObjectReturnsOneEmptyRow(): void {
        $api = $this->mockApi();
        $api->expects($this->once())
            ->method('request')
            ->willReturn(['header' => '', 'body' => '{}']);

        $adapter = new ApiSourceAdapter($api, ['path' => '/users']);
        $rows = $adapter->select();

        self::assertCount(1, $rows);
        self::assertSame([], $rows[0]);
    }

    public function testEmptyJsonArrayReturnsZeroRows(): void {
        $api = $this->mockApi();
        $api->expects($this->once())
            ->method('request')
            ->willReturn(['header' => '', 'body' => '[]']);

        $adapter = new ApiSourceAdapter($api, ['path' => '/users']);
        self::assertSame([], $adapter->select());
    }

    public function testNestedObjectsBecomeAssociativeArrays(): void {
        $api = $this->mockApi();
        $api->expects($this->once())
            ->method('request')
            ->willReturn(['header' => '', 'body' => '[{"meta":{"k":"v"}}]']);

        $adapter = new ApiSourceAdapter($api, ['path' => '/users']);
        $rows = $adapter->select();

        self::assertIsArray($rows[0]['meta']);
        self::assertSame(['k' => 'v'], $rows[0]['meta']);
    }

    public function testSuccessfulEmptyListClearsLastError(): void {
        $api = $this->mockApi();
        $api->expects($this->exactly(2))
            ->method('request')
            ->willReturnOnConsecutiveCalls(
                ['header' => '', 'body' => '{not json'],
                ['header' => '', 'body' => '[]']
            );

        $adapter = new ApiSourceAdapter($api, ['path' => '/users']);
        self::assertSame([], $adapter->select());
        self::assertNotSame('', $adapter->lastError);
        self::assertSame([], $adapter->select());
        self::assertSame('', $adapter->lastError);
    }

    public function testEmptyListPathWrapsSingleObject(): void {
        $api = $this->mockApi();
        $api->expects($this->once())
            ->method('request')
            ->willReturn(['header' => '', 'body' => '{"id":4}']);

        $adapter = new ApiSourceAdapter($api, ['path' => '/users']);
        $rows = $adapter->select();

        self::assertSame([['id' => 4]], $rows);
    }

    public function testWriteEnabledUsesPostPutDelete(): void {
        $calls = [];
        $api = $this->mockApi();
        $api->expects($this->exactly(3))
            ->method('request')
            ->willReturnCallback(function (string $path, string $method, string|array $params) use (&$calls) {
                $calls[] = [$path, $method, $params];
                return ['header' => '', 'body' => '{}'];
            });

        $adapter = new ApiSourceAdapter($api, [
            'path' => '/users',
            'canWrite' => true,
        ]);
        self::assertTrue($adapter->canWrite());
        self::assertTrue($adapter->insert(['id' => 1]));
        self::assertSame(1, $adapter->update(['n' => 'b'], ['id' => 1]));
        self::assertSame(1, $adapter->delete(['id' => 1]));

        self::assertSame(['/users', JsonAPI::METHOD_POST, ['id' => 1]], $calls[0]);
        self::assertSame(['/users', JsonAPI::METHOD_PUT, ['n' => 'b']], $calls[1]);
        self::assertSame(['/users', JsonAPI::METHOD_DELETE, ['id' => 1]], $calls[2]);
    }

    /**
     * @return JsonAPI&MockObject
     */
    private function mockApi(): JsonAPI {
        return $this->getMockBuilder(JsonAPI::class)
            ->disableOriginalConstructor()
            ->getMock();
    }
}
