<?php
/**
 * UserPerm.php - User and group permissions via DataSource
 *
 * get/set/del for per-user and per-group item permissions. Callers configure
 * both DataSources first, then construct UserPerm and pass it to UserManager.
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2\UserCtrl
 */
namespace Paheon\MeowBase2\UserCtrl;

use Paheon\MeowBase2\DataSource\DataSource;
use Paheon\MeowBase2\MeowBase;

class UserPerm {

    use UserCtrlTrait;

    public const ERR_INSERT_USER = 1;
    public const ERR_UPDATE_USER = 2;
    public const ERR_REMOVE_USER = 3;
    public const ERR_INSERT_GROUP = 4;
    public const ERR_UPDATE_GROUP = 5;
    public const ERR_REMOVE_GROUP = 6;

    protected string $configName = '';
    protected array $userPermSchema = [
        'userID'     => ['source' => 'user_id', 'type' => 'int'],
        'item'       => ['type' => 'string'],
        'permission' => ['type' => 'string'],
        'value'      => ['type' => 'int'],
    ];
    protected array $groupPermSchema = [
        'groupID'    => ['source' => 'group_id', 'type' => 'int'],
        'item'       => ['type' => 'string'],
        'permission' => ['type' => 'string'],
        'value'      => ['type' => 'int'],
    ];

    protected DataSource $userPerms;
    protected DataSource $groupPerms;

    /**
     * Binds the user-permission and group-permission DataSources from UserCtrl config and local overrides.
     * Replaces the in-memory schemas with the bound DataSource schemas.
     *
     * @param array<string, mixed> $localConfig overrides; optional keys userPerm / userGroupPerm
     */
    public function __construct(
        MeowBase $meow,
        DataSource $userPerms,
        DataSource $groupPerms,
        array $localConfig = [],
        string $configName = 'system'
    ) {
        $this->denyWrite = array_merge($this->denyWrite, [
            'userPerms', 'groupPerms', 'configName', 'userPermSchema', 'groupPermSchema',
        ]);
        $this->configName = $configName;

        $ctrlAll = $meow->config->data['UserCtrl'] ?? [];
        $ctrlConfig = is_array($ctrlAll[$configName] ?? null) ? $ctrlAll[$configName] : [];

        $this->userPerms = $this->bindDataSource(
            $userPerms,
            $this->userCtrlSection($ctrlConfig, 'userPerm'),
            is_array($localConfig['userPerm'] ?? null) ? $localConfig['userPerm'] : [],
            $this->userPermSchema
        );
        $this->groupPerms = $this->bindDataSource(
            $groupPerms,
            $this->userCtrlSection($ctrlConfig, 'userGroupPerm'),
            is_array($localConfig['userGroupPerm'] ?? null) ? $localConfig['userGroupPerm'] : [],
            $this->groupPermSchema
        );
        $this->userPermSchema = $this->userPerms->schema;
        $this->groupPermSchema = $this->groupPerms->schema;
    }

    /**
     * Returns the storage column name for an application user-permission field.
     * Falls back to $default, or to $fieldName when $default is null.
     */
    public function getUserPermField(string $fieldName, ?string $default = null): string {
        return $this->sourceField($this->userPerms, $fieldName, $default ?? $fieldName);
    }

    /**
     * Returns the storage column name for an application group-permission field.
     * Falls back to $default, or to $fieldName when $default is null.
     */
    public function getUserGroupPermField(string $fieldName, ?string $default = null): string {
        return $this->sourceField($this->groupPerms, $fieldName, $default ?? $fieldName);
    }

    /**
     * No-op. Permission records and caches are owned by UserManager, not this store.
     */
    public function reset(): void {
        // Records are managed by UserManager.
    }

    /**
     * Loads permission-name to integer value for a user and item.
     * Returns an empty array when no rows exist. Skips rows with an empty permission name.
     */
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

    /**
     * Inserts or updates one user permission value for the given item and permission name.
     * Returns false and may throw when the insert or update fails.
     */
    public function setUserPerm(int $userID, string $item, string $permission, int $value): bool {
        $this->lastError = '';

        $where = ['userID' => $userID, 'item' => $item, 'permission' => $permission];
        $existing = $this->userPerms->get(['value'], $where);
        if ($existing !== null) {
            $n = $this->userPerms->update(['value' => $value], $where);
            if ($n === 0) {
                $this->lastError = 'Failed to update user permission';
                $this->appendDataSourceError($this->userPerms);
                $this->appendDbError($this->userPerms);
                $this->throwException($this->lastError, self::ERR_UPDATE_USER);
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
                $this->appendDbError($this->userPerms);
                $this->throwException($this->lastError, self::ERR_INSERT_USER);
                return false;
            }
        }
        return true;
    }

    /**
     * Deletes user permissions for an item, or one named permission when $permission is set.
     * Returns false and may throw when the delete affects no rows.
     */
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
            $this->appendDbError($this->userPerms);
            $this->throwException($this->lastError, self::ERR_REMOVE_USER);
            return false;
        }

        return true;
    }

    /**
     * Loads permission-name to integer value for a group and item.
     * Returns an empty array when no rows exist. Skips rows with an empty permission name.
     */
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

    /**
     * Inserts or updates one group permission value for the given item and permission name.
     * Returns false and may throw when the insert or update fails.
     */
    public function setGroupPerm(int $userGroupID, string $item, string $permission, int $value): bool {
        $this->lastError = '';

        $where = ['groupID' => $userGroupID, 'item' => $item, 'permission' => $permission];
        $existing = $this->groupPerms->get(['value'], $where);
        if ($existing !== null) {
            $n = $this->groupPerms->update(['value' => $value], $where);
            if ($n === 0) {
                $this->lastError = 'Failed to update group permission';
                $this->appendDataSourceError($this->groupPerms);
                $this->appendDbError($this->groupPerms);
                $this->throwException($this->lastError, self::ERR_UPDATE_GROUP);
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
                $this->appendDbError($this->groupPerms);
                $this->throwException($this->lastError, self::ERR_INSERT_GROUP);
                return false;
            }
        }
        return true;
    }

    /**
     * Deletes group permissions for an item, or one named permission when $permission is set.
     * Returns false and may throw when the delete affects no rows.
     */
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
            $this->appendDbError($this->groupPerms);
            $this->throwException($this->lastError, self::ERR_REMOVE_GROUP);
            return false;
        }

        return true;
    }

}
