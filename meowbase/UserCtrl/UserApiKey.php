<?php
/**
 * UserApiKey.php - API key issue, verify, and revoke via DataSource
 *
 * Stores an 8-character prefix and password_hash() of the SHA-256 digest of
 * the full token. Lookup is by prefix, then password_verify() of that digest.
 * Callers configure a DataSource first, then pass this object to UserManager.
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2\UserCtrl
 */
namespace Paheon\MeowBase2\UserCtrl;

use Paheon\MeowBase2\DataSource\DataSource;
use Paheon\MeowBase2\MeowBase;

class UserApiKey {

    use UserCtrlTrait;

    protected string $configName = '';
    protected array $schema = [
        'keyID'   => ['source' => 'key_id', 'type' => 'int', 'readonly' => true],
        'userID'  => ['source' => 'user_id', 'type' => 'int'],
        'name'    => ['type' => 'string'],
        'prefix'  => ['type' => 'string'],
        'keyHash' => ['source' => 'key_hash', 'type' => 'string'],
        'expires' => ['type' => 'int'],
        'revoked' => ['type' => 'int'],
        'created' => ['type' => 'int'],
    ];

    protected DataSource $keys;

    /** @var callable(): int */
    protected $now;

    /**
     * Binds the API key DataSource from UserCtrl config and local overrides.
     * Uses $now when provided, otherwise time(), for expiry and created timestamps.
     *
     * @param array<string, mixed> $localConfig overrides for UserCtrl.{configName}.userApiKey
     * @param callable(): int|null $now
     */
    public function __construct(
        MeowBase $meow,
        DataSource $dataSource,
        array $localConfig = [],
        string $configName = 'system',
        ?callable $now = null
    ) {
        $this->denyWrite = array_merge($this->denyWrite, ['meow', 'keys', 'configName', 'schema', 'now']);
        $this->configName = $configName;
        $this->now = $now ?? static fn (): int => time();

        $ctrlAll = $meow->config->data['UserCtrl'] ?? [];
        $ctrlConfig = is_array($ctrlAll[$configName] ?? null) ? $ctrlAll[$configName] : [];
        $this->keys = $this->bindDataSource(
            $dataSource,
            $this->userCtrlSection($ctrlConfig, 'userApiKey'),
            $localConfig,
            $this->schema
        );
        $this->schema = $this->keys->schema;
    }

    /**
     * Creates a token of the form mbk_ + prefix + _ + secret and stores the prefix plus password_hash of sha256 of the full token.
     * ttl of 0 means no expiry. Returns the plaintext token once; it is not stored.
     */
    public function issue(int $userID, string $name, int $ttl, int $prefixLength): string {
        $prefix = substr(bin2hex(random_bytes(16)), 0, $prefixLength);
        $secret = bin2hex(random_bytes(32));
        $token = 'mbk_' . $prefix . '_' . $secret;
        $now = (int) ($this->now)();
        $expires = $ttl > 0 ? $now + $ttl : 0;
        $this->keys->insert([
            'userID' => $userID,
            'name' => $name,
            'prefix' => $prefix,
            'keyHash' => password_hash(hash('sha256', $token), PASSWORD_DEFAULT),
            'expires' => $expires,
            'revoked' => 0,
            'created' => $now,
        ]);
        return $token;
    }

    /**
     * Looks up the key by prefix, then checks it is not revoked or expired and that password_verify matches sha256 of the full token.
     * Returns the owning user id, or null when the token is malformed, unknown, revoked, expired, or does not match.
     */
    public function verify(string $token): ?int {
        $prefix = $this->prefixFromToken($token);
        if ($prefix === null) {
            return null;
        }
        $row = $this->keys->get(null, ['prefix' => $prefix]);
        if (!is_array($row)) {
            return null;
        }
        if ((int) ($row['revoked'] ?? 1) !== 0) {
            return null;
        }
        $expires = (int) ($row['expires'] ?? 0);
        $now = (int) ($this->now)();
        if ($expires > 0 && $expires <= $now) {
            return null;
        }
        if (!password_verify(hash('sha256', $token), (string) ($row['keyHash'] ?? ''))) {
            return null;
        }
        return (int) $row['userID'];
    }

    /**
     * Marks the matching key revoked after confirming the prefix exists and the hashed token matches.
     * Returns true when the update affects at least one row; otherwise false.
     */
    public function revoke(string $token): bool {
        $prefix = $this->prefixFromToken($token);
        if ($prefix === null) {
            return false;
        }
        $row = $this->keys->get(null, ['prefix' => $prefix]);
        if (!is_array($row)) {
            return false;
        }
        if (!password_verify(hash('sha256', $token), (string) ($row['keyHash'] ?? ''))) {
            return false;
        }
        return $this->keys->update(['revoked' => 1], ['prefix' => $prefix]) > 0;
    }

    /**
     * Loads the stored API key row for a prefix, including the hash and status fields.
     * Returns null when no row matches. Does not verify a secret.
     */
    public function findByPrefix(string $prefix): ?array {
        $row = $this->keys->get(null, ['prefix' => $prefix]);
        return is_array($row) ? $row : null;
    }

    /**
     * Splits a token on '_' into three parts and returns the prefix when the first part is mbk.
     * Returns null when the token is not mbk_ + prefix + _ + secret.
     */
    private function prefixFromToken(string $token): ?string {
        $parts = explode('_', $token, 3);
        if (count($parts) !== 3 || $parts[0] !== 'mbk') {
            return null;
        }
        return $parts[1];
    }

}
