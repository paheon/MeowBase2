<?php
/**
 * PasswordTest.php - PHPUnit tests for Password
 *
 * Covers generation rules, validation, and hash/verify.
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2
 */
declare(strict_types=1);

use Paheon\MeowBase2\Tools\Password;
use PHPUnit\Framework\TestCase;

final class PasswordTest extends TestCase {

    public function testGenPasswordMeetsValidationRules(): void {
        $password = new Password([
            'minLength' => 10,
            'maxLength' => 16,
            'minUppercase' => 2,
            'minLowercase' => 2,
            'minNumber' => 2,
            'minSpecial' => 1,
        ]);

        $generated = $password->genPassword();

        self::assertGreaterThanOrEqual(10, strlen($generated));
        self::assertLessThanOrEqual(16, strlen($generated));
        self::assertTrue($password->validatePassword($generated));
    }

    public function testValidatePasswordRejectsWeakPassword(): void {
        $password = new Password([]);

        self::assertFalse($password->validatePassword('short'));
        self::assertFalse($password->validatePassword('alllowercase1!'));
    }

    public function testGetPasswordHashAndCheckPasswordRoundTrip(): void {
        $password = new Password([
            'salt' => 'unit-test-salt-value',
            'algorithm' => 'sha256',
        ]);

        $plain = 'MeowBase2#Demo';
        $hash = $password->getPasswordHash($plain);

        self::assertSame(64, strlen($hash));
        self::assertTrue($password->checkPassword($plain, $hash));
        self::assertFalse($password->checkPassword('wrong-password', $hash));
        self::assertFalse($password->checkPassword($plain, ''));
    }

    public function testGenSaltHonorsMinimumLength(): void {
        $password = new Password(['minLength' => 12]);

        $salt = $password->genSalt(16);

        self::assertSame(16, strlen($salt));
    }

    public function testSetAlgorithmFallsBackForInvalidAlgorithm(): void {
        $password = new Password([]);
        $password->setAlgorithm('not-a-real-hash-algo');

        $hash = $password->getPasswordHash('test');

        self::assertSame(64, strlen($hash));
    }
}
