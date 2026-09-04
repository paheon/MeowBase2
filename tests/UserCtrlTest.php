<?php
/**
 * UserCtrlTest.php - PHPUnit tests for UserCtrl
 *
 * Covers User/UserGroup/UserPerm storage and UserManager login, session, and permission
 * checks on CachedDB.
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2
 */
declare(strict_types=1);

use Paheon\MeowBase2\Cache\Cache;
use Paheon\MeowBase2\Cache\CacheFactory;
use Paheon\MeowBase2\CachedDB\CachedDBFactory;
use Paheon\MeowBase2\CachedDB\CachedDBInterface;
use Paheon\MeowBase2\Config;
use Paheon\MeowBase2\Container;
use Paheon\MeowBase2\DataSource\Adapter\CachedDBSourceAdapter;
use Paheon\MeowBase2\DataSource\DataSource;
use Paheon\MeowBase2\MeowBase;
use Paheon\MeowBase2\SysLog\SysLog;
use Paheon\MeowBase2\Tools\Password;
use Paheon\MeowBase2\UserCtrl\User;
use Paheon\MeowBase2\UserCtrl\UserGroup;
use Paheon\MeowBase2\UserCtrl\UserManager;
use Paheon\MeowBase2\UserCtrl\UserPerm;
use PHPUnit\Framework\TestCase;

final class UserCtrlTest extends TestCase {

    private array $tempPaths = [];

    protected function setUp(): void {
        $this->clearTestSession();
    }

    protected function tearDown(): void {
        foreach ($this->tempPaths as $path) {
            if (is_file($path)) {
                @unlink($path);
            }
        }
        $this->tempPaths = [];
        $this->clearTestSession();
        parent::tearDown();
    }

