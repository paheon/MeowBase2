<?php
/**
 * User.php - User records on CachedDB
 *
 * CRUD and field mapping for the User table (SQL or CSV via CachedDBInterface).
 * Used by UserManager for login identity. Uses UserCtrlTrait for DB error
 * propagation.
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 2.0.0
 * @license MIT
 * @package Paheon\MeowBase2\UserCtrl
 */
namespace Paheon\MeowBase2\UserCtrl;

use Paheon\MeowBase2\CachedDB\CachedDBInterface;
use Paheon\MeowBase2\DataSource\DataSource;
use Paheon\MeowBase2\MeowBase;

class User {

    use UserCtrlTrait;

    public const USER_STATUS_ACTIVE   = 0;
    public const USER_STATUS_LOGIN    = 1;
    public const USER_STATUS_LOGOUT   = 2;
    public const USER_STATUS_EXPIRED  = 3;
    public const USER_STATUS_DISABLED = 4;
    public const USER_STATUS_DELETED  = 5;

    protected string $userTable = 'users';
    protected array $userFields = [
        'userID' => 'user_id',
        'userName' => 'user_name',
        'loginName' => 'login_name',
        'password' => 'password',
        'email' => 'email',
        'status' => 'status',
        'loginTime' => 'login_time',
        'logoutTime' => 'logout_time',
        'lastActive' => 'last_active',
        'sessionID' => 'session_id',
    ];

    protected DataSource $users;

    public function __construct(MeowBase $meow, CachedDBInterface $db, array $config = []) {
        $this->db = $db;
        $this->denyWrite = array_merge($this->denyWrite, ['db', 'userTable', 'userFields', 'users']);

        if (isset($config['userTable'])) {
            $this->userTable = (string)$config['userTable'];
        }
        if (isset($config['userFields']) && is_array($config['userFields'])) {
            $this->userFields = array_merge($this->userFields, $config['userFields']);
        }

        $this->users = $this->makeCachedDbDataSource(
            $meow,
            $db,
            $this->userTable,
            $this->schemaFromFieldMap(
                $this->userFields,
                ['userID', 'status'],
                ['loginTime', 'logoutTime', 'lastActive']
            )
        );
    }

    public function getUserField(string $fieldName, ?string $default = null): string {
        return $this->userFields[$fieldName] ?? ($default ?? $fieldName);
    }

    public function reset(): void {
        // Records are managed by UserManager.
    }

    protected function normUserRec(array $record, bool $load = true): array {
        $newRecord = [];
        $intFields = ['userID', 'status'];
        $dateFields = ['loginTime', 'logoutTime', 'lastActive'];

        if ($load) {
            foreach ($record as $fieldName => $value) {
                $key = array_search($fieldName, $this->userFields, true);
                if ($key !== false) {
                    if (in_array($key, $intFields, true)) {
                        $newRecord[$key] = ($value === '' || $value === null)
                            ? (int)($record['csvRowID'] ?? 0)
                            : (int)$value;
                    } elseif (in_array($key, $dateFields, true)) {
                        $newRecord[$key] = ($value === '0000-00-00 00:00:00' || $value === '' || $value === null)
                            ? 0
                            : (int)strtotime((string)$value);
                    } else {
                        $newRecord[$key] = $value;
                    }
                } else {
                    $newRecord[$fieldName] = $value;
                }
            }
            if (!isset($newRecord['userID']) && isset($record['csvRowID'])) {
                $newRecord['userID'] = (int)$record['csvRowID'];
            }
        } else {
            foreach ($record as $fieldName => $value) {
                if (isset($this->userFields[$fieldName])) {
                    if (in_array($fieldName, $dateFields, true)) {
                        $newRecord[$this->userFields[$fieldName]] = empty($value)
                            ? '0000-00-00 00:00:00'
                            : date('Y-m-d H:i:s', (int)$value);
                    } else {
                        $newRecord[$this->userFields[$fieldName]] = $value;
                    }
                } else {
                    $newRecord[$fieldName] = $value;
                }
            }
        }

        return $newRecord;
    }

    public function getUserByID(int $userID, bool $forceLoad = false, bool $checkExists = false): ?array {
        $this->lastError = '';

        if ($userID < 0) {
            $this->lastError = 'User ID is invalid';
            $this->throwException($this->lastError, 1);
            return null;
        }

        $userIDField = $this->getUserField('userID', 'user_id');
        $result = $this->withCacheBypass($forceLoad, fn () => $this->db->get(
            $this->userTable,
            null,
            '*',
            [$userIDField => $userID]
        ));

        if (!$result) {
            $this->lastError = 'User ID not found';
            $this->throwException($this->lastError, 2);
            return null;
        }
        $result = is_array($result) ? $result : []; // If result is not an array, return an empty array

        return $this->normUserRec($result);
    }

