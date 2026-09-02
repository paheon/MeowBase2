<?php
declare(strict_types=1);

use Paheon\MeowBase2\DataSource\Adapter\JsonFileSourceAdapter;
use PHPUnit\Framework\TestCase;

final class JsonFileSourceAdapterTest extends TestCase {

    public function testRoundTrip(): void {
        $path = $this->tempJsonPath();
        try {
            $db = new JsonFileSourceAdapter($path);
            self::assertSame([], $db->select());
            self::assertTrue($db->insert(['id' => 1, 'n' => 'a']));
            self::assertSame(1, $db->update(['n' => 'b'], ['id' => 1]));
            $again = new JsonFileSourceAdapter($path);
            self::assertSame('b', $again->get(null, ['id' => 1])['n']);
            self::assertSame(1, $again->delete(['id' => 1]));
            self::assertSame([], (new JsonFileSourceAdapter($path))->select());
        } finally {
            if (is_file($path)) {
                unlink($path);
            }
        }
    }

    public function testCanWriteIsTrue(): void {
        $db = new JsonFileSourceAdapter($this->tempJsonPath());
        self::assertTrue($db->canWrite());
    }

    public function testInvalidJsonSetsLastErrorAndEmpty(): void {
        $this->assertInvalidPayloadYieldsEmpty('{not json');
    }

    public function testNonListOfObjectsSetsLastErrorAndEmpty(): void {
        $this->assertInvalidPayloadYieldsEmpty('{"id":1}');
    }

    public function testListOfNonObjectsSetsLastErrorAndEmpty(): void {
        $this->assertInvalidPayloadYieldsEmpty('[1,2,3]');
    }

    public function testListOfArrayRowsSetsLastErrorAndEmpty(): void {
        $this->assertInvalidPayloadYieldsEmpty('[[1,2]]');
    }

    public function testEmptyObjectRowsLoadSuccessfully(): void {
        $path = $this->tempJsonPath();
        file_put_contents($path, '[{}]');
        try {
            $db = new JsonFileSourceAdapter($path);
            self::assertSame('', $db->lastError);
            self::assertSame([[]], $db->select());
        } finally {
            unlink($path);
        }
    }

    public function testNumericPropertyNamesLoadSuccessfully(): void {
        $path = $this->tempJsonPath();
        file_put_contents($path, '[{"0":"a"}]');
        try {
            $db = new JsonFileSourceAdapter($path);
            self::assertSame('', $db->lastError);
            self::assertSame([['0' => 'a']], $db->select());
        } finally {
            unlink($path);
        }
    }

    public function testEmptyObjectRowRoundTrip(): void {
        $path = $this->tempJsonPath();
        try {
            $db = new JsonFileSourceAdapter($path);
            self::assertTrue($db->insert([]));
            self::assertSame('[{}]', file_get_contents($path));
            $again = new JsonFileSourceAdapter($path);
            self::assertSame('', $again->lastError);
            self::assertSame([[]], $again->select());
        } finally {
            if (is_file($path)) {
                unlink($path);
            }
        }
    }

    public function testNumericPropertyRowRoundTrip(): void {
        $path = $this->tempJsonPath();
        try {
            $db = new JsonFileSourceAdapter($path);
            self::assertTrue($db->insert(['0' => 'a']));
            self::assertSame('[{"0":"a"}]', file_get_contents($path));
            $again = new JsonFileSourceAdapter($path);
            self::assertSame('', $again->lastError);
            self::assertSame([['0' => 'a']], $again->select());
        } finally {
            if (is_file($path)) {
                unlink($path);
            }
        }
    }

    public function testWritesUnescapedUnicode(): void {
        $path = $this->tempJsonPath();
        try {
            $db = new JsonFileSourceAdapter($path);
            self::assertTrue($db->insert(['n' => '貓']));
            $raw = file_get_contents($path);
            self::assertIsString($raw);
            self::assertStringContainsString('貓', $raw);
            self::assertStringNotContainsString('\\u', $raw);
        } finally {
            if (is_file($path)) {
                unlink($path);
            }
        }
    }

    private function tempJsonPath(): string {
        return sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ds-json-' . uniqid('', true) . '.json';
    }

    private function assertInvalidPayloadYieldsEmpty(string $contents): void {
        $path = $this->tempJsonPath();
        file_put_contents($path, $contents);
        try {
            $db = new JsonFileSourceAdapter($path);
            self::assertSame([], $db->select());
            self::assertNotSame('', $db->lastError);
        } finally {
            unlink($path);
        }
    }
}
