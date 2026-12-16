<?php
/**
 * User.php - User records via DataSource
 *
 * CRUD and field mapping for the User resource. Callers configure a DataSource
 * (adapter + optional schema) first, then construct User and pass it to
 * UserManager. Uses UserCtrlTrait for date transforms and CachedDB helpers.
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 2.0.0
 * @license MIT
 * @package Paheon\MeowBase2\UserCtrl
 */
namespace Paheon\MeowBase2\UserCtrl;

use Paheon\MeowBase2\DataSource\DataSource;
use Paheon\MeowBase2\MeowBase;

class User {

    use UserCtrlTrait;

    public const ERR_INVALID_ID = 1;
    public const ERR_NOT_FOUND = 2;
    public const ERR_EMPTY_LOGIN = 3;
    public const ERR_LOGIN_NAME = 4;
    public const ERR_CREATE = 5;
    public const ERR_RELOAD = 6;
    public const ERR_UPDATE = 7;
    public const ERR_ID_REQUIRED = 8;
    public const ERR_DELETE = 9;

    public const USER_STATUS_ACTIVE   = 0;
    public const USER_STATUS_LOGIN    = 1;
    public const USER_STATUS_LOGOUT   = 2;
    public const USER_STATUS_EXPIRED  = 3;
    public const USER_STATUS_DISABLED = 4;
    public const USER_STATUS_DELETED  = 5;

    private const DATE_FIELDS = ['loginTime', 'logoutTime', 'lastActive'];

    protected string $configName = '';
    protected array $userConfig = [];
    protected array $schema = [
        'userID'     => ['source' => 'user_id', 'type' => 'int', 'readonly' => true],
        'userName'   => ['source' => 'user_name', 'type' => 'string'],
        'loginName'  => ['source' => 'login_name', 'type' => 'string', 'required' => true],
        'password'   => ['type' => 'string', 'required' => true],
        'email'      => ['type' => 'string'],
        'status'     => ['type' => 'int'],
        'loginTime'  => ['source' => 'login_time'],
        'logoutTime' => ['source' => 'logout_time'],
        'lastActive' => ['source' => 'last_active'],
        'sessionID'  => ['source' => 'session_id', 'type' => 'string'],
    ];

    protected DataSource $users;

    /**
     * @param array<string, mixed> $localConfig overrides for UserCtrl.{configName}.user
     */
    public function __construct(MeowBase $meow, DataSource $dataSource, array $localConfig = [], string $configName = 'system') {
        $this->denyWrite = array_merge($this->denyWrite, [ 'meow', 'users', 'configName', 'schema']);
        $this->configName = $configName;

        $ctrlAll = $meow->config->data['UserCtrl'] ?? [];
        $ctrlConfig = is_array($ctrlAll[$configName] ?? null) ? $ctrlAll[$configName] : [];
        $this->userConfig = $this->userCtrlSection(is_array($ctrlConfig) ? $ctrlConfig : [], 'user');
        $this->users = $this->bindDataSource(
            $dataSource,
            $this->userConfig,
            $localConfig,
            $this->schema,
            self::DATE_FIELDS
        );
        $this->schema = $this->users->schema;
    }

    public function getUserField(string $fieldName, ?string $default = null): string {
        return $this->sourceField($this->users, $fieldName, $default ?? $fieldName);
    }

    public function reset(): void {
        // Records are managed by UserManager.
    }

    public function getUserByID(int $userID, bool $forceLoad = false, bool $checkExists = false): ?array {
        $this->lastError = '';

        if ($userID < 0) {
            $this->lastError = 'User ID is invalid';
            $this->throwException($this->lastError, self::ERR_INVALID_ID);
            return null;
        }

        $result = $this->withCacheBypass($forceLoad, fn () => $this->users->get(null, ['userID' => $userID]), $this->users);
        if (!$result) {
            $this->lastError = 'User ID not found';
            $this->throwException($this->lastError, self::ERR_NOT_FOUND);
            return null;
        }
        return $result;
    }

    public function getMultiUserByID(array $userID = [], bool $forceLoad = false): ?array {
        $this->lastError = '';

        $where = $userID === [] ? null : ['userID' => $userID];
        $rows = $this->withCacheBypass($forceLoad, fn () => $this->users->select(null, $where), $this->users);
        if ($rows === []) {
            $this->lastError = 'User ID not found';
            $this->throwException($this->lastError, self::ERR_NOT_FOUND);
            return [];
        }
        return $rows;
    }

