<?php
declare(strict_types=1);

use Paheon\MeowBase2\DataSource\Adapter\FileSourceAdapter;
use PHPUnit\Framework\TestCase;

final class FileSourceAdapterTest extends TestCase {

    public function testRoundTrip(): void {
        $path = $this->tempPath('json');
        try {
            $db = new FileSourceAdapter($path, FileSourceAdapter::JSON);
            self::assertSame([], $db->select());
            self::assertTrue($db->insert(['id' => 1, 'n' => 'a']));
            self::assertSame(1, $db->update(['n' => 'b'], ['id' => 1]));
            $again = new FileSourceAdapter($path, FileSourceAdapter::JSON);
            self::assertSame('b', $again->get(null, ['id' => 1])['n']);
            self::assertSame(1, $again->delete(['id' => 1]));
            self::assertSame([], (new FileSourceAdapter($path, FileSourceAdapter::JSON))->select());
        } finally {
            $this->unlinkIfExists($path);
        }
    }

    public function testCanWriteIsTrue(): void {
        $db = new FileSourceAdapter($this->tempPath('json'), FileSourceAdapter::JSON);
        self::assertTrue($db->canWrite());
    }

    public function testUnknownFormatSetsLastErrorAndEmpty(): void {
        $path = $this->tempPath('xml');
        $db = new FileSourceAdapter($path, 'xml');
        self::assertSame([], $db->select());
        self::assertStringContainsString('unknown format', $db->lastError);
        self::assertFalse($db->insert(['id' => 1]));
        self::assertStringContainsString('unknown format', $db->lastError);
    }

    public function testInvalidJsonSetsLastErrorAndEmpty(): void {
        $this->assertInvalidJsonYieldsEmpty('{not json');
    }

    public function testNonListOfObjectsSetsLastErrorAndEmpty(): void {
        $this->assertInvalidJsonYieldsEmpty('{"id":1}');
    }

    public function testListOfNonObjectsSetsLastErrorAndEmpty(): void {
        $this->assertInvalidJsonYieldsEmpty('[1,2,3]');
    }

    public function testListOfArrayRowsSetsLastErrorAndEmpty(): void {
        $this->assertInvalidJsonYieldsEmpty('[[1,2]]');
    }

    public function testEmptyObjectRowsLoadSuccessfully(): void {
        $path = $this->tempPath('json');
        file_put_contents($path, '[{}]');
        try {
            $db = new FileSourceAdapter($path, FileSourceAdapter::JSON);
            self::assertSame('', $db->lastError);
            self::assertSame([[]], $db->select());
        } finally {
            unlink($path);
        }
    }

    public function testNumericPropertyNamesLoadSuccessfully(): void {
        $path = $this->tempPath('json');
        file_put_contents($path, '[{"0":"a"}]');
        try {
            $db = new FileSourceAdapter($path, FileSourceAdapter::JSON);
            self::assertSame('', $db->lastError);
            self::assertSame([['0' => 'a']], $db->select());
        } finally {
            unlink($path);
        }
    }

    public function testEmptyObjectPropsRoundTrip(): void {
        $path = $this->tempPath('json');
        try {
            $db = new FileSourceAdapter($path, FileSourceAdapter::JSON);
            self::assertTrue($db->insert([]));
            self::assertSame('[{}]', file_get_contents($path));
            $again = new FileSourceAdapter($path, FileSourceAdapter::JSON);
            self::assertSame('', $again->lastError);
            self::assertSame([[]], $again->select());
        } finally {
            $this->unlinkIfExists($path);
        }
    }

    public function testNumericPropertyRowRoundTrip(): void {
        $path = $this->tempPath('json');
        try {
            $db = new FileSourceAdapter($path, FileSourceAdapter::JSON);
            self::assertTrue($db->insert(['0' => 'a']));
            self::assertSame('[{"0":"a"}]', file_get_contents($path));
            $again = new FileSourceAdapter($path, FileSourceAdapter::JSON);
            self::assertSame('', $again->lastError);
            self::assertSame([['0' => 'a']], $again->select());
        } finally {
            $this->unlinkIfExists($path);
        }
    }

    public function testWritesUnescapedUnicode(): void {
        $path = $this->tempPath('json');
        try {
            $db = new FileSourceAdapter($path, FileSourceAdapter::JSON);
            self::assertTrue($db->insert(['n' => '貓']));
            $raw = file_get_contents($path);
            self::assertIsString($raw);
            self::assertStringContainsString('貓', $raw);
            self::assertStringNotContainsString('\\u', $raw);
        } finally {
            $this->unlinkIfExists($path);
        }
    }

    private function tempPath(string $ext): string {
        return sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ds-file-' . uniqid('', true) . '.' . $ext;
    }

    private function unlinkIfExists(string $path): void {
        if (is_file($path)) {
            unlink($path);
        }
    }

    private function assertInvalidJsonYieldsEmpty(string $contents): void {
        $path = $this->tempPath('json');
        file_put_contents($path, $contents);
        try {
            $db = new FileSourceAdapter($path, FileSourceAdapter::JSON);
            self::assertSame([], $db->select());
            self::assertNotSame('', $db->lastError);
        } finally {
            unlink($path);
        }
    }
}
