<?php
/**
 * AuthenticateTest.php - Session, API key, and JWT through authenticate()
 *
 * No credential skips when require is false. A presented method that is not
 * allowed is 401 and does not fall through. A valid API key resolves the user
 * without a browser session. Public paths skip even when require is true.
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
use Paheon\MeowBase2\DataSource\Adapter\ArraySourceAdapter;
use Paheon\MeowBase2\DataSource\Adapter\CachedDBSourceAdapter;
use Paheon\MeowBase2\DataSource\DataSource;
use Paheon\MeowBase2\HTML\Request;
use Paheon\MeowBase2\MeowBase;
use Paheon\MeowBase2\Router\RouteException;
use Paheon\MeowBase2\SysLog\SysLog;
use Paheon\MeowBase2\UserCtrl\User;
use Paheon\MeowBase2\UserCtrl\UserApiKey;
use Paheon\MeowBase2\UserCtrl\UserGroup;
use Paheon\MeowBase2\UserCtrl\UserJwt;
use Paheon\MeowBase2\UserCtrl\UserManager;
use PHPUnit\Framework\TestCase;

final class AuthenticateTest extends TestCase {

    /** @var list<string> */
    private array $tempPaths = [];

    /** @var array<string, mixed> */
    private array $serverBackup = [];

    protected function setUp(): void {
        $this->serverBackup = $_SERVER;
        UserManager::resetSharedLocalSessions();
    }

    protected function tearDown(): void {
        UserManager::resetSharedLocalSessions();
        $_SERVER = $this->serverBackup;
        foreach ($this->tempPaths as $path) {
            if (is_file($path)) {
                @unlink($path);
            }
        }
        $this->tempPaths = [];
        parent::tearDown();
    }

    public function testNoCredentialSkipsAndStaysLoggedOut(): void {
        $manager = $this->manager()['manager'];
        $manager->useException = false;
        unset($_SERVER['HTTP_AUTHORIZATION'], $_SERVER['HTTP_X_API_KEY']);

        $code = $manager->authenticate($this->request('/notes'));

        self::assertSame(RouteException::ROUTE_EXP_SKIP, $code);
        self::assertFalse($manager->isLoggedIn());
    }

    public function testBearerIsUnauthorizedWhenJwtIsRemovedEvenIfSessionIsValid(): void {
        $stack = $this->manager();
        $manager = $stack['manager'];
        $userID = $this->createUser($stack['user']);
        self::assertTrue($manager->login('ada', 'secret'));
        unset($_SERVER['HTTP_AUTHORIZATION'], $_SERVER['HTTP_X_API_KEY']);

        $allowed = ['session', 'apiKey'];
        self::assertSame(RouteException::ROUTE_EXP_SKIP, $manager->authenticate($this->request('/notes'), $allowed));

        $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer not-allowed';
        unset($_SERVER['HTTP_X_API_KEY']);
        self::assertSame(
            RouteException::ROUTE_EXP_UNAUTHORIZED,
            $manager->authenticate($this->request('/notes'), $allowed)
        );
        self::assertSame($userID, $manager->resolveUserID());
    }

    public function testValidApiKeyResolvesUserIdWithoutBrowserLogin(): void {
        $stack = $this->manager();
        $manager = $stack['manager'];
        $userID = $this->createUser($stack['user']);
        $token = $manager->issueApiKey($userID, 'ci');
        unset($_SERVER['HTTP_AUTHORIZATION']);
        $_SERVER['HTTP_X_API_KEY'] = $token;

        $code = $manager->authenticate($this->request('/notes'));

        self::assertSame(RouteException::ROUTE_EXP_SKIP, $code);
        self::assertSame($userID, $manager->resolveUserID());
    }

    public function testWrongApiKeyIsUnauthorized(): void {
        $stack = $this->manager();
        $manager = $stack['manager'];
        $this->createUser($stack['user']);
        unset($_SERVER['HTTP_AUTHORIZATION']);
        $_SERVER['HTTP_X_API_KEY'] = 'mbk_badtoken_0123456789abcdef0123456789abcdef';

        self::assertSame(
            RouteException::ROUTE_EXP_UNAUTHORIZED,
            $manager->authenticate($this->request('/notes'))
        );
    }

    public function testRequireWithoutCredentialIsUnauthorized(): void {
        $manager = $this->manager(['require' => true])['manager'];
        unset($_SERVER['HTTP_AUTHORIZATION'], $_SERVER['HTTP_X_API_KEY']);

        self::assertSame(
            RouteException::ROUTE_EXP_UNAUTHORIZED,
            $manager->authenticate($this->request('/notes'))
        );
    }

    public function testPublicLoginPathSkipsWhenRequired(): void {
        $manager = $this->manager([
            'require' => true,
            'publicPaths' => ['/login'],
        ])['manager'];
        unset($_SERVER['HTTP_AUTHORIZATION'], $_SERVER['HTTP_X_API_KEY']);

        self::assertSame(RouteException::ROUTE_EXP_SKIP, $manager->authenticate($this->request('/login')));
    }

    public function testPublicLoginTrailingSlashSkipsWhenRequired(): void {
        $manager = $this->manager([
            'require' => true,
            'publicPaths' => ['/login'],
        ])['manager'];
        unset($_SERVER['HTTP_AUTHORIZATION'], $_SERVER['HTTP_X_API_KEY']);

        self::assertSame(RouteException::ROUTE_EXP_SKIP, $manager->authenticate($this->request('/login/')));
    }

    public function testExpiredLoginLifeTimeIsUnauthorized(): void {
        $stack = $this->manager();
        $manager = $stack['manager'];
        $this->createUser($stack['user']);
        self::assertTrue($manager->login('ada', 'secret'));
        $_SESSION['userctrl_auth_session']['loginLifeTime'] = time() - 5;
        unset($_SERVER['HTTP_AUTHORIZATION'], $_SERVER['HTTP_X_API_KEY']);

        self::assertSame(
            RouteException::ROUTE_EXP_UNAUTHORIZED,
            $manager->authenticate($this->request('/notes'))
        );
        self::assertTrue($_SESSION['userctrl_auth_session']['login'] ?? false);
    }

    public function testSingleLoginRejectsDifferentSessionId(): void {
        $stack = $this->manager([], ['singleLogin' => true]);
        $manager = $stack['manager'];
        $userID = $this->createUser($stack['user']);
        self::assertTrue($manager->login('ada', 'secret'));
        self::assertTrue($stack['user']->updateUser(['sessionID' => 'other-session'], $userID));
        unset($_SERVER['HTTP_AUTHORIZATION'], $_SERVER['HTTP_X_API_KEY']);

        self::assertSame(
            RouteException::ROUTE_EXP_UNAUTHORIZED,
            $manager->authenticate($this->request('/notes'))
        );
        self::assertTrue($_SESSION['userctrl_auth_session']['login'] ?? false);
    }

    public function testApiKeyWithGroupAndSingleLoginKeepsUser(): void {
        $stack = $this->manager([], ['singleLogin' => true], true);
        $manager = $stack['manager'];
        $userID = $this->createUser($stack['user']);
        $token = $manager->issueApiKey($userID, 'ci');
        unset($_SERVER['HTTP_AUTHORIZATION']);
        $_SERVER['HTTP_X_API_KEY'] = $token;

        $code = $manager->authenticate($this->request('/notes'));

        self::assertSame(RouteException::ROUTE_EXP_SKIP, $code);
        self::assertSame($userID, $manager->resolveUserID());
        self::assertIsArray($manager->user);
        self::assertSame($userID, (int) $manager->user['userID']);
    }

    /**
     * @param array<string, mixed> $auth
     * @param array<string, mixed> $config
     * @return array{manager: UserManager, user: User}
     */
    private function manager(array $auth = [], array $config = [], bool $withGroup = false): array {
        $meow = $this->meow();
        $userDb = $this->userDb();
        $user = new User($meow, new DataSource($meow, new CachedDBSourceAdapter($userDb, 'users')));
        $keys = new UserApiKey($meow, new DataSource($meow, new ArraySourceAdapter([]), $this->apiKeySchema()));
        $jwt = new UserJwt(
            $meow,
            new DataSource($meow, new ArraySourceAdapter([]), $this->jwtSchema()),
            'test-secret-0123456789abcdef0123456789abcdef'
        );
        $auth = array_merge([
            'methods' => ['session', 'apiKey', 'jwt'],
            'require' => false,
        ], $auth);

        $group = null;
        if ($withGroup) {
            $group = new UserGroup(
                $meow,
                new DataSource($meow, new ArraySourceAdapter([])),
                new DataSource($meow, new ArraySourceAdapter([]))
            );
        }
        $manager = new UserManager($meow, $user, null, $group, null, array_merge([
            'sessionVarName' => 'userctrl_auth_session',
            'singleLogin' => false,
            'enableLog' => false,
            'passwordType' => UserManager::PASSWORD_PLAIN,
            'auth' => $auth,
        ], $config), 'system', $keys, $jwt);
        return ['manager' => $manager, 'user' => $user];
    }

    private function createUser(User $user): int {
        $userID = $user->createUser('ada', 'secret', [
            'userName' => 'Ada',
            'email' => 'ada@test.local',
        ]);
        self::assertGreaterThanOrEqual(0, $userID);
        return $userID;
    }

    private function request(string $path): Request {
        $_SERVER['REQUEST_SCHEME'] = 'http';
        $_SERVER['HTTP_HOST'] = 'localhost';
        $_SERVER['SERVER_PORT'] = '80';
        $_SERVER['REQUEST_URI'] = $path;
        $_SERVER['QUERY_STRING'] = '';
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
        return new Request();
    }

    private function meow(): MeowBase {
        $container = new Container();
        return new MeowBase($container, $container->get(Config::class), ['checkUpdate' => true], false);
    }

    private function userDb(): CachedDBInterface {
        $columns = [
            'user_id', 'user_name', 'login_name', 'password', 'email', 'status',
            'login_time', 'logout_time', 'last_active', 'session_id',
        ];
        $path = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'auth-users-' . uniqid('', true) . '.csv';
        $this->tempPaths[] = $path;
        $db = CachedDBFactory::create([
            'engine' => CachedDBFactory::ENGINE_CSV,
            'enableCache' => false,
            'csv' => [
                'path' => $path,
                'header' => $columns,
            ],
        ], CacheFactory::create($this->arrayCacheConfig()), new SysLog(sys_get_temp_dir(), SysLog::DEBUG));
        $db->create('users', $columns);
        return $db;
    }

    /**
     * @return array<string, mixed>
     */
    private function arrayCacheConfig(): array {
        return [
            'enable' => true,
            'lifeTime' => 3600,
            'adapter' => Cache::ADAPTER_ARRAY,
            'siteID' => 'authenticate-test',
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

    /**
     * @return array<string, array<string, mixed>>
     */
    private function apiKeySchema(): array {
        return [
            'keyID'   => ['source' => 'key_id', 'type' => 'int', 'readonly' => true],
            'userID'  => ['source' => 'user_id', 'type' => 'int'],
            'name'    => ['type' => 'string'],
            'prefix'  => ['type' => 'string'],
            'keyHash' => ['source' => 'key_hash', 'type' => 'string'],
            'expires' => ['type' => 'int'],
            'revoked' => ['type' => 'int'],
            'created' => ['type' => 'int'],
        ];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function jwtSchema(): array {
        return [
            'jti'     => ['type' => 'string'],
            'userID'  => ['source' => 'user_id', 'type' => 'int'],
            'expires' => ['type' => 'int'],
        ];
    }
}
