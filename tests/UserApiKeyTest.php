<?php
/**
 * UserApiKeyTest.php - PHPUnit tests for API key issue, verify, and revoke
 *
 * Issues a prefix-plus-hash token through UserManager, then checks verify,
 * expiry, and revoke against an in-memory userApiKey DataSource.
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2
 */
declare(strict_types=1);

use Paheon\MeowBase2\Config;
use Paheon\MeowBase2\Container;
use Paheon\MeowBase2\DataSource\Adapter\ArraySourceAdapter;
use Paheon\MeowBase2\DataSource\DataSource;
use Paheon\MeowBase2\MeowBase;
use Paheon\MeowBase2\UserCtrl\User;
use Paheon\MeowBase2\UserCtrl\UserApiKey;
use Paheon\MeowBase2\UserCtrl\UserManager;
use PHPUnit\Framework\TestCase;

final class UserApiKeyTest extends TestCase {

    public function testIssueStoresHashAndVerifyAcceptsTheToken(): void {
        $meow = $this->meow();
        $keys = $this->apiKeys($meow);
        $manager = $this->manager($meow, $keys);
        $token = $manager->issueApiKey(4, 'ci');
        self::assertStringStartsWith('mbk_', $token);
        self::assertMatchesRegularExpression('/^mbk_[0-9a-f]{8}_[0-9a-f]{64}$/', $token);
        self::assertSame(4, $keys->verify($token));
        $row = $keys->findByPrefix($this->prefixOf($token));
        self::assertIsArray($row);
        self::assertNotSame($token, $row['keyHash']);
        self::assertTrue(password_verify(hash('sha256', $token), (string) $row['keyHash']));
    }

    public function testWrongExpiredAndRevokedKeysFail(): void {
        $meow = $this->meow();
        $now = 0;
        $keys = $this->apiKeys($meow, static function () use (&$now): int {
            return $now;
        });

        self::assertNull($keys->verify('mbk_badtoken_0123456789abcdef0123456789abcdef'));
        self::assertFalse($keys->revoke('not-a-token'));

        $expiring = $this->manager($meow, $keys, [
            'auth' => ['apiKey' => ['ttl' => 1, 'prefixLength' => 8]],
        ]);
        $expiredToken = $expiring->issueApiKey(4, 'soon');
        $expiredRow = $keys->findByPrefix($this->prefixOf($expiredToken));
        self::assertIsArray($expiredRow);
        self::assertSame(1, (int) $expiredRow['expires']);
        $now = 10;
        self::assertNull($keys->verify($expiredToken));

        $now = 0;
        $lasting = $this->manager($meow, $keys, [
            'auth' => ['apiKey' => ['ttl' => 0, 'prefixLength' => 8]],
        ]);
        $token = $lasting->issueApiKey(4, 'ci');
        $prefix = $this->prefixOf($token);
        $samePrefix = 'mbk_' . $prefix . '_' . str_repeat('ab', 32);
        self::assertNull($keys->verify($samePrefix));
        self::assertFalse($lasting->revokeApiKey($samePrefix));
        $stillActive = $keys->findByPrefix($prefix);
        self::assertIsArray($stillActive);
        self::assertSame(0, (int) $stillActive['revoked']);
        self::assertSame(4, $keys->verify($token));
        self::assertTrue($lasting->revokeApiKey($token));
        self::assertNull($keys->verify($token));
    }

    public function testIssueAndRevokeWithoutStoreThrow(): void {
        $meow = $this->meow();
        $manager = new UserManager(
            $meow,
            new User($meow, new DataSource($meow, new ArraySourceAdapter([])))
        );

        try {
            $manager->issueApiKey(4, 'ci');
            self::fail('issueApiKey should throw when no API key store is configured');
        } catch (InvalidArgumentException $e) {
            self::assertSame(UserManager::ERR_API_KEY, $e->getCode());
        }

        try {
            $manager->revokeApiKey('mbk_abcd1234_00');
            self::fail('revokeApiKey should throw when no API key store is configured');
        } catch (InvalidArgumentException $e) {
            self::assertSame(UserManager::ERR_API_KEY, $e->getCode());
        }
    }

    private function meow(): MeowBase {
        $container = new Container();
        return new MeowBase($container, $container->get(Config::class), ['checkUpdate' => true], false);
    }

    private function apiKeys(MeowBase $meow, ?callable $now = null): UserApiKey {
        $source = new DataSource($meow, new ArraySourceAdapter([]), $this->apiKeySchema());
        return new UserApiKey($meow, $source, [], 'system', $now);
    }

    /**
     * @param array<string, mixed> $localConfig
     */
    private function manager(MeowBase $meow, UserApiKey $keys, array $localConfig = []): UserManager {
        $user = new User($meow, new DataSource($meow, new ArraySourceAdapter([])));
        return new UserManager($meow, $user, null, null, null, $localConfig, 'system', $keys);
    }

    private function prefixOf(string $token): string {
        $parts = explode('_', $token, 3);
        return $parts[1] ?? '';
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function apiKeySchema(): array {
        return [
            'keyID'   => ['source' => 'key_id', 'type' => 'int', 'readonly' => true],
            'userID'  => ['source' => 'user_id', 'type' => 'int'],
            'name'    => ['type' => 'string'],
            'prefix'  => ['type' => 'string'],
            'keyHash' => ['source' => 'key_hash', 'type' => 'string'],
            'expires' => ['type' => 'int'],
            'revoked' => ['type' => 'int'],
            'created' => ['type' => 'int'],
        ];
    }

}
