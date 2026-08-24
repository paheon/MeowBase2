<?php
/**
 * MimeTest.php - PHPUnit tests for Mime
 *
 * Covers extension lookup, aliases, and finfo fallbacks against MimeData.
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2
 */
declare(strict_types=1);

use Paheon\MeowBase2\Tools\Mime;
use PHPUnit\Framework\TestCase;

final class MimeTest extends TestCase {

    private string $tempDir;

    protected function setUp(): void {
        $this->tempDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'meowbase-mime-test-' . uniqid('', true);
        mkdir($this->tempDir, 0777, true);
    }

    protected function tearDown(): void {
        if (is_dir($this->tempDir)) {
            array_map('unlink', glob($this->tempDir . DIRECTORY_SEPARATOR . '*') ?: []);
            @rmdir($this->tempDir);
        }
        parent::tearDown();
    }

    public function testDetectMimeInfoPathReturnsEmptyWhenFilesMissing(): void {
        self::assertSame('', Mime::detectMimeInfoPath('globs2-missing-' . uniqid()));
    }

    public function testExt2MimeUsesBuiltInMapWithoutSystemFiles(): void {
        $mime = new Mime('', '', '');

        self::assertSame('application/json', $mime->ext2Mime('json'));
        self::assertSame('image/png', $mime->ext2Mime('.PNG'));
        self::assertSame('application/epub+zip', $mime->ext2Mime('epub'));
        self::assertSame('application/vnd.android.package-archive', $mime->ext2Mime('apk'));
        self::assertSame('video/mp4', $mime->ext2Mime('mp4'));
    }

    public function testFile2MimeFromExistingFile(): void {
        $jsonFile = $this->tempDir . DIRECTORY_SEPARATOR . 'data.json';
        file_put_contents($jsonFile, '{"ok":true}');

        $mime = new Mime('', '', '');
        $result = $mime->file2Mime($jsonFile);

        self::assertIsString($result);
        self::assertStringContainsString('json', strtolower($result));
    }

    public function testFile2MimeFromExtensionWhenFileDoesNotExist(): void {
        $mime = new Mime('', '', '');

        self::assertSame('text/html', $mime->file2Mime('page.html'));
        self::assertSame('application/pdf', $mime->file2Mime('report.pdf'));
    }

    public function testMime2IconFallsBackWithoutGenericIconsFile(): void {
        $mime = new Mime('', '', '');

        self::assertSame('image-x-generic', $mime->mime2Icon('image/png'));
        self::assertSame('text-x-generic', $mime->mime2Icon('text/plain'));
    }

    public function testAlias2MimeUsesBuiltInMapWithoutAliasesFile(): void {
        $mime = new Mime('', '', '');

        self::assertSame('application/pdf', $mime->alias2Mime('application/acrobat'));
        self::assertSame('image/jpeg', $mime->alias2Mime('image/jpg'));
    }

    public function testAlias2MimeReturnsCanonicalTypeForKnownMime(): void {
        $mime = new Mime('', '', '');

        self::assertSame('text/plain', $mime->alias2Mime('text/plain'));
    }

    public function testMime2IconForApplicationType(): void {
        $mime = new Mime('', '', '');

        self::assertSame('x-office-document', $mime->mime2Icon('application/pdf'));
    }

    public function testAlias2MimeResolvesAudioAliasFromMimetypeIo(): void {
        $mime = new Mime('', '', '');

        self::assertSame('audio/aiff', $mime->alias2Mime('audio/x-aiff'));
    }

    public function testFile2MimePhpExtensionWhenFileMissing(): void {
        $mime = new Mime('', '', '');

        self::assertSame('application/x-httpd-php', $mime->file2Mime('missing-demo-index.php'));
    }

    public function testExt2MimeReturnsFalseForUnknownExtension(): void {
        $mime = new Mime('', '', '');

        self::assertFalse($mime->ext2Mime('not-a-real-extension-xyz'));
    }
}
