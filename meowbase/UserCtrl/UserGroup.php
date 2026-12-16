<?php
/**
 * UserGroup.php - User-group records via DataSource
 *
 * CRUD for groups and the user-group link resource. Callers configure both
 * DataSources first, then construct UserGroup and pass it to UserManager.
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 2.0.0
 * @license MIT
 * @package Paheon\MeowBase2\UserCtrl
 */
namespace Paheon\MeowBase2\UserCtrl;

use Paheon\MeowBase2\DataSource\DataSource;
use Paheon\MeowBase2\MeowBase;

class UserGroup {

    use UserCtrlTrait;

    public const ERR_INVALID_ID = 1;
    public const ERR_ID_NOT_FOUND = 2;
    public const ERR_EMPTY_NAME = 3;
    public const ERR_NAME = 4;
    public const ERR_CREATE = 5;
    public const ERR_RELOAD = 6;
    public const ERR_ID_REQUIRED = 7;
    public const ERR_NOT_FOUND = 8;
    public const ERR_UPDATE = 9;
    public const ERR_DELETE = 10;
    public const ERR_ADD_USER = 11;
    public const ERR_REMOVE_USER = 12;

    protected string $configName = '';
    protected array $groupSchema = [
        'groupID'   => ['source' => 'group_id', 'type' => 'int', 'readonly' => true],
        'groupName' => ['source' => 'group_name', 'type' => 'string', 'required' => true],
        'groupDesc' => ['source' => 'group_desc', 'type' => 'string'],
    ];
    protected array $linkSchema = [
        'userID'  => ['source' => 'user_id', 'type' => 'int'],
        'groupID' => ['source' => 'group_id', 'type' => 'int'],
    ];

    protected DataSource $groups;
    protected DataSource $groupLinks;

    /**
     * @param array<string, mixed> $localConfig overrides; optional keys userGroup / userGroupLink
     */
    public function __construct(
        MeowBase $meow,
        DataSource $groups,
        DataSource $groupLinks,
        array $localConfig = [],
        string $configName = 'system'
    ) {
        $this->denyWrite = array_merge($this->denyWrite, [
            'groups', 'groupLinks', 'configName', 'groupSchema', 'linkSchema',
        ]);
        $this->configName = $configName;

        $ctrlAll = $meow->config->data['UserCtrl'] ?? [];
        $ctrlConfig = is_array($ctrlAll[$configName] ?? null) ? $ctrlAll[$configName] : [];

        $this->groups = $this->bindDataSource(
            $groups,
            $this->userCtrlSection($ctrlConfig, 'userGroup'),
            is_array($localConfig['userGroup'] ?? null) ? $localConfig['userGroup'] : [],
            $this->groupSchema
        );
        $this->groupLinks = $this->bindDataSource(
            $groupLinks,
            $this->userCtrlSection($ctrlConfig, 'userGroupLink'),
            is_array($localConfig['userGroupLink'] ?? null) ? $localConfig['userGroupLink'] : [],
            $this->linkSchema
        );
        $this->groupSchema = $this->groups->schema;
        $this->linkSchema = $this->groupLinks->schema;
    }

    public function getUserGroupField(string $fieldName, ?string $default = null): string {
        return $this->sourceField($this->groups, $fieldName, $default ?? $fieldName);
    }

    public function getUserGroupLinkField(string $fieldName, ?string $default = null): string {
        return $this->sourceField($this->groupLinks, $fieldName, $default ?? $fieldName);
    }

    public function getUserGroupByID(int $userGroupID, bool $forceLoad = false, bool $checkExists = false): ?array {
        $this->lastError = '';

        if ($userGroupID < 0) {
            $this->lastError = 'User group ID is invalid';
            $this->throwException($this->lastError, self::ERR_INVALID_ID);
            return null;
        }

        $result = $this->withCacheBypass($forceLoad, fn () => $this->groups->get(null, ['groupID' => $userGroupID]), $this->groups);
        if (!$result) {
            $this->lastError = 'User group ID not found';
            $this->throwException($this->lastError, self::ERR_ID_NOT_FOUND);
            return null;
        }
        return $result;
    }

