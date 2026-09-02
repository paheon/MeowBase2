<?php
/**
 * UserPerm.php - User and group permissions on CachedDB
 *
 * get/set/del for per-user and per-group item permissions. UserManager RBAC
 * reads both so callers do not care whether a grant came from the user or a
 * group.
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
use Paheon\MeowBase2\UserCtrl\UserCtrlTrait;

class UserPerm {

    use UserCtrlTrait;

    protected CachedDBInterface $groupPermDb;

    protected string $userPermTable = 'users_perm';
    protected string $userGroupPermTable = 'users_groups_perm';
    protected array $userPermFields = [
        'userID' => 'user_id',
        'item' => 'item',
        'permission' => 'permission',
        'value' => 'value',
    ];
    protected array $userGroupPermFields = [
        'groupID' => 'group_id',
        'item' => 'item',
        'permission' => 'permission',
        'value' => 'value',
    ];

    protected DataSource $userPerms;
    protected DataSource $groupPerms;

    public function __construct(MeowBase $meow, CachedDBInterface $db, array $config = [], ?CachedDBInterface $groupPermDb = null) {
        $this->db = $db;
        $this->groupPermDb = $groupPermDb ?? $db;
        $this->denyWrite = array_merge($this->denyWrite, [
            'db', 'groupPermDb', 'userPermTable', 'userGroupPermTable', 'userPermFields', 'userGroupPermFields',
            'userPerms', 'groupPerms',
        ]);

        if (isset($config['userPermTable'])) {
            $this->userPermTable = (string)$config['userPermTable'];
        }
        if (isset($config['userGroupPermTable'])) {
            $this->userGroupPermTable = (string)$config['userGroupPermTable'];
        }
        if (isset($config['userPermFields']) && is_array($config['userPermFields'])) {
            $this->userPermFields = array_merge($this->userPermFields, $config['userPermFields']);
        }
        if (isset($config['userGroupPermFields']) && is_array($config['userGroupPermFields'])) {
            $this->userGroupPermFields = array_merge($this->userGroupPermFields, $config['userGroupPermFields']);
        }

        $this->userPerms = $this->makeCachedDbDataSource(
            $meow,
            $this->db,
            $this->userPermTable,
            $this->schemaFromFieldMap($this->userPermFields, ['userID', 'value'])
        );
        $this->groupPerms = $this->makeCachedDbDataSource(
            $meow,
            $this->groupPermDb,
            $this->userGroupPermTable,
            $this->schemaFromFieldMap($this->userGroupPermFields, ['groupID', 'value'])
        );
    }

    public function getUserPermField(string $fieldName, ?string $default = null): string {
        return $this->userPermFields[$fieldName] ?? ($default ?? $fieldName);
    }

    public function getUserGroupPermField(string $fieldName, ?string $default = null): string {
        return $this->userGroupPermFields[$fieldName] ?? ($default ?? $fieldName);
    }

    public function reset(): void {
        // Records are managed by UserManager.
    }

    protected function normUserPermRec(array $record, bool $load = true): array {
        $newRecord = [];
        $intField = ['userID', 'value'];

        if ($load) {
            foreach ($record as $fieldName => $value) {
                $key = array_search($fieldName, $this->userPermFields, true);
                if ($key !== false) {
                    $newRecord[$key] = in_array($key, $intField, true) ? (int)$value : $value;
                } else {
                    $newRecord[$fieldName] = $value;
                }
            }
        } else {
            foreach ($record as $fieldName => $value) {
                if (isset($this->userPermFields[$fieldName])) {
                    $newRecord[$this->userPermFields[$fieldName]] = $value;
                }
            }
        }

        return $newRecord;
    }

    protected function normGroupPermRec(array $record, bool $load = true): array {
        $newRecord = [];
        $intField = ['groupID', 'value'];

        if ($load) {
            foreach ($record as $fieldName => $value) {
                $key = array_search($fieldName, $this->userGroupPermFields, true);
                if ($key !== false) {
                    $newRecord[$key] = in_array($key, $intField, true) ? (int)$value : $value;
                } else {
                    $newRecord[$fieldName] = $value;
                }
            }
        } else {
            foreach ($record as $fieldName => $value) {
                if (isset($this->userGroupPermFields[$fieldName])) {
                    $newRecord[$this->userGroupPermFields[$fieldName]] = $value;
                }
            }
        }

        return $newRecord;
    }

    public function getUserPerm(int $userID, string $item): ?array {
        $this->lastError = '';

        $userIDField = $this->getUserPermField('userID', 'user_id');
        $itemField = $this->getUserPermField('item');
        $permissionField = $this->getUserPermField('permission');
        $valueField = $this->getUserPermField('value');

        $userPermRec = $this->db->select(
            $this->userPermTable,
            null,
            [$permissionField, $valueField],
            [
                $userIDField => $userID,
                $itemField => $item,
            ]
        );

        if ($userPermRec === null || $userPermRec === []) {
            return [];
        }

        $permissions = [];
        foreach ($userPermRec as $perm) {
            $normPerm = $this->normUserPermRec($perm, true);
            $permName = $normPerm['permission'] ?? '';
            if ($permName !== '') {
                $permissions[$permName] = (int)($normPerm['value'] ?? 0);
            }
        }

        return $permissions;
    }

    public function setUserPerm(int $userID, string $item, string $permission, int $value): bool {
        $this->lastError = '';

        $checkRec = $this->normUserPermRec([
            'userID' => $userID,
            'item' => $item,
            'permission' => $permission,
        ], false);
        $valueField = $this->getUserPermField('value');

        $existing = $this->db->get($this->userPermTable, null, [$valueField], $checkRec);
        if ($existing !== null && $existing !== []) {
            $rowUpdate = 0;
            $this->db->update(
                $this->userPermTable,
                [$valueField => (string)$value],
                $checkRec,
                $rowUpdate
            );
            if ($rowUpdate === 0) {
                $this->lastError = 'Failed to update user permission';
                $this->appendDbError();
                $this->throwException($this->lastError, 2);
                return false;
            }
        } else {
            $insertRec = $this->normUserPermRec([
                'userID' => $userID,
                'item' => $item,
                'permission' => $permission,
                'value' => $value,
            ], false);
            $rowInsert = 0;
            $this->db->insert($this->userPermTable, $insertRec, null, $rowInsert);
            if ($rowInsert === 0) {
                $this->lastError = 'Failed to insert user permission';
                $this->appendDbError();
                $this->throwException($this->lastError, 1);
                return false;
            }
        }

        return true;
    }

    public function delUserPerm(int $userID, string $item, ?string $permission = null): bool {
        $this->lastError = '';

        $deleteData = [
            'userID' => $userID,
            'item' => $item,
        ];
        if ($permission !== null) {
            $deleteData['permission'] = $permission;
        }

        $where = $this->normUserPermRec($deleteData, false);
        $rowDelete = 0;
        $this->db->delete($this->userPermTable, $where, $rowDelete);
        if ($rowDelete === 0) {
            $this->lastError = 'Failed to remove user permission';
            $this->appendDbError();
            $this->throwException($this->lastError, 3);
            return false;
        }

        return true;
    }

    public function getGroupPerm(int $userGroupID, string $item): ?array {
        $this->lastError = '';

        $groupIDField = $this->getUserGroupPermField('groupID', 'group_id');
        $itemField = $this->getUserGroupPermField('item');
        $permissionField = $this->getUserGroupPermField('permission');
        $valueField = $this->getUserGroupPermField('value');

        $groupPermRec = $this->groupPermDb->select(
            $this->userGroupPermTable,
            null,
            [$permissionField, $valueField],
            [
                $groupIDField => $userGroupID,
                $itemField => $item,
            ]
        );

        if ($groupPermRec === null || $groupPermRec === []) {
            return [];
        }

        $permissions = [];
        foreach ($groupPermRec as $perm) {
            $normPerm = $this->normGroupPermRec($perm, true);
            $permName = $normPerm['permission'] ?? '';
            if ($permName !== '') {
                $permissions[$permName] = (int)($normPerm['value'] ?? 0);
            }
        }

        return $permissions;
    }

    public function setGroupPerm(int $userGroupID, string $item, string $permission, int $value): bool {
        $this->lastError = '';

        $checkRec = $this->normGroupPermRec([
            'groupID' => $userGroupID,
            'item' => $item,
            'permission' => $permission,
        ], false);
        $valueField = $this->getUserGroupPermField('value');

        $existing = $this->groupPermDb->get($this->userGroupPermTable, null, [$valueField], $checkRec);
        if ($existing !== null && $existing !== []) {
            $rowUpdate = 0;
            $this->groupPermDb->update(
                $this->userGroupPermTable,
                [$valueField => (string)$value],
                $checkRec,
                $rowUpdate
            );
            if ($rowUpdate === 0) {
                $this->lastError = 'Failed to update group permission';
                $this->appendDbError();
                $this->throwException($this->lastError, 5);
                return false;
            }
        } else {
            $insertRec = $this->normGroupPermRec([
                'groupID' => $userGroupID,
                'item' => $item,
                'permission' => $permission,
                'value' => $value,
            ], false);
            $rowInsert = 0;
            $this->groupPermDb->insert($this->userGroupPermTable, $insertRec, null, $rowInsert);
            if ($rowInsert === 0) {
                $this->lastError = 'Failed to insert group permission';
                $this->appendDbError();
                $this->throwException($this->lastError, 4);
                return false;
            }
        }

        return true;
    }

    public function delGroupPerm(int $userGroupID, string $item, ?string $permission = null): bool {
        $this->lastError = '';

        $deleteData = [
            'groupID' => $userGroupID,
            'item' => $item,
        ];
        if ($permission !== null) {
            $deleteData['permission'] = $permission;
        }

        $where = $this->normGroupPermRec($deleteData, false);
        $rowDelete = 0;
        $this->groupPermDb->delete($this->userGroupPermTable, $where, $rowDelete);
        if ($rowDelete === 0) {
            $this->lastError = 'Failed to remove group permission';
            $this->appendDbError();
            $this->throwException($this->lastError, 6);
            return false;
        }

        return true;
    }

}
