<?php
/**
 * PHPToolsTest.php - PHPUnit tests for PHPTools
 *
 * Covers SAPI detection, disabled-function checks, and related environment helpers.
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2
 */
declare(strict_types=1);

use Paheon\MeowBase2\Tools\PHPTools;
use PHPUnit\Framework\TestCase;

final class PHPToolsTest extends TestCase {

    public function testChkDisabledFunctionForExistingFunction(): void {
        self::assertSame(0, PHPTools::chkDisabledFunction('strlen'));
    }

    public function testChkDisabledFunctionForMissingFunction(): void {
        self::assertSame(1, PHPTools::chkDisabledFunction('meowbase_missing_function_xyz'));
    }

    public function testValueTypeDescribesCommonValues(): void {
        self::assertSame('[bool] true', PHPTools::valueType(true));
        self::assertSame('[null]', PHPTools::valueType(null));
        self::assertSame('[string] "hello"', PHPTools::valueType('hello'));
        self::assertSame('[int] 42', PHPTools::valueType(42));
        self::assertStringContainsString('[array]', PHPTools::valueType(['a' => 1]));
    }

    public function testClassDumpIncludesClassName(): void {
        $dump = PHPTools::classDump(self::class);

        self::assertStringContainsString('Class: PHPToolsTest', $dump);
        self::assertStringContainsString('Methods:', $dump);
    }

    public function testIsCliMatchesCurrentSapi(): void {
        self::assertSame(php_sapi_name() === 'cli', PHPTools::isCLI());
    }

    public function testGetSessionInfoReturnsExpectedKeys(): void {
        $info = PHPTools::getSessionInfo();

        self::assertArrayHasKey('cli', $info);
        self::assertArrayHasKey('php_sapi', $info);
        self::assertArrayHasKey('session_status', $info);
        self::assertArrayHasKey('session_id', $info);
    }

    public function testStartCliSessionInCliEnvironment(): void {
        if (php_sapi_name() !== 'cli') {
            self::markTestSkipped('CLI session test requires CLI SAPI');
        }

        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }

        $sessionDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'meowbase-php-session-' . uniqid('', true);
        $sessionId = PHPTools::startCLISession(null, $sessionDir);

        try {
            if ($sessionId === false || $sessionId === '') {
                self::markTestSkipped('Could not start CLI session in this environment');
            }
            self::assertSame(PHP_SESSION_ACTIVE, session_status());
            self::assertSame('CLI_SESSION_ID', session_name());
        } finally {
            if (session_status() === PHP_SESSION_ACTIVE) {
                session_write_close();
            }
            if (is_dir($sessionDir)) {
                array_map('unlink', glob($sessionDir . DIRECTORY_SEPARATOR . '*') ?: []);
                @rmdir($sessionDir);
            }
        }
    }

    public function testCheckPwdHashCostReturnsReasonableBcryptCost(): void {
        $cost = (int) PHPTools::checkPwdHashCost(0.001);

        self::assertGreaterThanOrEqual(4, $cost);
        self::assertLessThanOrEqual(15, $cost);
    }
}