    public function getUserGroupByName(string $userGroupName, bool $forceLoad = false): ?array {
        $this->lastError = '';

        if ($userGroupName === '') {
            $this->lastError = 'Empty user group name';
            $this->throwException($this->lastError, self::ERR_EMPTY_NAME);
            return null;
        }

        $result = $this->withCacheBypass($forceLoad, fn () => $this->groups->get(null, ['groupName' => $userGroupName]), $this->groups);
        if (!$result) {
            $this->lastError = 'User group name not found';
            $this->throwException($this->lastError, self::ERR_NAME);
            return null;
        }
        return $result;
    }

    public function createUserGroup(string $userGroupName, array $fieldList = []): int {
        $this->lastError = '';

        if ($userGroupName === '') {
            $this->lastError = 'Empty user group name';
            $this->throwException($this->lastError, self::ERR_EMPTY_NAME);
            return -3;
        }

        if ($this->groups->has(['groupName' => $userGroupName])) {
            $this->lastError = 'User group name already exists';
            $this->throwException($this->lastError, self::ERR_NAME);
            return -4;
        }

        $payload = array_merge($fieldList, ['groupName' => $userGroupName]);
        if ($this->groups->insert($payload) === false) {
            $this->lastError = 'Failed to create user group record';
            $this->appendDataSourceError($this->groups);
            $this->appendDbError($this->groups);
            $this->throwException($this->lastError, self::ERR_CREATE);
            return -5;
        }

        $rec = $this->recordAfterInsert($this->groups, ['groupName' => $userGroupName], 'groupID');
        $userGroupID = (int)($rec['groupID'] ?? -1);
        if ($userGroupID < 0) {
            $this->lastError = 'Failed to get new user group record';
            $this->throwException($this->lastError, self::ERR_RELOAD);
            return -6;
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
            $this->throwException($this->lastError, self::ERR_ID_REQUIRED);
            return false;
        }

        if (!$this->getUserGroupByID($userGroupID, true, true)) {
            $this->lastError = 'User group not found';
            $this->throwException($this->lastError, self::ERR_NOT_FOUND);
            return false;
        }

        $n = $this->groups->update($fieldList, ['groupID' => $userGroupID]);
        if ($n === 0) {
            $this->lastError = 'Failed to update user group';
            $this->appendDataSourceError($this->groups);
            $this->appendDbError($this->groups);
            $this->throwException($this->lastError, self::ERR_UPDATE);
            return false;
        }

        return true;
    }

    public function delUserGroup(?int $userGroupID = null): bool {
        $this->lastError = '';

        if ($userGroupID === null) {
            $this->lastError = 'User group ID not provided';
            $this->throwException($this->lastError, self::ERR_ID_REQUIRED);
            return false;
        }

        if (!$this->getUserGroupByID($userGroupID, true, true)) {
            $this->lastError = 'User group not found';
            $this->throwException($this->lastError, self::ERR_NOT_FOUND);
            return false;
        }

        $n = $this->groups->delete(['groupID' => $userGroupID]);
        if ($n === 0) {
            $this->lastError = 'Failed to delete user group';
            $this->appendDataSourceError($this->groups);
            $this->appendDbError($this->groups);
            $this->throwException($this->lastError, self::ERR_DELETE);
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
            $this->groupLinks
        );
    }

    public function getUsersInGroup(int $userGroupID, bool $forceLoad = false): ?array {
        $this->lastError = '';

        $linkRecords = $this->withCacheBypass(
            $forceLoad,
            fn () => $this->groupLinks->select(null, ['groupID' => $userGroupID]),
            $this->groupLinks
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
            $this->groupLinks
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
            $this->appendDbError($this->groupLinks);
            $this->throwException($this->lastError, self::ERR_ADD_USER);
            return false;
        }

        return true;
    }

    public function delUserFromGroup(int $userID, ?int $userGroupID = null): bool {
        $this->lastError = '';

        if ($userGroupID === null) {
            $this->lastError = 'User group ID must be provided';
            $this->throwException($this->lastError, self::ERR_ID_REQUIRED);
            return false;
        }

        if (!$this->isUserInGroup($userID, $userGroupID, true)) {
            return true;
        }

        if ($this->groupLinks->delete(['userID' => $userID, 'groupID' => $userGroupID]) === 0) {
            $this->lastError = 'Failed to remove user from group';
            $this->appendDataSourceError($this->groupLinks);
            $this->appendDbError($this->groupLinks);
            $this->throwException($this->lastError, self::ERR_REMOVE_USER);
            return false;
        }

        return true;
    }

}
