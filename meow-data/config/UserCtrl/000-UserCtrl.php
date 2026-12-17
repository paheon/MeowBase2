<?php
/**
 * 000-UserCtrl.php - UserCtrl configuration (merged into Config::$data['UserCtrl'])
 *
 * Per-profile settings under a named key (default `system`): session, password,
 * and DataSource schema for user / group / link / permission / API key / JWT revoke resources.
 * Closures cannot live here (config is serialized); date transforms are applied
 * by UserCtrlTrait when User / UserGroup / UserPerm bind a DataSource.
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2
 */
use Paheon\MeowBase2\UserCtrl\UserManager;

return [
    'system' => [
        'passwordType' => UserManager::PASSWORD_ENCRYPTED,
        'sessionVarName' => 'meow_user',
        'enableLog' => true,
        'singleLogin' => true,
        'forceLogin' => false,
        'lifeTime' => UserManager::LOGIN_LIFE_TIME,
        'cliSessionID' => 'mem29wlc812d',

        'user' => [
            'table' => 'users',
            'schema' => [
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
            ],
        ],
        'userGroup' => [
            'table' => 'users_groups',
            'schema' => [
                'groupID'   => ['source' => 'group_id', 'type' => 'int', 'readonly' => true],
                'groupName' => ['source' => 'group_name', 'type' => 'string', 'required' => true],
                'groupDesc' => ['source' => 'group_desc', 'type' => 'string'],
            ],
        ],
        'userGroupLink' => [
            'table' => 'users_groups_link',
            'schema' => [
                'userID'  => ['source' => 'user_id', 'type' => 'int'],
                'groupID' => ['source' => 'group_id', 'type' => 'int'],
            ],
        ],
        'userPerm' => [
            'table' => 'users_perm',
            'schema' => [
                'userID'     => ['source' => 'user_id', 'type' => 'int'],
                'item'       => ['type' => 'string'],
                'permission' => ['type' => 'string'],
                'value'      => ['type' => 'int'],
            ],
        ],
        'userGroupPerm' => [
            'table' => 'users_groups_perm',
            'schema' => [
                'groupID'    => ['source' => 'group_id', 'type' => 'int'],
                'item'       => ['type' => 'string'],
                'permission' => ['type' => 'string'],
                'value'      => ['type' => 'int'],
            ],
        ],
        'userApiKey' => [
            'table' => 'user_api_key',
            'schema' => [
                'keyID'   => ['source' => 'key_id', 'type' => 'int', 'readonly' => true],
                'userID'  => ['source' => 'user_id', 'type' => 'int'],
                'name'    => ['type' => 'string'],
                'prefix'  => ['type' => 'string'],
                'keyHash' => ['source' => 'key_hash', 'type' => 'string'],
                'expires' => ['type' => 'int'],
                'revoked' => ['type' => 'int'],
                'created' => ['type' => 'int'],
            ],
        ],
        'userJwtRevoke' => [
            'table' => 'user_jwt_revoke',
            'schema' => [
                'jti'     => ['type' => 'string'],
                'userID'  => ['source' => 'user_id', 'type' => 'int'],
                'expires' => ['type' => 'int'],
            ],
        ],
        'auth' => [
            'methods' => ['session'],
            'require' => false,
            'publicPaths' => [],
            'jwt' => ['secret' => '', 'ttl' => 900, 'issuer' => 'meowbase'],
            'apiKey' => ['ttl' => 0, 'prefixLength' => 8],
        ],
    ],
];
