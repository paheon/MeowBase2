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

    public function getUserPerm(int $userID, string $item): ?array {
        $this->lastError = '';

        $rows = $this->userPerms->select(
            ['permission', 'value'],
            ['userID' => $userID, 'item' => $item]
        );
        if ($rows === []) {
            return [];
        }
        $permissions = [];
        foreach ($rows as $row) {
            $permName = (string) ($row['permission'] ?? '');
            if ($permName !== '') {
                $permissions[$permName] = (int) ($row['value'] ?? 0);
            }
        }
        return $permissions;
    }

    public function setUserPerm(int $userID, string $item, string $permission, int $value): bool {
        $this->lastError = '';

        $where = ['userID' => $userID, 'item' => $item, 'permission' => $permission];
        $existing = $this->userPerms->get(['value'], $where);
        if ($existing !== null) {
            $n = $this->userPerms->update(['value' => $value], $where);
            if ($n === 0) {
                $this->lastError = 'Failed to update user permission';
                $this->appendDataSourceError($this->userPerms);
                $this->appendDbError();
                $this->throwException($this->lastError, 2);
                return false;
            }
        } else {
            $ok = $this->userPerms->insert([
                'userID' => $userID,
                'item' => $item,
                'permission' => $permission,
                'value' => $value,
            ]);
            if ($ok === false) {
                $this->lastError = 'Failed to insert user permission';
                $this->appendDataSourceError($this->userPerms);
                $this->appendDbError();
                $this->throwException($this->lastError, 1);
                return false;
            }
        }
        return true;
    }

    public function delUserPerm(int $userID, string $item, ?string $permission = null): bool {
        $this->lastError = '';

        $where = ['userID' => $userID, 'item' => $item];
        if ($permission !== null) {
            $where['permission'] = $permission;
        }

        $n = $this->userPerms->delete($where);
        if ($n === 0) {
            $this->lastError = 'Failed to remove user permission';
            $this->appendDataSourceError($this->userPerms);
            $this->appendDbError();
            $this->throwException($this->lastError, 3);
            return false;
        }

        return true;
    }

    public function getGroupPerm(int $userGroupID, string $item): ?array {
        $this->lastError = '';

        $rows = $this->groupPerms->select(
            ['permission', 'value'],
            ['groupID' => $userGroupID, 'item' => $item]
        );
        if ($rows === []) {
            return [];
        }
        $permissions = [];
        foreach ($rows as $row) {
            $permName = (string) ($row['permission'] ?? '');
            if ($permName !== '') {
                $permissions[$permName] = (int) ($row['value'] ?? 0);
            }
        }
        return $permissions;
    }

    public function setGroupPerm(int $userGroupID, string $item, string $permission, int $value): bool {
        $this->lastError = '';

        $where = ['groupID' => $userGroupID, 'item' => $item, 'permission' => $permission];
        $existing = $this->groupPerms->get(['value'], $where);
        if ($existing !== null) {
            $n = $this->groupPerms->update(['value' => $value], $where);
            if ($n === 0) {
                $this->lastError = 'Failed to update group permission';
                $this->appendDataSourceError($this->groupPerms);
                $this->appendDbError();
                $this->throwException($this->lastError, 5);
                return false;
            }
        } else {
            $ok = $this->groupPerms->insert([
                'groupID' => $userGroupID,
                'item' => $item,
                'permission' => $permission,
                'value' => $value,
            ]);
            if ($ok === false) {
                $this->lastError = 'Failed to insert group permission';
                $this->appendDataSourceError($this->groupPerms);
                $this->appendDbError();
                $this->throwException($this->lastError, 4);
                return false;
            }
        }
        return true;
    }

    public function delGroupPerm(int $userGroupID, string $item, ?string $permission = null): bool {
        $this->lastError = '';

        $where = ['groupID' => $userGroupID, 'item' => $item];
        if ($permission !== null) {
            $where['permission'] = $permission;
        }

        $n = $this->groupPerms->delete($where);
        if ($n === 0) {
            $this->lastError = 'Failed to remove group permission';
            $this->appendDataSourceError($this->groupPerms);
            $this->appendDbError();
            $this->throwException($this->lastError, 6);
            return false;
        }

        return true;
    }

}
