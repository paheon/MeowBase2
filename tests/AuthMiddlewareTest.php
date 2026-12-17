<?php
/**
 * AuthMiddlewareTest.php - Route auth hop and the built-in security list
 *
 * A route method list intersects the site list. Permission failure is 403.
 * buildSecurityChain registers CORS, rate limit, body limits, then auth.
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
use Paheon\MeowBase2\Controller\Controller;
use Paheon\MeowBase2\DataSource\Adapter\ArraySourceAdapter;
use Paheon\MeowBase2\DataSource\Adapter\CachedDBSourceAdapter;
use Paheon\MeowBase2\DataSource\DataSource;
use Paheon\MeowBase2\HTML\Response;
use Paheon\MeowBase2\MeowBase;
use Paheon\MeowBase2\Router\Middleware;
use Paheon\MeowBase2\Router\Middleware\AuthMiddleware;
use Paheon\MeowBase2\Router\Middleware\CorsMiddleware;
use Paheon\MeowBase2\Router\Middleware\RateLimitMiddleware;
use Paheon\MeowBase2\Router\Middleware\RequestConstraintMiddleware;
use Paheon\MeowBase2\Router\RouteException;
use Paheon\MeowBase2\Router\Router;
use Paheon\MeowBase2\SysLog\SysLog;
use Paheon\MeowBase2\UserCtrl\User;
use Paheon\MeowBase2\UserCtrl\UserApiKey;
use Paheon\MeowBase2\UserCtrl\UserJwt;
use Paheon\MeowBase2\UserCtrl\UserManager;
use PHPUnit\Framework\TestCase;

final class DenyPermManager extends UserManager {
    public function checkUserPermission(string $item, string $permission, string|int $level = 0, ?int $userID = null): bool {
        return false;
    }
}

final class AuthLeafController extends Controller {
    public function run(): Response {
        return $this->meow->response;
    }
}

final class AuthMiddlewareTest extends TestCase {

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

    public function testRouteApiKeyListRejectsJwtAndAcceptsApiKey(): void {
        $built = $this->account(true);
        $manager = $built['manager'];
        $token = $manager->issueApiKey($built['userID'], 'ci');
        $jwt = $manager->issueJwt($built['userID']);
        $middleware = new AuthMiddleware($built['meow'], $this->leaf($built['meow']), $manager, ['apiKey']);

        $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $jwt;
        unset($_SERVER['HTTP_X_API_KEY']);
        self::assertSame(RouteException::ROUTE_EXP_UNAUTHORIZED, $middleware->handle('/notes'));

        unset($_SERVER['HTTP_AUTHORIZATION']);
        $_SERVER['HTTP_X_API_KEY'] = $token;
        $result = $middleware->handle('/notes');
        self::assertIsArray($result);
        self::assertSame(AuthLeafController::class, $result['controller']);
    }

    public function testDeniedPermissionReturnsProhibited(): void {
        $built = $this->account(true, DenyPermManager::class);
        $manager = $built['manager'];
        $token = $manager->issueApiKey($built['userID'], 'ci');
        $middleware = new AuthMiddleware(
            $built['meow'],
            $this->leaf($built['meow']),
            $manager,
            ['apiKey'],
            ['item' => 'notes', 'permission' => 'read', 'level' => 1]
        );
        unset($_SERVER['HTTP_AUTHORIZATION']);
        $_SERVER['HTTP_X_API_KEY'] = $token;

        self::assertSame(RouteException::ROUTE_EXP_PROHITBITED, $middleware->handle('/notes'));
    }

    public function testBuildSecurityChainOrdersCorsRateLimitBodyThenAuth(): void {
        $_SERVER['REQUEST_SCHEME'] = 'http';
        $_SERVER['HTTP_HOST'] = 'localhost';
        $_SERVER['SERVER_PORT'] = '80';
        $_SERVER['REQUEST_URI'] = '/notes';
        $_SERVER['QUERY_STRING'] = '';
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
        $meow = $this->meow(true);
        $meow->config->data['Router']['cors']['origins'] = ['https://app.example'];
        $meow->config->data['Router']['body'] = ['maxBytes' => 2048, 'requireJson' => true];
        $router = new Router($meow, ['cacheEnable' => false]);
        $users = $this->account(false)['manager'];

        $router->buildSecurityChain($users);
        $withAuth = $router->securityChain;
        self::assertSame([
            CorsMiddleware::class,
            RateLimitMiddleware::class,
            RequestConstraintMiddleware::class,
            AuthMiddleware::class,
        ], array_map(static fn (object $hop): string => $hop::class, $withAuth));
        self::assertSame(['https://app.example'], $withAuth[0]->origins);
        self::assertSame(
            (int) $meow->config->data['Router']['ratelimit']['limit'],
            $withAuth[1]->limit
        );
        self::assertSame(
            (int) $meow->config->data['Router']['ratelimit']['window'],
            $withAuth[1]->window
        );
        self::assertSame(2048, $withAuth[2]->maxBytes);
        self::assertTrue($withAuth[2]->requireJson);
        self::assertNull($withAuth[3]->methods);

        $router->registerSecurity(new CorsMiddleware($meow, ['https://extra.example'], ['GET'], ['Accept']));
        unset($meow->config->data['Router']['cors'], $meow->config->data['Router']['body']);
        $router->buildSecurityChain(null);
        $replaced = $router->securityChain;
        self::assertSame([
            CorsMiddleware::class,
            RateLimitMiddleware::class,
            RequestConstraintMiddleware::class,
        ], array_map(static fn (object $hop): string => $hop::class, $replaced));
        self::assertSame([], $replaced[0]->origins);
        self::assertSame(['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'], $replaced[0]->methods);
        self::assertSame(['Authorization', 'Content-Type', 'X-Api-Key'], $replaced[0]->headers);
        self::assertSame(1048576, $replaced[2]->maxBytes);
        self::assertFalse($replaced[2]->requireJson);
    }

    private function leaf(MeowBase $meow): Middleware {
        return new class($meow) extends Middleware {
            public function handle(string $relUrl = ''): int|array {
                return [
                    'controller' => AuthLeafController::class,
                    'method' => 'run',
                    'routeInfo' => [],
                ];
            }
        };
    }

    /**
     * @param class-string<UserManager> $managerClass
     * @return array{meow: MeowBase, manager: UserManager, userID: int}
     */
    private function account(bool $web, string $managerClass = UserManager::class): array {
        $meow = $this->meow($web);
        $user = new User($meow, new DataSource($meow, new CachedDBSourceAdapter($this->userDb(), 'users')));
        $keys = new UserApiKey($meow, new DataSource($meow, new ArraySourceAdapter([]), $this->apiKeySchema()));
        $jwt = new UserJwt(
            $meow,
            new DataSource($meow, new ArraySourceAdapter([]), $this->jwtSchema()),
            'test-secret-0123456789abcdef0123456789abcdef'
        );
        $manager = new $managerClass($meow, $user, null, null, null, [
            'sessionVarName' => 'userctrl_auth_session',
            'singleLogin' => false,
            'enableLog' => false,
            'passwordType' => UserManager::PASSWORD_PLAIN,
            'auth' => [
                'methods' => ['session', 'apiKey', 'jwt'],
                'require' => false,
            ],
        ], 'system', $keys, $jwt);
        $userID = $user->createUser('ada', 'secret', [
            'userName' => 'Ada',
            'email' => 'ada@test.local',
        ]);
        self::assertGreaterThanOrEqual(0, $userID);
        return ['meow' => $meow, 'manager' => $manager, 'userID' => $userID];
    }

    private function meow(bool $web): MeowBase {
        $_SERVER['REQUEST_SCHEME'] = 'http';
        $_SERVER['HTTP_HOST'] = 'localhost';
        $_SERVER['SERVER_PORT'] = '80';
        $_SERVER['REQUEST_URI'] = '/notes';
        $_SERVER['QUERY_STRING'] = '';
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
        $container = new Container();
        return new MeowBase($container, $container->get(Config::class), ['checkUpdate' => true], $web);
    }

    private function userDb(): CachedDBInterface {
        $columns = [
            'user_id', 'user_name', 'login_name', 'password', 'email', 'status',
            'login_time', 'logout_time', 'last_active', 'session_id',
        ];
        $path = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'auth-mw-users-' . uniqid('', true) . '.csv';
        $this->tempPaths[] = $path;
        $db = CachedDBFactory::create([
            'engine' => CachedDBFactory::ENGINE_CSV,
            'enableCache' => false,
            'csv' => [
                'path' => $path,
                'header' => $columns,
            ],
        ], CacheFactory::create([
            'enable' => true,
            'lifeTime' => 3600,
            'adapter' => Cache::ADAPTER_ARRAY,
            'siteID' => 'auth-middleware-test',
            'adapterList' => [
                'array' => [
                    'defaultLifetime' => 3600,
                    'storeSerialized' => true,
                    'maxLifetime' => 0,
                    'maxItems' => 0,
                ],
            ],
        ]), new SysLog(sys_get_temp_dir(), SysLog::DEBUG));
        $db->create('users', $columns);
        return $db;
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
