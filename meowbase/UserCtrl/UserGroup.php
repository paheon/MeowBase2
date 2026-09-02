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

    protected function normUserGroupRec(array $record, bool $load = true): array {
        $newRecord = [];
        $intField = ['groupID'];

        if ($load) {
            foreach ($record as $fieldName => $value) {
                $key = array_search($fieldName, $this->userGroupFields, true);
                if ($key !== false) {
                    if (in_array($key, $intField, true)) {
                        $newRecord[$key] = ($value === '' || $value === null)
                            ? (int)($record['csvRowID'] ?? 0)
                            : (int)$value;
                    } else {
                        $newRecord[$key] = $value;
                    }
                } else {
                    $newRecord[$fieldName] = $value;
                }
            }
            if (!isset($newRecord['groupID']) && isset($record['csvRowID'])) {
                $newRecord['groupID'] = (int)$record['csvRowID'];
            }
        } else {
            foreach ($record as $fieldName => $value) {
                if (isset($this->userGroupFields[$fieldName])) {
                    $newRecord[$this->userGroupFields[$fieldName]] = $value;
                }
            }
        }

        return $newRecord;
    }

    protected function normUserGroupLinkRecord(array $record, bool $load = true): array {
        $newRecord = [];
        $intField = ['userID', 'groupID'];

        if ($load) {
            foreach ($record as $fieldName => $value) {
                $key = array_search($fieldName, $this->userGroupLinkFields, true);
                if ($key !== false) {
                    $newRecord[$key] = (int)$value;
                } else {
                    $newRecord[$fieldName] = $value;
                }
            }
        } else {
            foreach ($record as $fieldName => $value) {
                if (isset($this->userGroupLinkFields[$fieldName])) {
                    $newRecord[$this->userGroupLinkFields[$fieldName]] = $value;
                }
            }
        }

        return $newRecord;
    }

    public function getUserGroupByID(int $userGroupID, bool $forceLoad = false, bool $checkExists = false): ?array {
        $this->lastError = '';

        if ($userGroupID < 0) {
            $this->lastError = 'User group ID is invalid';
            $this->throwException($this->lastError, 1);
            return null;
        }

        $userGroupIDField = $this->getUserGroupField('groupID', 'group_id');
        $result = $this->withCacheBypass($forceLoad, fn () => $this->db->get(
            $this->userGroupTable,
            null,
            '*',
            [$userGroupIDField => $userGroupID]
        ));

        if (!$result) {
            $this->lastError = 'User group ID not found';
            $this->throwException($this->lastError, 2);
            return null;
        }

        $result = is_array($result) ? $result : []; // If result is not an array, return an empty array

        return $this->normUserGroupRec($result);
    }

    public function getUserGroupByName(string $userGroupName, bool $forceLoad = false): ?array {
        $this->lastError = '';

        if ($userGroupName === '') {
            $this->lastError = 'Empty user group name';
            $this->throwException($this->lastError, 3);
            return null;
        }

        $userGroupNameField = $this->getUserGroupField('groupName', 'group_name');
        $result = $this->withCacheBypass($forceLoad, fn () => $this->db->get(
            $this->userGroupTable,
            null,
            '*',
            [$userGroupNameField => $userGroupName]
        ));

        if (!$result) {
            $this->lastError = 'User group name not found';
            $this->throwException($this->lastError, 4);
            return null;
        }

        if (!is_array($result)) {
            $this->lastError = 'User group name not found';
            $this->throwException($this->lastError, 4);
            return null;
        }

        return $this->normUserGroupRec($result);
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

        $userGroupNameField = $this->getUserGroupField('groupName', 'group_name');
        $userGroupIDField = $this->getUserGroupField('groupID', 'group_id');

        $newUserGroup = [$userGroupNameField => $userGroupName];
        $recordList = [];
        foreach ($fieldList as $key => $value) {
            $recordList[$this->getUserGroupField((string)$key)] = $value;
        }
        $newUserGroupRec = array_merge($recordList, $newUserGroup);

        $rowInsert = 0;
        $this->db->insert($this->userGroupTable, $newUserGroupRec, null, $rowInsert);
        if ($rowInsert === 0) {
            $this->lastError = 'Failed to create user group record';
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

        $userGroupIDField = $this->getUserGroupField('groupID', 'group_id');
        $updateRec = $this->normUserGroupRec($fieldList, false);

        $rowUpdate = 0;
        $this->db->update($this->userGroupTable, $updateRec, [$userGroupIDField => $userGroupID], $rowUpdate);
        if ($rowUpdate === 0) {
            $this->lastError = 'Failed to update user group';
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

        $userGroupIDField = $this->getUserGroupField('groupID', 'group_id');
        $rowDelete = 0;
        $this->db->delete($this->userGroupTable, [$userGroupIDField => $userGroupID], $rowDelete);
        if ($rowDelete === 0) {
            $this->lastError = 'Failed to delete user group';
            $this->appendDbError();
            $this->throwException($this->lastError, 10);
            return false;
        }

        $userGroupIDFieldLink = $this->getUserGroupLinkField('groupID', 'group_id');
        $this->linkDb->delete($this->userGroupLinkTable, [$userGroupIDFieldLink => $userGroupID]);

        return true;
    }

    public function isUserInGroup(int $userID, int $userGroupID, bool $forceLoad = false): bool {
        $this->lastError = '';

        $userIDField = $this->getUserGroupLinkField('userID', 'user_id');
        $userGroupIDField = $this->getUserGroupLinkField('groupID', 'group_id');

        return (bool)$this->withCacheBypass($forceLoad, fn () => $this->linkDb->has(
            $this->userGroupLinkTable,
            null,
            [
                $userIDField => $userID,
                $userGroupIDField => $userGroupID,
            ]
        ));
    }

    public function getUsersInGroup(int $userGroupID, bool $forceLoad = false): ?array {
        $this->lastError = '';

        $userGroupIDField = $this->getUserGroupLinkField('groupID', 'group_id');
        $linkRecords = $this->withCacheBypass($forceLoad, fn () => $this->linkDb->select(
            $this->userGroupLinkTable,
            null,
            '*',
            [$userGroupIDField => $userGroupID]
        ));

        if ($linkRecords === null || $linkRecords === []) {
            return [];
        }

        $userIDs = [];
        foreach ($linkRecords as $record) {
            $normalized = $this->normUserGroupLinkRecord($record);
            $id = $normalized['userID'] ?? null;
            if ($id !== null) {
                $userIDs[] = (int)$id;
            }
        }

        return array_values(array_unique($userIDs));
    }

    public function getGroupsByUser(int $userID, bool $forceLoad = false): ?array {
        $this->lastError = '';

        $userIDField = $this->getUserGroupLinkField('userID', 'user_id');
        $groupIDField = $this->getUserGroupLinkField('groupID', 'group_id');
        $linkRecords = $this->withCacheBypass($forceLoad, fn () => $this->linkDb->select(
            $this->userGroupLinkTable,
            null,
            [$groupIDField],
            [$userIDField => $userID]
        ));

        if ($linkRecords === null || $linkRecords === []) {
            return [];
        }

        $groupIDs = [];
        foreach ($linkRecords as $record) {
            $normalized = $this->normUserGroupLinkRecord($record);
            $groupID = $normalized['groupID'] ?? null;
            if ($groupID !== null) {
                $groupIDs[] = (int)$groupID;
            }
        }

        return array_values(array_unique($groupIDs));
    }

    public function addUserToGroup(int $userID, int $userGroupID): bool {
        $this->lastError = '';

        if ($this->isUserInGroup($userID, $userGroupID, true)) {
            return true;
        }

        $userIDField = $this->getUserGroupLinkField('userID', 'user_id');
        $userGroupIDField = $this->getUserGroupLinkField('groupID', 'group_id');
        $criteria = [
            $userIDField => $userID,
            $userGroupIDField => $userGroupID,
        ];

        $rowInsert = 0;
        $this->linkDb->insert($this->userGroupLinkTable, $criteria, null, $rowInsert);
        if ($rowInsert === 0) {
            $this->lastError = 'Failed to add user to group';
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

        $userIDField = $this->getUserGroupLinkField('userID', 'user_id');
        $userGroupIDField = $this->getUserGroupLinkField('groupID', 'group_id');
        $criteria = [
            $userIDField => $userID,
            $userGroupIDField => $userGroupID,
        ];

        $rowDelete = 0;
        $this->linkDb->delete($this->userGroupLinkTable, $criteria, $rowDelete);
        if ($rowDelete === 0) {
            $this->lastError = 'Failed to remove user from group';
            $this->appendDbError();
            $this->throwException($this->lastError, 12);
            return false;
        }

        return true;
    }

}
