<?php
/**
 * UserJwt.php - HS256 JWT issue, verify, and revoke
 *
 * Issues tokens with iss, sub, iat, exp, and jti. Verification rejects a bad
 * signature, an expired token, or a jti stored in the revocation DataSource.
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2\UserCtrl
 */
namespace Paheon\MeowBase2\UserCtrl;

use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use InvalidArgumentException;
use Paheon\MeowBase2\DataSource\DataSource;
use Paheon\MeowBase2\MeowBase;

class UserJwt {

    use UserCtrlTrait;

    protected string $configName = 'system';
    protected array $schema = [
        'jti'     => ['type' => 'string'],
        'userID'  => ['source' => 'user_id', 'type' => 'int'],
        'expires' => ['type' => 'int'],
    ];

    protected DataSource $revocations;
    protected string $secret;
    protected int $ttl;
    protected string $issuer;

    /** @var callable(): int */
    protected $now;

    /**
     * @param callable(): int|null $now
     */
    public function __construct(
        MeowBase $meow,
        DataSource $revocations,
        string $secret,
        int $ttl = 900,
        string $issuer = 'meowbase',
        ?callable $now = null
    ) {
        if ($secret === '' || strlen($secret) < 32) {
            $message = $secret === '' ? 'JWT secret is empty' : 'JWT secret is shorter than 32 bytes';
            throw new InvalidArgumentException($message, UserManager::ERR_JWT);
        }

        $this->denyWrite = array_merge($this->denyWrite, [
            'meow', 'revocations', 'secret', 'ttl', 'issuer', 'now', 'configName', 'schema',
        ]);
        $this->secret = $secret;
        $this->ttl = $ttl;
        $this->issuer = $issuer;
        $this->now = $now ?? static fn (): int => time();

        $ctrlAll = $meow->config->data['UserCtrl'] ?? [];
        $ctrlConfig = is_array($ctrlAll[$this->configName] ?? null) ? $ctrlAll[$this->configName] : [];
        $this->revocations = $this->bindDataSource(
            $revocations,
            $this->userCtrlSection($ctrlConfig, 'userJwtRevoke'),
            [],
            $this->schema
        );
        $this->schema = $this->revocations->schema;
    }

    public function issue(int $userID): string {
        $now = (int) ($this->now)();
        $claims = [
            'iss' => $this->issuer,
            'sub' => (string) $userID,
            'iat' => $now,
            'exp' => $now + $this->ttl,
            'jti' => bin2hex(random_bytes(16)),
        ];
        return JWT::encode($claims, $this->secret, 'HS256');
    }

    public function verify(string $token): ?int {
        $claims = $this->decode($token);
        if ($claims === null) {
            return null;
        }
        $jti = (string) ($claims->jti ?? '');
        $sub = (string) ($claims->sub ?? '');
        if ($jti === '' || $sub === '' || !ctype_digit($sub)) {
            return null;
        }
        if ($this->revocations->get(null, ['jti' => $jti]) !== null) {
            return null;
        }
        return (int) $sub;
    }

    public function revoke(string $token): bool {
        $claims = $this->decode($token);
        if ($claims === null) {
            return false;
        }
        $jti = (string) ($claims->jti ?? '');
        if ($jti === '') {
            return false;
        }
        $sub = (string) ($claims->sub ?? '0');
        $this->revocations->insert([
            'jti' => $jti,
            'userID' => ctype_digit($sub) ? (int) $sub : 0,
            'expires' => (int) ($claims->exp ?? 0),
        ]);
        return true;
    }

    private function decode(string $token): ?object {
        $previous = JWT::$timestamp;
        JWT::$timestamp = (int) ($this->now)();
        try {
            return JWT::decode($token, new Key($this->secret, 'HS256'));
        } catch (\Throwable) {
            return null;
        } finally {
            JWT::$timestamp = $previous;
        }
    }

}