    public function getUserByLoginName(string $loginName, bool $forceLoad = false): ?array {
        $this->lastError = '';

        if ($loginName === '') {
            $this->lastError = 'Empty login name';
            $this->throwException($this->lastError, self::ERR_EMPTY_LOGIN);
            return null;
        }

        $result = $this->withCacheBypass($forceLoad, fn () => $this->users->get(null, ['loginName' => $loginName]), $this->users);
        if (!$result) {
            $this->lastError = 'Login name not found';
            $this->throwException($this->lastError, self::ERR_LOGIN_NAME);
            return null;
        }
        return $result;
    }

    public function createUser(string $loginName, string $passwordHash, array $fieldList = []): int {
        $this->lastError = '';

        if ($loginName === '') {
            $this->lastError = 'Empty login name';
            $this->throwException($this->lastError, self::ERR_EMPTY_LOGIN);
            return -3;
        }

        if ($this->users->has(['loginName' => $loginName])) {
            $this->lastError = 'Login name already exists';
            $this->throwException($this->lastError, self::ERR_LOGIN_NAME);
            return -4;
        }

        $payload = array_merge($fieldList, [
            'loginName' => $loginName,
            'password' => $passwordHash,
        ]);
        $payload = $this->applyOutboundDates($payload, self::DATE_FIELDS);
        if ($this->users->insert($payload) === false) {
            $this->lastError = 'Failed to create user record';
            $this->appendDataSourceError($this->users);
            $this->appendDbError($this->users);
            $this->throwException($this->lastError, self::ERR_CREATE);
            return -5;
        }

        $rec = $this->recordAfterInsert($this->users, ['loginName' => $loginName], 'userID');
        $userID = (int)($rec['userID'] ?? -1);
        if ($userID < 0) {
            $this->lastError = 'Failed to get new user record';
            $this->throwException($this->lastError, self::ERR_RELOAD);
            return -6;
        }
        return $userID;
    }

    public function updateUser(array $fieldList, ?int $userID = null): bool {
        $this->lastError = '';

        if ($fieldList === []) {
            return true;
        }

        if ($userID === null) {
            $this->lastError = 'User ID must be provided';
            $this->throwException($this->lastError, self::ERR_ID_REQUIRED);
            return false;
        }

        if (!$this->getUserByID($userID, true, true)) {
            return false;
        }

        $payload = $this->applyOutboundDates($fieldList, self::DATE_FIELDS);
        $n = $this->users->update($payload, ['userID' => $userID]);
        if ($n === 0) {
            $this->lastError = 'Failed to update user record';
            $this->appendDataSourceError($this->users);
            $this->appendDbError($this->users);
            $this->throwException($this->lastError, self::ERR_UPDATE);
            return false;
        }
        return true;
    }

    public function delUser(?int $userID = null): bool {
        $this->lastError = '';

        if ($userID === null) {
            $this->lastError = 'User ID must be provided';
            $this->throwException($this->lastError, self::ERR_ID_REQUIRED);
            return false;
        }

        if (!$this->getUserByID($userID, true, true)) {
            return false;
        }

        $n = $this->users->delete(['userID' => $userID]);
        if ($n === 0) {
            $this->lastError = 'Failed to delete user record';
            $this->appendDataSourceError($this->users);
            $this->appendDbError($this->users);
            $this->throwException($this->lastError, self::ERR_DELETE);
            return false;
        }

        return true;
    }

    public function updatePassword(string $passwordHash, ?int $userID = null): bool {
        return $this->updateUser(['password' => $passwordHash], $userID);
    }

    public function updateUserStatus(
        bool $login,
        int $lastActiveTime,
        ?string $sessionID = null,
        ?int $loginTime = null,
        ?int $userID = null
    ): bool {
        $this->lastError = '';

        if ($userID === null) {
            $this->lastError = 'User ID must be provided';
            $this->throwException($this->lastError, self::ERR_ID_REQUIRED);
            return false;
        }

        if (!$this->getUserByID($userID, true, true)) {
            return false;
        }

        if ($login) {
            $updateRec = [
                'status' => self::USER_STATUS_LOGIN,
                'lastActive' => $lastActiveTime,
            ];
            if ($sessionID !== null) {
                $updateRec['sessionID'] = $sessionID;
            }
            if ($loginTime !== null) {
                $updateRec['loginTime'] = $loginTime;
            }
        } else {
            $updateRec = [
                'status' => self::USER_STATUS_LOGOUT,
                'logoutTime' => $lastActiveTime,
            ];
        }

        return $this->updateUser($updateRec, $userID);
    }

}
