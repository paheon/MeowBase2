<?php
/**
 * UserGroup.php - User-group records on CachedDB
 *
 * CRUD for groups that UserManager attaches to users. Permissions may also come
 * from groups via UserPerm.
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

class UserGroup {

    use UserCtrlTrait;

    protected CachedDBInterface $linkDb;

    protected array $userGroupFields = [
        'groupID' => 'group_id',
        'groupName' => 'group_name',
        'groupDesc' => 'group_desc',
    ];
    protected string $userGroupTable = 'users_groups';
    protected string $userGroupLinkTable = 'users_groups_link';
    protected array $userGroupLinkFields = [
        'userID' => 'user_id',
        'groupID' => 'group_id',
    ];

    protected DataSource $groups;
    protected DataSource $groupLinks;

    public function __construct(MeowBase $meow, CachedDBInterface $db, array $config = [], ?CachedDBInterface $linkDb = null) {
        $this->db = $db;
        $this->linkDb = $linkDb ?? $db;
        $this->denyWrite = array_merge($this->denyWrite, [
            'db', 'linkDb', 'userGroupFields', 'userGroupTable', 'userGroupLinkTable', 'userGroupLinkFields',
            'groups', 'groupLinks',
        ]);

        if (isset($config['userGroupTable'])) {
            $this->userGroupTable = (string)$config['userGroupTable'];
        }
        if (isset($config['userGroupFields']) && is_array($config['userGroupFields'])) {
            $this->userGroupFields = array_merge($this->userGroupFields, $config['userGroupFields']);
        }
        if (isset($config['userGroupLinkTable'])) {
            $this->userGroupLinkTable = (string)$config['userGroupLinkTable'];
        }
        if (isset($config['userGroupLinkFields']) && is_array($config['userGroupLinkFields'])) {
            $this->userGroupLinkFields = array_merge($this->userGroupLinkFields, $config['userGroupLinkFields']);
        }

        $this->groups = $this->makeCachedDbDataSource(
            $meow,
            $this->db,
            $this->userGroupTable,
            $this->schemaFromFieldMap($this->userGroupFields, ['groupID'])
        );
        $this->groupLinks = $this->makeCachedDbDataSource(
            $meow,
            $this->linkDb,
            $this->userGroupLinkTable,
            $this->schemaFromFieldMap($this->userGroupLinkFields, ['userID', 'groupID'])
        );
    }

    public function getUserGroupField(string $fieldName, ?string $default = null): string {
        return $this->userGroupFields[$fieldName] ?? ($default ?? $fieldName);
    }

    public function getUserGroupLinkField(string $fieldName, ?string $default = null): string {
        return $this->userGroupLinkFields[$fieldName] ?? ($default ?? $fieldName);
    }

    public function getUserGroupByID(int $userGroupID, bool $forceLoad = false, bool $checkExists = false): ?array {
        $this->lastError = '';

        if ($userGroupID < 0) {
            $this->lastError = 'User group ID is invalid';
            $this->throwException($this->lastError, 1);
            return null;
        }

        $result = $this->withCacheBypass($forceLoad, fn () => $this->groups->get(null, ['groupID' => $userGroupID]));
        if (!$result) {
            $this->lastError = 'User group ID not found';
            $this->throwException($this->lastError, 2);
            return null;
        }
        return $result;
    }

    public function getUserGroupByName(string $userGroupName, bool $forceLoad = false): ?array {
        $this->lastError = '';

        if ($userGroupName === '') {
            $this->lastError = 'Empty user group name';
            $this->throwException($this->lastError, 3);
            return null;
        }

        $result = $this->withCacheBypass($forceLoad, fn () => $this->groups->get(null, ['groupName' => $userGroupName]));
        if (!$result) {
            $this->lastError = 'User group name not found';
            $this->throwException($this->lastError, 4);
            return null;
        }
        return $result;
    }

    public function createUserGroup(string $userGroupName, array $fieldList = []): int {
        $this->lastError = '';

        if ($userGroupName === '') {
            $this->lastError = 'Empty user group name';
            $this->throwException($this->lastError, 3);
            return -3;
        }

        if ($this->getUserGroupByName($userGroupName, true)) {
            $this->lastError = 'User group name already exists';
            $this->throwException($this->lastError, 4);
            return -4;
        }

        $payload = array_merge($fieldList, ['groupName' => $userGroupName]);
        if ($this->groups->insert($payload) === false) {
            $this->lastError = 'Failed to create user group record';
            $this->appendDataSourceError($this->groups);
            $this->appendDbError();
            $this->throwException($this->lastError, 5);
            return -5;
        }

        $userGroupNameField = $this->getUserGroupField('groupName', 'group_name');
        $userGroupIDField = $this->getUserGroupField('groupID', 'group_id');
        $rec = $this->db->get($this->userGroupTable, null, '*', [$userGroupNameField => $userGroupName]);
        if (!$rec) {
            $this->lastError = 'Failed to get new user group record';
            $this->throwException($this->lastError, 6);
            return -6;
        }

        $userGroupID = $this->resolveRecordPrimaryKey($rec, $userGroupIDField);
        if ($userGroupID < 0) {
            $this->lastError = 'Failed to get new user group record';
            $this->throwException($this->lastError, 6);
            return -6;
        }

        if (!array_key_exists($userGroupIDField, $rec) || $rec[$userGroupIDField] === '' || $rec[$userGroupIDField] === null) {
            $this->syncPrimaryKeyAfterInsert($this->userGroupTable, $userGroupIDField, $userGroupID);
        }

        return $userGroupID;
    }

    public function updateUserGroup(array $fieldList, ?int $userGroupID = null): bool {
        $this->lastError = '';

        if ($fieldList === []) {
            return true;
        }

        if ($userGroupID === null) {
            $this->lastError = 'User group ID must be provided';
            $this->throwException($this->lastError, 7);
            return false;
        }

        if (!$this->getUserGroupByID($userGroupID, true, true)) {
            $this->lastError = 'User group not found';
            $this->throwException($this->lastError, 8);
            return false;
        }

        $n = $this->groups->update($fieldList, ['groupID' => $userGroupID]);
        if ($n === 0) {
            $this->lastError = 'Failed to update user group';
            $this->appendDataSourceError($this->groups);
            $this->appendDbError();
            $this->throwException($this->lastError, 9);
            return false;
        }

        return true;
    }

    public function delUserGroup(?int $userGroupID = null): bool {
        $this->lastError = '';

        if ($userGroupID === null) {
            $this->lastError = 'User group ID not provided';
            $this->throwException($this->lastError, 7);
            return false;
        }

        if (!$this->getUserGroupByID($userGroupID, true, true)) {
            $this->lastError = 'User group not found';
            $this->throwException($this->lastError, 8);
            return false;
        }

        $n = $this->groups->delete(['groupID' => $userGroupID]);
        if ($n === 0) {
            $this->lastError = 'Failed to delete user group';
            $this->appendDataSourceError($this->groups);
            $this->appendDbError();
            $this->throwException($this->lastError, 10);
            return false;
        }

        $this->groupLinks->delete(['groupID' => $userGroupID]);

        return true;
    }

    public function isUserInGroup(int $userID, int $userGroupID, bool $forceLoad = false): bool {
        $this->lastError = '';

        return (bool) $this->withCacheBypass(
            $forceLoad,
            fn () => $this->groupLinks->has(['userID' => $userID, 'groupID' => $userGroupID]),
            $this->linkDb
        );
    }

    public function getUsersInGroup(int $userGroupID, bool $forceLoad = false): ?array {
        $this->lastError = '';

        $linkRecords = $this->withCacheBypass(
            $forceLoad,
            fn () => $this->groupLinks->select(null, ['groupID' => $userGroupID]),
            $this->linkDb
        );
        if ($linkRecords === []) {
            return [];
        }
        $userIDs = [];
        foreach ($linkRecords as $record) {
            if (isset($record['userID'])) {
                $userIDs[] = (int) $record['userID'];
            }
        }
        return array_values(array_unique($userIDs));
    }

    public function getGroupsByUser(int $userID, bool $forceLoad = false): ?array {
        $this->lastError = '';

        $linkRecords = $this->withCacheBypass(
            $forceLoad,
            fn () => $this->groupLinks->select(['groupID'], ['userID' => $userID]),
            $this->linkDb
        );
        if ($linkRecords === []) {
            return [];
        }
        $groupIDs = [];
        foreach ($linkRecords as $record) {
            if (isset($record['groupID'])) {
                $groupIDs[] = (int) $record['groupID'];
            }
        }
        return array_values(array_unique($groupIDs));
    }

    public function addUserToGroup(int $userID, int $userGroupID): bool {
        $this->lastError = '';

        if ($this->isUserInGroup($userID, $userGroupID, true)) {
            return true;
        }

        if ($this->groupLinks->insert(['userID' => $userID, 'groupID' => $userGroupID]) === false) {
            $this->lastError = 'Failed to add user to group';
            $this->appendDataSourceError($this->groupLinks);
            $this->appendDbError();
            $this->throwException($this->lastError, 11);
            return false;
        }

        return true;
    }

    public function delUserFromGroup(int $userID, ?int $userGroupID = null): bool {
        $this->lastError = '';

        if ($userGroupID === null) {
            $this->lastError = 'User group ID must be provided';
            $this->throwException($this->lastError, 7);
            return false;
        }

        if (!$this->isUserInGroup($userID, $userGroupID, true)) {
            return true;
        }

        if ($this->groupLinks->delete(['userID' => $userID, 'groupID' => $userGroupID]) === 0) {
            $this->lastError = 'Failed to remove user from group';
            $this->appendDataSourceError($this->groupLinks);
            $this->appendDbError();
            $this->throwException($this->lastError, 12);
            return false;
        }

        return true;
    }

}
