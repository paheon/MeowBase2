<?php
/**
 * UserJwtTest.php - PHPUnit tests for JWT issue, verify, and revoke
 *
 * Issues an HS256 token, then checks signature, expiry, and revocation against
 * an in-memory userJwtRevoke DataSource.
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
use Paheon\MeowBase2\UserCtrl\UserJwt;
use Paheon\MeowBase2\UserCtrl\UserManager;
use PHPUnit\Framework\TestCase;

final class UserJwtTest extends TestCase {

    /** @var array<int, array{meow: MeowBase, source: DataSource, secret: string, ttl: int, issuer: string}> */
    private array $built = [];

    public function testRoundTripAndRejects(): void {
        $jwt = $this->jwt('test-secret-0123456789abcdef0123456789abcdef', 900, fn (): int => 1_700_000_000);
        $token = $jwt->issue(9);
        self::assertSame(9, $jwt->verify($token));
        self::assertNull($this->jwt('other-secret-0123456789abcdef0123456789abcdef', 900, fn (): int => 1_700_000_000)->verify($token));
        $expired = $this->jwt('test-secret-0123456789abcdef0123456789abcdef', 900, fn (): int => 1_700_000_000);
        $old = $expired->issue(9);
        $later = $this->jwtWithSameStore($expired, fn (): int => 1_700_000_000 + 901);
        self::assertNull($later->verify($old));
        self::assertTrue($jwt->revoke($token));
        self::assertNull($jwt->verify($token));
        self::assertFalse($jwt->revoke('not-a-token'));
    }

    public function testEmptySecretThrows(): void {
        try {
            $this->jwt('', 900, fn (): int => 1_700_000_000);
            self::fail('empty secret should throw');
        } catch (InvalidArgumentException $e) {
            self::assertSame(UserManager::ERR_JWT, $e->getCode());
        }
    }

    public function testShortSecretThrows(): void {
        try {
            $this->jwt(str_repeat('a', 31), 900, fn (): int => 1_700_000_000);
            self::fail('31-byte secret should throw');
        } catch (InvalidArgumentException $e) {
            self::assertSame(UserManager::ERR_JWT, $e->getCode());
        }
    }

    public function testIssueAndRevokeWithoutJwtThrow(): void {
        $meow = $this->meow();
        $manager = new UserManager(
            $meow,
            new User($meow, new DataSource($meow, new ArraySourceAdapter([])))
        );

        try {
            $manager->issueJwt(9);
            self::fail('issueJwt should throw when no JWT collaborator is configured');
        } catch (InvalidArgumentException $e) {
            self::assertSame(UserManager::ERR_JWT, $e->getCode());
        }

        try {
            $manager->revokeJwt('not-a-token');
            self::fail('revokeJwt should throw when no JWT collaborator is configured');
        } catch (InvalidArgumentException $e) {
            self::assertSame(UserManager::ERR_JWT, $e->getCode());
        }
    }

    private function meow(): MeowBase {
        $container = new Container();
        return new MeowBase($container, $container->get(Config::class), ['checkUpdate' => true], false);
    }

    private function jwt(string $secret, int $ttl, callable $now, string $issuer = 'meowbase'): UserJwt {
        $meow = $this->meow();
        $source = new DataSource($meow, new ArraySourceAdapter([]), $this->revokeSchema());
        $jwt = new UserJwt($meow, $source, $secret, $ttl, $issuer, $now);
        $this->built[spl_object_id($jwt)] = [
            'meow' => $meow,
            'source' => $source,
            'secret' => $secret,
            'ttl' => $ttl,
            'issuer' => $issuer,
        ];
        return $jwt;
    }

    private function jwtWithSameStore(UserJwt $jwt, callable $now): UserJwt {
        $built = $this->built[spl_object_id($jwt)];
        $next = new UserJwt(
            $built['meow'],
            $built['source'],
            $built['secret'],
            $built['ttl'],
            $built['issuer'],
            $now
        );
        $this->built[spl_object_id($next)] = $built;
        return $next;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function revokeSchema(): array {
        return [
            'jti'     => ['type' => 'string'],
            'userID'  => ['source' => 'user_id', 'type' => 'int'],
            'expires' => ['type' => 'int'],
        ];
    }

}