    private function clearTestSession(): void {
        if (session_status() === PHP_SESSION_ACTIVE) {
            unset($_SESSION['userctrl_test_session'], $_SESSION['userctrl_create_session']);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function arrayCacheConfig(): array {
        return [
            'enable' => true,
            'lifeTime' => 3600,
            'adapter' => Cache::ADAPTER_ARRAY,
            'siteID' => 'userctrl-test',
            'adapterList' => [
                'array' => [
                    'defaultLifetime' => 3600,
                    'storeSerialized' => true,
                    'maxLifetime' => 0,
                    'maxItems' => 0,
                ],
            ],
        ];
    }

    private function createCsvDb(array $header, string $suffix, ?string $reusePath = null): CachedDBInterface {
        $path = $reusePath ?? sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'userctrl-' . $suffix . '-' . uniqid('', true) . '.csv';
        if ($reusePath === null) {
            $this->tempPaths[] = $path;
        }

        return CachedDBFactory::create([
            'engine' => CachedDBFactory::ENGINE_CSV,
            'enableCache' => false,
            'csv' => [
                'path' => $path,
                'header' => $header,
            ],
        ], CacheFactory::create($this->arrayCacheConfig()), new SysLog(sys_get_temp_dir(), SysLog::DEBUG));
    }

    private function meow(): MeowBase {
        $container = new Container();
        return new MeowBase($container, $container->get(Config::class), ['checkUpdate' => true], false);
    }

    private function dataSource(MeowBase $meow, CachedDBInterface $db, string $table): DataSource {
        return new DataSource($meow, new CachedDBSourceAdapter($db, $table));
    }

    /**
     * @param list<string>|null $reusePaths
     * @return array{
     *     user: User,
     *     group: UserGroup,
     *     perm: UserPerm,
     *     manager: UserManager,
     *     password: Password,
     *     paths: list<string>
     * }
     */
    private function createUserCtrlStack(?array $reusePaths = null): array {
        $userColumns = [
            'user_id', 'user_name', 'login_name', 'password', 'email', 'status',
            'login_time', 'logout_time', 'last_active', 'session_id',
        ];
        $reuse = $reusePaths ?? [];

        $userDb = $this->createCsvDb($userColumns, 'users', $reuse[0] ?? null);
        $groupDb = $this->createCsvDb(['group_id', 'group_name', 'group_desc'], 'groups', $reuse[1] ?? null);
        $linkDb = $this->createCsvDb(['user_id', 'group_id'], 'link', $reuse[2] ?? null);
        $permDb = $this->createCsvDb(['user_id', 'item', 'permission', 'value'], 'perm', $reuse[3] ?? null);
        $groupPermDb = $this->createCsvDb(['group_id', 'item', 'permission', 'value'], 'gperm', $reuse[4] ?? null);

        $paths = [
            $this->pathFromDb($userDb),
            $this->pathFromDb($groupDb),
            $this->pathFromDb($linkDb),
            $this->pathFromDb($permDb),
            $this->pathFromDb($groupPermDb),
        ];

        if ($reusePaths === null) {
            $userDb->create('users', $userColumns);
            $groupDb->create('users_groups', ['group_id', 'group_name', 'group_desc']);
            $linkDb->create('users_groups_link', ['user_id', 'group_id']);
            $permDb->create('users_perm', ['user_id', 'item', 'permission', 'value']);
            $groupPermDb->create('users_groups_perm', ['group_id', 'item', 'permission', 'value']);
        }

        $password = new Password([
            'salt' => 'userctrl-unit-test',
            'algorithm' => 'sha256',
        ]);

        $config = [
            'sessionVarName' => 'userctrl_test_session',
            'singleLogin' => false,
            'lifeTime' => 3600,
            'enableLog' => false,
            'passwordType' => UserManager::PASSWORD_ENCRYPTED,
        ];

        $meow = $this->meow();
        $user = new User($meow, $this->dataSource($meow, $userDb, 'users'));
        $group = new UserGroup(
            $meow,
            $this->dataSource($meow, $groupDb, 'users_groups'),
            $this->dataSource($meow, $linkDb, 'users_groups_link')
        );
        $perm = new UserPerm(
            $meow,
            $this->dataSource($meow, $permDb, 'users_perm'),
            $this->dataSource($meow, $groupPermDb, 'users_groups_perm')
        );
        $manager = new UserManager($meow, $user, $password, $group, $perm, $config);

        return compact('user', 'group', 'perm', 'manager', 'password', 'paths');
    }

    private function pathFromDb(CachedDBInterface $db): string {
        $ref = new ReflectionObject($db);
        if (!$ref->hasProperty('csv')) {
            return '';
        }
        $prop = $ref->getProperty('csv');
        $prop->setAccessible(true);
        $csv = $prop->getValue($db);
        $csvRef = new ReflectionObject($csv);
        $fileProp = $csvRef->getProperty('csvFile');
        $fileProp->setAccessible(true);

        return (string)$fileProp->getValue($csv);
    }

    /**
     * @return array{userID: int, groupID: int, loginName: string, plainPassword: string}
     */
    private function seedAccount(UserManager $manager): array {
        $plain = 'Unit#TestPass2026';
        $loginName = 'unit_tester';
        $userID = $manager->createUser($loginName, $plain, [
            'userName' => 'Unit Tester',
            'email' => 'unit@test.local',
        ]);
        $groupID = $manager->createUserGroup('testers', ['groupDesc' => 'Unit test group']);
        $manager->addUserToGroup($userID, $groupID);
        $manager->setUserPermission($userID, 'articles', 'read', 2);
        $manager->setGroupPermission($groupID, 'articles', 'publish', 7);

        return [
            'userID' => $userID,
            'groupID' => $groupID,
            'loginName' => $loginName,
            'plainPassword' => $plain,
        ];
    }

    public function testUserStorageCrud(): void {
        $stack = $this->createUserCtrlStack();
        $user = $stack['user'];
        $password = $stack['password'];

        $hash = $password->getPasswordHash('Alice#Pass1');
        $userID = $user->createUser('alice', $hash, [
            'userName' => 'Alice',
            'email' => 'alice@example.com',
        ]);
        self::assertGreaterThanOrEqual(0, $userID);

        $rec = $user->getUserByLoginName('alice');
        self::assertIsArray($rec);
        self::assertSame($userID, $rec['userID']);
        self::assertSame('Alice', $rec['userName']);

        self::assertTrue($user->updateUser(['userName' => 'Alice Updated'], $userID));
        self::assertSame('Alice Updated', $user->getUserByID($userID, true)['userName'] ?? null);

        self::assertTrue($user->delUser($userID));
        self::assertNull($user->getUserByID($userID, true));
    }

    public function testUserGroupStorageMembership(): void {
        $stack = $this->createUserCtrlStack();
        $user = $stack['user'];
        $group = $stack['group'];
        $password = $stack['password'];

        $userID = $user->createUser('member', $password->getPasswordHash('x'), ['userName' => 'Member']);
        $groupID = $group->createUserGroup('editors', ['groupDesc' => 'Editors']);
        self::assertTrue($group->addUserToGroup($userID, $groupID));
        self::assertTrue($group->isUserInGroup($userID, $groupID));
        self::assertContains($userID, $group->getUsersInGroup($groupID) ?? []);
        self::assertContains($groupID, $group->getGroupsByUser($userID) ?? []);
    }

    public function testUserGroupRecordUsesAppKeys(): void {
        $stack = $this->createUserCtrlStack();
        $group = $stack['group'];
        $groupID = $group->createUserGroup('mapped_group', ['groupDesc' => 'Mapped']);
        self::assertGreaterThanOrEqual(0, $groupID);
        $rec = $group->getUserGroupByID($groupID, true);
        self::assertIsArray($rec);
        self::assertArrayHasKey('groupID', $rec);
        self::assertArrayNotHasKey('group_id', $rec);
        self::assertArrayNotHasKey('csvRowID', $rec);
        self::assertSame('mapped_group', $rec['groupName'] ?? null);
    }

    public function testUserPermStorageRoundTrip(): void {
        $stack = $this->createUserCtrlStack();
        $perm = $stack['perm'];
        $userID = $stack['user']->createUser('perm_user', 'hash', ['userName' => 'Perm']);

        self::assertTrue($perm->setUserPerm($userID, 'dashboard', 'view', 4));
        self::assertSame(4, $perm->getUserPerm($userID, 'dashboard')['view'] ?? null);

        $groupID = 0;
        self::assertTrue($perm->setGroupPerm($groupID, 'dashboard', 'admin', 9));
        self::assertSame(9, $perm->getGroupPerm($groupID, 'dashboard')['admin'] ?? null);
    }

    public function testUserPermValueIsIntAndUsesAppKeys(): void {
        $stack = $this->createUserCtrlStack();
        $perm = $stack['perm'];
        $userID = $stack['user']->createUser('perm_keys', 'hash', ['userName' => 'PK']);
        self::assertTrue($perm->setUserPerm($userID, 'box', 'open', 3));
        $map = $perm->getUserPerm($userID, 'box');
        self::assertSame(3, $map['open'] ?? null);
        self::assertIsInt($map['open']);
    }

    public function testLoginFailsForUnknownUser(): void {
        $manager = $this->createUserCtrlStack()['manager'];
        $this->seedAccount($manager);

        self::assertFalse($manager->login('nobody', 'Any#Pass1'));
        self::assertStringContainsString('not found', $manager->lastError);
        self::assertFalse($manager->isLoggedIn(false));
    }

    public function testLoginFailsForWrongPassword(): void {
        $stack = $this->createUserCtrlStack();
        $seed = $this->seedAccount($stack['manager']);

        self::assertFalse($stack['manager']->login($seed['loginName'], 'Wrong#Password'));
        self::assertStringContainsString('Invalid password', $stack['manager']->lastError);
        self::assertFalse($stack['manager']->isLoggedIn(false));
    }

    public function testLoginSuccessAndPostLoginVerification(): void {
        $stack = $this->createUserCtrlStack();
        $manager = $stack['manager'];
        $seed = $this->seedAccount($manager);

        self::assertTrue($manager->login($seed['loginName'], $seed['plainPassword']));
        self::assertTrue($manager->isLoggedIn(false));
        self::assertSame($seed['userID'], $manager->resolveUserID());

        $dbUser = $manager->getUserByID($seed['userID'], true);
        self::assertSame(User::USER_STATUS_LOGIN, $dbUser['status'] ?? null);
        self::assertNotNull($manager->getSessionID());

        self::assertTrue($manager->checkUserPermission('articles', 'read', 0));
        self::assertTrue($manager->checkUserPermission('articles', 'publish', 0));
        self::assertContains($seed['groupID'], $manager->getGroupsByUser($seed['userID'], true) ?? []);
    }

    public function testContinueLoginOnNewManagerInstance(): void {
        $stack = $this->createUserCtrlStack();
        $seed = $this->seedAccount($stack['manager']);
        self::assertTrue($stack['manager']->login($seed['loginName'], $seed['plainPassword']));

        $manager2 = $this->createUserCtrlStack($stack['paths'])['manager'];
        self::assertTrue($manager2->continueLogin());
        self::assertTrue($manager2->isLoggedIn(false));
        self::assertSame($seed['userID'], $manager2->resolveUserID());
        self::assertTrue($manager2->checkUserPermission('articles', 'read', 0));
    }

    public function testLogoutClearsSession(): void {
        $stack = $this->createUserCtrlStack();
        $seed = $this->seedAccount($stack['manager']);
        $manager = $stack['manager'];

        self::assertTrue($manager->login($seed['loginName'], $seed['plainPassword']));
        $manager->logout();
        self::assertFalse($manager->isLoggedIn(false));
        self::assertNull($manager->resolveUserID());
    }

    public function testChangePasswordWhileLoggedIn(): void {
        $stack = $this->createUserCtrlStack();
        $seed = $this->seedAccount($stack['manager']);
        $manager = $stack['manager'];

        self::assertTrue($manager->login($seed['loginName'], $seed['plainPassword']));
        $newPlain = 'Changed#Pass2026';
        self::assertSame($newPlain, $manager->changePassword($newPlain, $seed['plainPassword']));

        $manager->logout();
        self::assertFalse($manager->login($seed['loginName'], $seed['plainPassword']));
        self::assertTrue($manager->login($seed['loginName'], $newPlain));
    }

    public function testManagerGroupAndPermissionIntegration(): void {
        $stack = $this->createUserCtrlStack();
        $manager = $stack['manager'];

        $userID = $manager->createUser('bob', 'Demo#Pass2026', [
            'userName' => 'Bob',
            'email' => 'bob@example.com',
        ]);
        $groupID = $manager->createUserGroup('editors', ['groupDesc' => 'Content editors']);
        self::assertTrue($manager->addUserToGroup($userID, $groupID));

        self::assertTrue($manager->setUserPermission($userID, 'article', 'read', 5));
        self::assertTrue($manager->setGroupPermission($groupID, 'article', 'write', 8));
        self::assertTrue($manager->checkUserPermission('article', 'read', 0, $userID));
        self::assertTrue($manager->checkUserPermission('article', 'write', 0, $userID));

        $readValues = $manager->getUserPermissionValue('article', 'read', $userID);
        $writeValues = $manager->getUserPermissionValue('article', 'write', $userID);
        self::assertSame(5, $readValues[0] ?? null);
        self::assertSame(8, $writeValues[$groupID] ?? null);
    }

    public function testUserRecordUsesAppKeysAndUnixDates(): void {
        $stack = $this->createUserCtrlStack();
        $user = $stack['user'];
        $hash = $stack['password']->getPasswordHash('Date#Pass1');
        $loginTs = (int) strtotime('2026-01-15 12:00:00');

        $userID = $user->createUser('dater', $hash, [
            'userName' => 'Dater',
            'email' => 'dater@example.com',
            'loginTime' => 0,
        ]);
        self::assertGreaterThanOrEqual(0, $userID);

        $rec = $user->getUserByID($userID, true);
        self::assertIsArray($rec);
        self::assertArrayHasKey('userID', $rec);
        self::assertArrayNotHasKey('user_id', $rec);
        self::assertArrayNotHasKey('csvRowID', $rec);
        self::assertSame(0, $rec['loginTime']);
        self::assertSame(0, $rec['logoutTime']);
        self::assertSame(0, $rec['lastActive']);

        self::assertTrue($user->updateUser(['loginTime' => $loginTs], $userID));
        $rec2 = $user->getUserByID($userID, true);
        self::assertSame($loginTs, $rec2['loginTime'] ?? null);

        $raw = $this->storageDb($stack['user'])->get('users', null, '*', ['user_id' => $userID]);
        self::assertIsArray($raw);
        self::assertSame('2026-01-15 12:00:00', $raw['login_time'] ?? null);
    }

    public function testGetMultiUserByIDSelectsByAppUserID(): void {
        $stack = $this->createUserCtrlStack();
        $user = $stack['user'];
        $hash = $stack['password']->getPasswordHash('x');
        $id1 = $user->createUser('multi_a', $hash, ['userName' => 'A']);
        $id2 = $user->createUser('multi_b', $hash, ['userName' => 'B']);
        $rows = $user->getMultiUserByID([$id1, $id2]);
        self::assertCount(2, $rows);
        $ids = array_column($rows, 'userID');
        self::assertContains($id1, $ids);
        self::assertContains($id2, $ids);
    }

    public function testForceLoadRestoresCachedDbEnableCache(): void {
        $stack = $this->createUserCtrlStack();
        $user = $stack['user'];
        $db = $this->storageDb($user);
        $db->enableCache = true;
        $hash = $stack['password']->getPasswordHash('x');
        $id = $user->createUser('cache_user', $hash, ['userName' => 'C']);
        $user->getUserByID($id, true);
        self::assertTrue($db->enableCache);
    }

    public function testManagerAcceptsSplitDataSources(): void {
        $stack = $this->createUserCtrlStack();
        $meow = $this->meow();
        $config = [
            'sessionVarName' => 'userctrl_create_session',
            'singleLogin' => false,
            'lifeTime' => 3600,
            'enableLog' => false,
            'passwordType' => UserManager::PASSWORD_ENCRYPTED,
        ];

        $userDb = $this->storageDb($stack['user']);
        $managerSame = new UserManager(
            $meow,
            new User($meow, $this->dataSource($meow, $userDb, 'users')),
            $stack['password'],
            new UserGroup(
                $meow,
                $this->dataSource($meow, $userDb, 'users_groups'),
                $this->dataSource($meow, $userDb, 'users_groups_link')
            ),
            new UserPerm(
                $meow,
                $this->dataSource($meow, $userDb, 'users_perm'),
                $this->dataSource($meow, $userDb, 'users_groups_perm')
            ),
            $config
        );
        self::assertSame($userDb, $this->storageDb($managerSame->userObj));
        self::assertSame($userDb, $this->storageDb($managerSame->userGroupObj, 'groups'));
        self::assertSame($userDb, $this->storageDb($managerSame->userPermObj, 'userPerms'));

        $paths = $stack['paths'];
        $groupDb = $this->createCsvDb(['group_id', 'group_name', 'group_desc'], 'g2', $paths[1]);
        $linkDb = $this->createCsvDb(['user_id', 'group_id'], 'l2', $paths[2]);
        $permDb = $this->createCsvDb(['user_id', 'item', 'permission', 'value'], 'p2', $paths[3]);
        $groupPermDb = $this->createCsvDb(['group_id', 'item', 'permission', 'value'], 'gp2', $paths[4]);

        $managerSplit = new UserManager(
            $meow,
            new User($meow, $this->dataSource($meow, $userDb, 'users')),
            $stack['password'],
            new UserGroup(
                $meow,
                $this->dataSource($meow, $groupDb, 'users_groups'),
                $this->dataSource($meow, $linkDb, 'users_groups_link')
            ),
            new UserPerm(
                $meow,
                $this->dataSource($meow, $permDb, 'users_perm'),
                $this->dataSource($meow, $groupPermDb, 'users_groups_perm')
            ),
            $config
        );
        self::assertSame($groupDb, $this->storageDb($managerSplit->userGroupObj, 'groups'));
        self::assertNotSame(
            $this->storageDb($managerSplit->userObj),
            $this->storageDb($managerSplit->userGroupObj, 'groups')
        );
    }

    private function storageDb(object $storage, string $dataSourceProp = 'users'): CachedDBInterface {
        $ds = $storage->{$dataSourceProp};
        self::assertInstanceOf(DataSource::class, $ds);
        $adapter = $ds->adapter;
        self::assertInstanceOf(CachedDBSourceAdapter::class, $adapter);
        return $adapter->db;
    }

}