    public function getMultiUserByID(array $userID = [], bool $forceLoad = false): ?array {
        $this->lastError = '';

        $userIDField = $this->getUserField('userID', 'user_id');
        $criteria = $userID === [] ? null : [$userIDField => $userID];
        $userRecList = [];
        $self = $this;

        $rows = $this->withCacheBypass($forceLoad, fn () => $this->db->select(
            $this->userTable,
            null,
            '*',
            $criteria,
            static function (array $data) use (&$userRecList, $self): array {
                $userRecList[] = $self->normUserRec($data);
                return $data;
            }
        ));

        if ($rows === null || $userRecList === []) {
            $this->lastError = 'User ID not found';
            $this->throwException($this->lastError, 2);
            return [];
        }

        return $userRecList;
    }

    public function getUserByLoginName(string $loginName, bool $forceLoad = false): ?array {
        $this->lastError = '';

        if ($loginName === '') {
            $this->lastError = 'Empty login name';
            $this->throwException($this->lastError, 3);
            return null;
        }

        $loginNameField = $this->getUserField('loginName', 'login_name');
        $result = $this->withCacheBypass($forceLoad, fn () => $this->db->get(
            $this->userTable,
            null,
            '*',
            [$loginNameField => $loginName]
        ));

        if (!$result) {
            $this->lastError = 'Login name not found';
            $this->throwException($this->lastError, 4);
            return null;
        }

        $result = is_array($result) ? $result : []; // If result is not an array, return an empty array`

        return $this->normUserRec($result);
    }

    public function createUser(string $loginName, string $passwordHash, array $fieldList = []): int {
        $this->lastError = '';

        if ($loginName === '') {
            $this->lastError = 'Empty login name';
            $this->throwException($this->lastError, 3);
            return -3;
        }

        $loginNameField = $this->getUserField('loginName', 'login_name');
        if ($this->db->has($this->userTable, null, [$loginNameField => $loginName])) {
            $this->lastError = 'Login name already exists';
            $this->throwException($this->lastError, 4);
            return -4;
        }

        $passwordField = $this->getUserField('password');
        $userIDField = $this->getUserField('userID', 'user_id');

        $newUser = [
            $loginNameField => $loginName,
            $passwordField => $passwordHash,
        ];
        $recordList = [];
        foreach ($fieldList as $key => $value) {
            $recordList[$this->getUserField((string)$key)] = $value;
        }
        $newUserRec = $this->normUserRec(array_merge($recordList, $newUser), false);

        $rowInsert = 0;
        $this->db->insert($this->userTable, $newUserRec, null, $rowInsert);
        if ($rowInsert === 0) {
            $this->lastError = 'Failed to create user record';
            $this->appendDbError();
            $this->throwException($this->lastError, 5);
            return -5;
        }

        $userIDField = $this->getUserField('userID', 'user_id');
        $rec = $this->db->get($this->userTable, null, '*', [$loginNameField => $loginName]);
        if (!$rec) {
            $this->lastError = 'Failed to get new user record';
            $this->throwException($this->lastError, 6);
            return -6;
        }

        $userID = $this->resolveRecordPrimaryKey($rec, $userIDField);
        if ($userID < 0) {
            $this->lastError = 'Failed to get new user record';
            $this->throwException($this->lastError, 6);
            return -6;
        }

        if (!array_key_exists($userIDField, $rec) || $rec[$userIDField] === '' || $rec[$userIDField] === null) {
            $this->syncPrimaryKeyAfterInsert($this->userTable, $userIDField, $userID);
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
            $this->throwException($this->lastError, 8);
            return false;
        }

        if (!$this->getUserByID($userID, true, true)) {
            return false;
        }

        $userIDField = $this->getUserField('userID', 'user_id');
        $updateRec = $this->normUserRec($fieldList, false);

        $rowUpdate = 0;
        $this->db->update($this->userTable, $updateRec, [$userIDField => $userID], $rowUpdate);
        if ($rowUpdate === 0) {
            $this->lastError = 'Failed to update user record';
            $this->appendDbError();
            $this->throwException($this->lastError, 7);
            return false;
        }

        return true;
    }

    public function delUser(?int $userID = null): bool {
        $this->lastError = '';

        if ($userID === null) {
            $this->lastError = 'User ID must be provided';
            $this->throwException($this->lastError, 8);
            return false;
        }

        if (!$this->getUserByID($userID, true, true)) {
            return false;
        }

        $userIDField = $this->getUserField('userID', 'user_id');
        $rowDelete = 0;
        $this->db->delete($this->userTable, [$userIDField => $userID], $rowDelete);
        if ($rowDelete === 0) {
            $this->lastError = 'Failed to delete user record';
            $this->appendDbError();
            $this->throwException($this->lastError, 9);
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
            $this->throwException($this->lastError, 8);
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
