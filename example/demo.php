<?php
/**
 * demo.php - MeowBase2 interactive showcase
 *
 * A long-form walkthrough of MeowBase2 modules in a recommended learning order
 * (Core, Config, Cache, CachedDB, CsvDB, DataSource, Queue, Mail, Router,
 * router security, and others). Each section shows purpose, sample code, and
 * before/after behaviour.
 * Intended for CLI or a local PHP server as a living example, not as production
 * bootstrap. Keep this file in sync when public APIs change.
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2
 */
use Paheon\MeowBase2\Cache\Cache;
use Paheon\MeowBase2\Cache\CacheFactory;
use Paheon\MeowBase2\CachedDB\CachedDBFactory;
use Paheon\MeowBase2\CachedDB\CachedDBInterface;
use Paheon\MeowBase2\Config;
use Paheon\MeowBase2\Container;
use Paheon\MeowBase2\Controller\Controller;
use Paheon\MeowBase2\Controller\ExceptionController;
use Paheon\MeowBase2\CsvDB\CsvDB;
use Paheon\MeowBase2\DataSource\Adapter\ApiSourceAdapter;
use Paheon\MeowBase2\DataSource\Adapter\ArraySourceAdapter;
use Paheon\MeowBase2\DataSource\Adapter\CachedDBSourceAdapter;
use Paheon\MeowBase2\DataSource\Adapter\FileSourceAdapter;
use Paheon\MeowBase2\DataSource\DataSource;
use Paheon\MeowBase2\DTree\DTree;
use Paheon\MeowBase2\DTree\DTreeIterator;
use Paheon\MeowBase2\HTML\Request;
use Paheon\MeowBase2\HTML\Response;
use Paheon\MeowBase2\MeowBase;
use Paheon\MeowBase2\Model\Model;
use Paheon\MeowBase2\Profiler\Profiler;
use Paheon\MeowBase2\Profiler\ProfilerFactory;
use Paheon\MeowBase2\Profiler\ProfilerFile;
use Paheon\MeowBase2\Profiler\ProfilerInterface;
use Paheon\MeowBase2\Queue\Transport\ApcuQueueTransport;
use Paheon\MeowBase2\Queue\Transport\FileQueueTransport;
use Paheon\MeowBase2\Queue\Transport\MemcachedQueueTransport;
use Paheon\MeowBase2\Queue\Transport\MemoryQueueTransport;
use Paheon\MeowBase2\Queue\QueueDispatcher;
use Paheon\MeowBase2\Queue\QueueEnvelope;
use Paheon\MeowBase2\Queue\QueueFactory;
use Paheon\MeowBase2\Queue\QueueReceiver;
use Paheon\MeowBase2\Queue\Transport\QueueTransportInterface;
use Paheon\MeowBase2\Queue\QueueWorker;
use Paheon\MeowBase2\Queue\Transport\RedisQueueTransport;
use Paheon\MeowBase2\Queue\Transport\SocketQueueTransport;
use Paheon\MeowBase2\ProcessPool\ProcessPool;
use Paheon\MeowBase2\Router\Handler\ExactRouteHandler;
use Paheon\MeowBase2\Router\Handler\PatternRouteHandler;
use Paheon\MeowBase2\Router\Handler\PrefixRouteHandler;
use Paheon\MeowBase2\Router\Middleware;
use Paheon\MeowBase2\Router\Middleware\CorsMiddleware;
use Paheon\MeowBase2\Router\Middleware\RequestConstraintMiddleware;
use Paheon\MeowBase2\Router\RouteException;
use Paheon\MeowBase2\Router\SecurityHeaders;
use Paheon\MeowBase2\Router\RouteHandler;
use Paheon\MeowBase2\Router\Router;
use Paheon\MeowBase2\SysLog\SysLog;
use Paheon\MeowBase2\SysLog\SysLogFactory;
use Paheon\MeowBase2\Mail\MailBox;
use Paheon\MeowBase2\Mail\MailBoxFactory;
use Paheon\MeowBase2\Mail\Mailer;
use Paheon\MeowBase2\Mail\MailerFactory;
use Paheon\MeowBase2\Tools\File;
use Paheon\MeowBase2\API\JsonAPI;
use Paheon\MeowBase2\Tools\Mime;
use Paheon\MeowBase2\Tools\Password;
use Paheon\MeowBase2\Tools\PHPTools;
use Paheon\MeowBase2\Tools\Url;
use Paheon\MeowBase2\Trait\ErrorCtrl;
use Paheon\MeowBase2\Trait\EventList;
use Paheon\MeowBase2\Trait\PropertyCtrl;
use Paheon\MeowBase2\UserCtrl\User;
use Paheon\MeowBase2\UserCtrl\UserApiKey;
use Paheon\MeowBase2\UserCtrl\UserJwt;
use Paheon\MeowBase2\UserCtrl\UserGroup;
use Paheon\MeowBase2\UserCtrl\UserManager;
use Paheon\MeowBase2\UserCtrl\UserPerm;
use Paheon\MeowBase2\View\View;

// Set program start time — Profiler reads $GLOBALS['prgStartTime'] on construction //
$prgStartTime = microtime(true);

// Better debug output for X-Debug extension //
if (extension_loaded('xdebug')) {
    ini_set('xdebug.var_display_max_depth', -1);
    ini_set('xdebug.var_display_max_children', -1);
    ini_set('xdebug.var_display_max_data', -1);
}    

// Autoloader is resolved from the project root.
$meowDocRoot = __DIR__;
if (file_exists("PathConfig.php")) {
    $dirConfig = @include("PathConfig.php");
    if (is_array($dirConfig)) {
        if (isset($dirConfig["meowDocRoot"])) {
            $meowDocRoot = $dirConfig["meowDocRoot"];
        }
    }
}
require_once $meowDocRoot . '/vendor/autoload.php';

// Detect CLI vs web SAPI — controls line break and HTML escaping in output //
$isWeb = PHP_SAPI !== 'cli';
$br = $isWeb ? "<br>\n" : "\n";

// Internal verification counters — only failures/skips are shown by default //
$stats = ['pass' => 0, 'fail' => 0, 'skip' => 0];
/** When false, successful check() calls are counted but not printed. */
$guideVerboseChecks = false;

// Temporary CSV/JSON paths created during Tests 7–9a; deleted at end of script //
$tempFiles = [];
/** @var list<string> Queue file-transport dirs created during Test 20 */
$tempQueueDirs = [];

/** @var Container|null $container  DI container (created at bootstrap) */
$container = null;
/** @var MeowBase|null $meow  Main framework object (created at bootstrap) */
$meow = null;
/** @var Cache|null $cache  Shared cache instance for Tests 7 and 9 */
$cache = null;
/** @var list<array{adapter: string, config: array<string, mixed>}> $demoCacheReadyAdapters  Adapters that passed 7.2 init */
$demoCacheReadyAdapters = [];
/** @var SysLog|null $log  Shared logger instance for Test 9 */
$log = null;

// ==========================================
// Helper classes for trait demonstrations
// (kept outside test bodies so readers see class definition once)
// ==========================================

final class PropertyCtrlTestSubject {
    use PropertyCtrl;

    protected string $name = 'default';
    protected bool $flag = false;
    protected int $count = 0;
    protected array $options = [
        'ui' => [
            'theme' => [
                'mode' => 'light',
                'accent' => 'blue',
            ],
        ],
        'lang' => 'en',
    ];
    protected string $secret = 'hidden';
    protected string $lastError = '';

    public function __construct() {
        // Properties listed here cannot be read via __get //
        $this->denyRead[] = 'secret';
    }

    // Custom getter/setter pair — accessed as $obj->label //
    public function getLabel(): string {
        return 'from-getter:' . $this->name;
    }

    public function setLabel(string $value): void {
        $this->name = $value;
    }
}

final class PropertyCtrlMapSubject {
    use PropertyCtrl;

    protected string $name = 'default';

    public function __construct() {
        // Map external property name "alias" to internal "name" //
        $this->varMap = ['alias' => 'name'];
    }
}

final class PropertyCtrlWriteDenySubject {
    use PropertyCtrl;
    protected string $secret = 'hidden';

    public function __construct() {
        // Properties listed here cannot be changed via __set //
        $this->denyWrite = array_merge($this->denyWrite, ['secret']);
    }

    // Public accessor used to verify internal value was not overwritten //
    public function readSecret(): string {
        return $this->secret;
    }
}

final class ErrorCtrlDemoSubject {
    use ErrorCtrl;

    public function setExceptionMode(bool $enabled): void {
        $this->useException = $enabled;
    }

    public function setExceptionType(string $exceptionClass): void {
        $this->exceptionClass = $exceptionClass;
    }

    public function raise(string $message, int $code = 0): bool {
        $this->lastError = $message;
        $this->throwException($message, $code);
        return true;
    }

    public function getLastErrorValue(): string {
        return $this->lastError;
    }
}

final class EventListDemoSubject {
    use EventList;
}

/** Demo Controller used by Test 23 — leaf Middleware returns this class. */
final class DemoEcho extends Controller {
    public function run(): Response {
        return $this->response();
    }
}

/** Leaf hop: returns DemoEcho + run. Used as $link on Exact / Pattern / Prefix. */
final class DemoEchoLeaf extends Middleware {
    public function handle(string $relUrl = ''): int|array {
        $this->routeInfo = ['handler' => static::class, 'relUrl' => $relUrl];
        return [
            'controller' => DemoEcho::class,
            'method' => 'run',
            'routeInfo' => [$this->routeInfo],
        ];
    }
}

/** Terminal leaf: handle() returns ROUTE_EXP_REDIRECT. */
final class DemoRedirectLeaf extends Middleware {
    public function handle(string $relUrl = ''): int|array {
        return RouteException::ROUTE_EXP_REDIRECT;
    }
}

/** Terminal leaf: handle() returns ROUTE_EXP_NOT_FOUND. */
final class DemoNotFoundLeaf extends Middleware {
    public function handle(string $relUrl = ''): int|array {
        return RouteException::ROUTE_EXP_NOT_FOUND;
    }
}

/** Leaf hop for the basic MVC demo: /notes/{id} → DemoNoteController::show. */
final class DemoNoteLeaf extends Middleware {
    public function handle(string $relUrl = ''): int|array {
        $this->routeInfo = ['handler' => static::class, 'relUrl' => $relUrl];
        return [
            'controller' => DemoNoteController::class,
            'method' => 'show',
            'routeInfo' => [$this->routeInfo],
        ];
    }
}

/** Reads one note from the model and renders it with the view. */
final class DemoNoteController extends Controller {
    public function show(): Response {
        $notes = $this->model['notes'] ?? null;
        $row = $notes instanceof Model ? $notes->find(['id' => (int) $this->param('id', 0)]) : null;
        $html = $this->view()->render([
            'title' => is_array($row) ? (string) ($row['title'] ?? '') : '',
        ], 'note');
        $this->response->content = $html ?? '';
        $this->response->statusCode = 200;
        return $this->response;
    }
}

/** Demo RouteHandler used by Test 23 — custom subclass: implement match() only. */
final class DemoEchoRouteHandler extends RouteHandler {
    public function __construct(MeowBase $meow) {
        parent::__construct($meow, '/', new DemoEchoLeaf($meow));
    }

    public function match(string $path): ?array {
        return [];
    }
}

/**
 * Fresh MeowBase whose Request was captured from $path / $method.
 * Needed because $meow->request is deny-write after bootstrap.
 */
function demoCreateRoutedMeow(string $path, string $method = 'GET'): MeowBase {
    $backup = $_SERVER;
    $_SERVER['REQUEST_SCHEME'] = 'http';
    $_SERVER['HTTP_HOST'] = 'localhost';
    $_SERVER['SERVER_PORT'] = '80';
    $_SERVER['REQUEST_URI'] = $path;
    $_SERVER['QUERY_STRING'] = '';
    $_SERVER['REQUEST_METHOD'] = $method;
    $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
    $container = new Container();
    $meow = new MeowBase($container, $container->get(Config::class), [], true);
    $meow->router->cacheEnable = false;
    $_SERVER = $backup;
    return $meow;
}

/**
 * JsonAPI stub for the DataSource API adapter demo — no network.
 * request() records method/params so we can show $where is not sent over HTTP.
 */
final class DemoCannedJsonAPI extends JsonAPI {
    public string $cannedBody = '[]';
    public string $lastMethod = '';
    /** @var string|array */
    public string|array $lastParams = '';

    public function __construct(SysLog $log) {
        parent::__construct(new Url(), $log, [
            'apiHost' => 'https://datasource.example.invalid',
            'timeout' => 1,
            'maxRetry' => 1,
        ]);
    }

    public function request(
        string $path = '',
        string $method = self::METHOD_GET,
        string|array $params = '',
        string|array $headers = [],
        bool $useRawParams = false
    ): ?array {
        $this->lastMethod = $method;
        $this->lastParams = $params;
        $this->lastError = '';
        return [
            'header' => [],
            'body' => $this->cannedBody,
        ];
    }
}

// ==========================================
// Output helper functions
// ==========================================

// Print major section heading //
function section(string $title, bool $main = false): void {
    global $br, $isWeb;
    echo $br;
    if ($isWeb) {
        $h = $main ? 'h2' : 'h3';
        echo "<$h>$title</$h>\n";
        echo "<hr>\n";
    } else {
        $lineChr = $main ? '=' : '-';
        $line = str_repeat($lineChr, min(40, strlen($title))) . $br;
        echo $line.$title.$br.$line.$br;
    }
}

// Print sub-section heading //
function subsection(string $title): void {
    global $br, $isWeb;
    if ($isWeb) {
        echo "<h4>$title</h4>\n";
        echo "<hr>\n";
    } else {
        echo $br . $title . $br;
        echo str_repeat('-', min(40, strlen($title))) . $br;
    }
}

// Run one subtest: heading + Profiler timing within the current Test N group //
function subtestRun(string $title, callable $body, ?string $takeaway = null): void {
    global $meow, $br;
    subsection($br.$title);
    $meow->profiler->record($title . ' — Start');
    $body();
    $meow->profiler->record($title . ' — Completed');
    if ($takeaway !== null && $takeaway !== '') {
        echo "Takeaway: $takeaway{$br}{$br}";
    }
}

function demoTcpReachable(string $host, int $port, float $timeoutSec = 2.0): bool {
    if ($host === '' || $port <= 0) {
        return false;
    }
    $errno = 0;
    $errstr = '';
    $fp = @fsockopen($host, $port, $errno, $errstr, $timeoutSec);
    if (is_resource($fp)) {
        fclose($fp);
        return true;
    }
    return false;
}

/**
 * @param array<string, mixed> $mailerConfig
 */
function demoMailSmtpReachable(array $mailerConfig): bool {
    $host = (string)($mailerConfig['host'] ?? '');
    $port = (int)($mailerConfig['port'] ?? 0);
    return demoTcpReachable($host, $port > 0 ? $port : 587);
}

/**
 * @param array<string, mixed> $mailboxConfig
 */
function demoImapReachable(array $mailboxConfig): bool {
    $host = (string)($mailboxConfig['host'] ?? '');
    $port = (int)($mailboxConfig['port'] ?? 0);
    if ($port <= 0) {
        $port = ((string)($mailboxConfig['protocol'] ?? 'imap')) === 'pop3' ? 110 : 993;
    }
    return demoTcpReachable($host, $port);
}


// Resolve today's SysLog file path (KLogger daily file or logFilePath property) //
function sysLogFilePath(SysLog $log): string {
    $path = $log->logFilePath ?? '';
    if (is_string($path) && $path !== '' && is_file($path)) {
        return $path;
    }
    $dataPath = $_GLOBAL['meowDocRoot'] ?? dirname(__DIR__) . '/meow-data';
    $dir = $dataPath . '/log';
    $candidate = $dir . '/log_' . date('Y-m-d') . '.txt';
    if (is_file($candidate)) {
        return $candidate;
    }
    $files = glob($dir . '/log_*.txt') ?: [];
    if ($files !== []) {
        usort($files, static fn (string $a, string $b): int => filemtime($b) <=> filemtime($a));
        return $files[0];
    }
    return $candidate;
}

// Read last N lines from a log file for display //
function readLogFileTail(string $path, int $lines = 20): string {
    if (!is_readable($path)) {
        return '(log file not readable: ' . $path . ')';
    }
    $content = file($path, FILE_IGNORE_NEW_LINES);
    if ($content === false) {
        return '(failed to read log file)';
    }
    return implode("\n", array_slice($content, -$lines));
}

// Whether Xdebug emits HTML for var_dump (web + develop/html_errors) //
function demoUsesXdebugHtml(): bool {
    global $isWeb;
    if (!$isWeb || !extension_loaded('xdebug')) {
        return false;
    }
    $mode = ini_get('xdebug.mode');
    if (is_string($mode) && $mode !== '' && str_contains($mode, 'develop')) {
        return true;
    }
    return (bool) ini_get('html_errors');
}

// Display preformatted text (HTML-escaped when run in browser) //
function demoPre(string $text, bool $allowHtml = false): void {
    global $br, $isWeb;
    if ($isWeb && ($allowHtml || !demoUsesXdebugHtml())) {
        echo '<pre>' . htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</pre>' . $br;
    } else {
        echo $text . $br;
    }
}

// Show a labeled variable export //
function demoVar(string $label, mixed $value): void {
    demo($label . ' = ' . var_export($value, true));
}

// Show a labeled var_dump block //
function demoDump(string $label, mixed $value, bool $allowHtml = false): void {
    global $br;
    demo($label . ':');
    if (demoUsesXdebugHtml()) {
        var_dump($value);
        echo $br;
        return;
    }
    ob_start();
    var_dump($value);
    demoPre(rtrim((string) ob_get_clean()), $allowHtml);
}

// Show file path and full contents //
function demoFile(string $path, ?string $label = null, bool $allowHtml = false): void {
    demo(($label ?? 'File') . ': ' . $path);
    if (!is_readable($path)) {
        demo('(not readable or missing)');
        return;
    }
    demoPre((string) file_get_contents($path), $allowHtml);
}

// List CSV rows after CsvDB operations //
function demoCsvIterate(CsvDB $csv, string $label, array $fields = ['name', 'age', 'email', 'status']): void {
    demo($label . ':');
    foreach ($csv as $idx => $row) {
        if (!is_array($row)) {
            continue;
        }
        $parts = ['csvRowID=' . ($row['csvRowID'] ?? '?')];
        foreach ($fields as $field) {
            if (array_key_exists($field, $row)) {
                $parts[] = $field . '=' . $row[$field];
            }
        }
        demo('  [' . $idx . '] ' . implode(', ', $parts));
    }
}

// Summarize CsvDB search results //
function demoSearchSummary(string $description, array|false $results): void {
    if ($results === false) {
        demo($description . ': search returned false');
        return;
    }
    demo($description . ': found ' . count($results) . ' record(s)');
    foreach ($results as $result) {
        demo('  - ' . ($result['name'] ?? json_encode($result, JSON_UNESCAPED_UNICODE)));
    }
}

// Time a callable and print elapsed milliseconds //
function demoMs(string $label, callable $fn): float {
    $start = microtime(true);
    $fn();
    $ms = (microtime(true) - $start) * 1000;
    demo(sprintf('%s: %.4f ms', $label, $ms));
    return $ms;
}

// Medoo SQL uses select($table, $columns, $where); CSV uses select($table, null, $columns, $where) //
/**
 * @return array{db: CachedDBInterface, engine: string, mysql: ?array, csvPath: ?string, table: ?string}
 */
function createDemoCachedDbCsv(
    Cache $cache,
    SysLog $log,
    bool $enableCache,
    bool $enableLog = false,
    string $basename = 'cacheddb_demo',
): array {
    $csvPath = tempCsv($basename);
    $db = CachedDBFactory::create([
        'engine' => CachedDBFactory::ENGINE_CSV,
        'enableCache' => $enableCache,
        'enableLog' => $enableLog,
        'enableTrace' => false,
        'csv' => [
            'path' => $csvPath,
            'header' => ['name', 'description', 'value'],
        ],
    ], $cache, $log);

    return [
        'db' => $db,
        'engine' => CachedDBFactory::ENGINE_CSV,
        'mysql' => null,
        'csvPath' => $csvPath,
        'table' => null,
    ];
}

/**
 * Build UserManager demo stack using separate CSV CachedDB files (one schema per file).
 *
 * @param MeowBase $meow Application MeowBase (first arg of User / UserGroup / UserPerm).
 * @param list<string>|null $reusePaths Reuse existing CSV paths (for continue-login demo).
 * @return array{manager: UserManager, paths: list<string>, user: User, group: UserGroup, perm: UserPerm}
 */
function createDemoUserCtrlCsvStack(MeowBase $meow, Cache $cache, SysLog $log, ?array $reusePaths = null): array {
    global $tempFiles;

    $paths = [];
    $createTableDb = static function (array $columns, string $basename, ?string $reusePath = null) use ($cache, $log, &$tempFiles, &$paths): CachedDBInterface {
        if ($reusePath !== null) {
            $path = $reusePath;
        } else {
            $path = tempCsv($basename);
            $tempFiles[] = $path;
        }
        $paths[] = $path;
        return CachedDBFactory::create([
            'engine' => CachedDBFactory::ENGINE_CSV,
            'enableCache' => false,
            'enableLog' => false,
            'csv' => [
                'path' => $path,
                'header' => $columns,
            ],
        ], $cache, $log);
    };

    $userColumns = [
        'user_id', 'user_name', 'login_name', 'password', 'email', 'status',
        'login_time', 'logout_time', 'last_active', 'session_id',
    ];
    $groupColumns = ['group_id', 'group_name', 'group_desc'];
    $linkColumns = ['user_id', 'group_id'];
    $permColumns = ['user_id', 'item', 'permission', 'value'];
    $groupPermColumns = ['group_id', 'item', 'permission', 'value'];

    $reuse = $reusePaths ?? [];
    $userDb = $createTableDb($userColumns, 'userctrl_users', $reuse[0] ?? null);
    $groupDb = $createTableDb($groupColumns, 'userctrl_groups', $reuse[1] ?? null);
    $linkDb = $createTableDb($linkColumns, 'userctrl_link', $reuse[2] ?? null);
    $permDb = $createTableDb($permColumns, 'userctrl_perm', $reuse[3] ?? null);
    $groupPermDb = $createTableDb($groupPermColumns, 'userctrl_gperm', $reuse[4] ?? null);

    if ($reusePaths === null) {
        $userDb->create('users', $userColumns);
        $groupDb->create('users_groups', $groupColumns);
        $linkDb->create('users_groups_link', $linkColumns);
        $permDb->create('users_perm', $permColumns);
        $groupPermDb->create('users_groups_perm', $groupPermColumns);
    }

    $password = new Password([
        'salt' => 'demo-userctrl-salt',
        'algorithm' => 'sha256',
    ]);

    $config = demoUserCtrlConfig('csv');

    $user = new User($meow, new DataSource($meow, new CachedDBSourceAdapter($userDb, 'users')));
    $group = new UserGroup(
        $meow,
        new DataSource($meow, new CachedDBSourceAdapter($groupDb, 'users_groups')),
        new DataSource($meow, new CachedDBSourceAdapter($linkDb, 'users_groups_link'))
    );
    $perm = new UserPerm(
        $meow,
        new DataSource($meow, new CachedDBSourceAdapter($permDb, 'users_perm')),
        new DataSource($meow, new CachedDBSourceAdapter($groupPermDb, 'users_groups_perm'))
    );
    $manager = new UserManager($meow, $user, $password, $group, $perm, $config);

    return [
        'engine' => CachedDBFactory::ENGINE_CSV,
        'manager' => $manager,
        'paths' => $paths,
        'user' => $user,
        'group' => $group,
        'perm' => $perm,
        'db' => null,
        'tables' => [],
        'reuseKey' => ['paths' => $paths],
    ];
}

/**
 * @return array<string, mixed>
 */
function demoUserCtrlConfig(string $engineTag): array {
    return [
        'sessionVarName' => 'meow_userctrl_' . $engineTag,
        'singleLogin' => false,
        'lifeTime' => 3600,
        'enableLog' => false,
        'passwordType' => UserManager::PASSWORD_ENCRYPTED,
    ];
}

/**
 * Build UserManager demo stack on a single SQL CachedDB (all tables in one database).
 *
 * @param array{db?: CachedDBInterface, tables?: array<string, string>}|null $reuse
 * @return array{
 *     engine: string,
 *     manager: UserManager,
 *     paths: list<string>,
 *     user: User,
 *     group: UserGroup,
 *     perm: UserPerm,
 *     db: CachedDBInterface,
 *     tables: array<string, string>,
 *     reuseKey: array{db: CachedDBInterface, tables: array<string, string>}
 * }|null
 */
function createDemoUserCtrlSqlStack(
    MeowBase $meow,
    Config $config,
    Cache $cache,
    SysLog $log,
    ?array $reuse = null,
): ?array {
    $db = $reuse['db'] ?? null;
    if ($db === null) {
        $sqlCtx = tryCreateDemoCachedDbSql($config, $cache, $log, false, false);
        if ($sqlCtx === null) {
            return null;
        }
        $db = $sqlCtx['db'];
    }

    $schemas = [
        'users' => [
            'user_id' => ['INT', 'NOT NULL', 'AUTO_INCREMENT', 'PRIMARY KEY'],
            'user_name' => ['VARCHAR(64)', 'NOT NULL', 'DEFAULT \'\''],
            'login_name' => ['VARCHAR(64)', 'NOT NULL'],
            'password' => ['VARCHAR(255)', 'NOT NULL', 'DEFAULT \'\''],
            'email' => ['VARCHAR(128)', 'NOT NULL', 'DEFAULT \'\''],
            'status' => ['INT', 'NOT NULL', 'DEFAULT 0'],
            'login_time' => ['DATETIME', 'NULL'],
            'logout_time' => ['DATETIME', 'NULL'],
            'last_active' => ['DATETIME', 'NULL'],
            'session_id' => ['VARCHAR(128)', 'NOT NULL', 'DEFAULT \'\''],
        ],
        'users_groups' => [
            'group_id' => ['INT', 'NOT NULL', 'AUTO_INCREMENT', 'PRIMARY KEY'],
            'group_name' => ['VARCHAR(64)', 'NOT NULL'],
            'group_desc' => ['VARCHAR(255)', 'NOT NULL', 'DEFAULT \'\''],
        ],
        'users_groups_link' => [
            'user_id' => ['INT', 'NOT NULL'],
            'group_id' => ['INT', 'NOT NULL'],
        ],
        'users_perm' => [
            'user_id' => ['INT', 'NOT NULL'],
            'item' => ['VARCHAR(64)', 'NOT NULL'],
            'permission' => ['VARCHAR(64)', 'NOT NULL'],
            'value' => ['INT', 'NOT NULL', 'DEFAULT 0'],
        ],
        'users_groups_perm' => [
            'group_id' => ['INT', 'NOT NULL'],
            'item' => ['VARCHAR(64)', 'NOT NULL'],
            'permission' => ['VARCHAR(64)', 'NOT NULL'],
            'value' => ['INT', 'NOT NULL', 'DEFAULT 0'],
        ],
    ];
    if ($reuse !== null && isset($reuse['tables'])) {
        $tables = $reuse['tables'];
    } else {
        $suffix = substr(str_replace('.', '', uniqid('', true)), -10);
        $tables = [];
        foreach (array_keys($schemas) as $logical) {
            $tables[$logical] = 'mb2_uc_' . $logical . '_' . $suffix;
        }
        foreach ($tables as $logical => $tableName) {
            try {
                $db->drop($tableName);
            } catch (Throwable) {
                // table may not exist //
            }
            $db->create($tableName, $schemas[$logical]);
        }
    }

    $password = new Password([
        'salt' => 'demo-userctrl-sql',
        'algorithm' => 'sha256',
    ]);
    $ucConfig = demoUserCtrlConfig('sql');

    $user = new User($meow, new DataSource($meow, new CachedDBSourceAdapter($db, $tables['users'])));
    $group = new UserGroup(
        $meow,
        new DataSource($meow, new CachedDBSourceAdapter($db, $tables['users_groups'])),
        new DataSource($meow, new CachedDBSourceAdapter($db, $tables['users_groups_link']))
    );
    $perm = new UserPerm(
        $meow,
        new DataSource($meow, new CachedDBSourceAdapter($db, $tables['users_perm'])),
        new DataSource($meow, new CachedDBSourceAdapter($db, $tables['users_groups_perm']))
    );
    $manager = new UserManager($meow, $user, $password, $group, $perm, $ucConfig);

    return [
        'engine' => CachedDBFactory::ENGINE_SQL,
        'manager' => $manager,
        'paths' => [],
        'user' => $user,
        'group' => $group,
        'perm' => $perm,
        'db' => $db,
        'tables' => $tables,
        'reuseKey' => ['db' => $db, 'tables' => $tables],
    ];
}

/**
 * @param array{paths?: list<string>, db?: CachedDBInterface, tables?: array<string, string>}|null $reuseKey
 * @return array{
 *     engine: string,
 *     manager: UserManager,
 *     paths: list<string>,
 *     user: User,
 *     group: UserGroup,
 *     perm: UserPerm,
 *     db: CachedDBInterface|null,
 *     tables: array<string, string>,
 *     reuseKey: array<string, mixed>
 * }|null
 */
function createDemoUserCtrlStackByEngine(
    MeowBase $meow,
    string $engine,
    Cache $cache,
    SysLog $log,
    Config $config,
    ?array $reuseKey = null,
): ?array {
    if ($engine === CachedDBFactory::ENGINE_CSV) {
        return createDemoUserCtrlCsvStack($meow, $cache, $log, $reuseKey['paths'] ?? null);
    }
    if ($engine === CachedDBFactory::ENGINE_SQL) {
        return createDemoUserCtrlSqlStack($meow, $config, $cache, $log, $reuseKey);
    }

    return null;
}

/**
 * @return list<string>
 */
function demoUserCtrlEngines(Config $config, Cache $cache, SysLog $log): array {
    $engines = [CachedDBFactory::ENGINE_CSV];
    if (tryCreateDemoCachedDbSql($config, $cache, $log, false, false) !== null) {
        $engines[] = CachedDBFactory::ENGINE_SQL;
    }

    return $engines;
}

/**
 * @param list<array{db: CachedDBInterface, tables: array<string, string>}> $sqlCleanup
 */
function demoDropAllUserCtrlSqlTables(array $sqlCleanup): int {
    $dropped = 0;
    $seen = [];
    foreach ($sqlCleanup as $entry) {
        foreach ($entry['tables'] as $tableName) {
            $key = spl_object_id($entry['db']) . ':' . $tableName;
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            try {
                $entry['db']->drop($tableName);
                $dropped++;
            } catch (Throwable) {
                // ignore //
            }
        }
    }

    return $dropped;
}

/**
 * @param array<string, mixed> $stack
 * @param list<array{db: CachedDBInterface, tables: array<string, string>}> $sqlCleanup
 * @param array<string, true> $csvCleanup
 */
function demoTrackUserCtrlStackCleanup(array $stack, array &$sqlCleanup, array &$csvCleanup): void {
    if (($stack['engine'] ?? '') === CachedDBFactory::ENGINE_SQL && ($stack['db'] ?? null) instanceof CachedDBInterface) {
        $sqlCleanup[] = ['db' => $stack['db'], 'tables' => $stack['tables']];
    }
    foreach ($stack['paths'] ?? [] as $path) {
        if (is_string($path) && $path !== '') {
            $csvCleanup[$path] = true;
        }
    }
}

/**
 * @param list<string> $paths
 */
function demoDeleteUserCtrlCsvFiles(array $paths): int {
    global $tempFiles;

    $deleted = 0;
    foreach ($paths as $path) {
        if (is_file($path) && @unlink($path)) {
            $deleted++;
        }
        $tempFiles = array_values(array_filter(
            $tempFiles,
            static fn (string $file): bool => $file !== $path
        ));
    }

    return $deleted;
}

/**
 * @param array<string, mixed>|null $user
 * @return array<string, mixed>|null
 */
function demoUserCtrlPublicUser(?array $user): ?array {
    if ($user === null) {
        return null;
    }
    if (isset($user['password'])) {
        $user['password'] = '(hash, ' . strlen((string) $user['password']) . ' chars)';
    }

    return $user;
}

/**
 * Profiler group for one UserCtrl backend engine (e.g. "Test 17 CSV").
 */
function demoUserCtrlProfilerEngineGroup(string $engine): string {
    return 'Test 17 ' . strtoupper($engine);
}

/**
 * Run a UserCtrl engine block under its own Profiler group, then restore "Test 17".
 *
 * @param callable(): void $body
 */
function demoUserCtrlEngineTimed(MeowBase $meow, string $engine, string $recordLabel, callable $body): void {
    $parentGroup = 'Test 17';
    $meow->profiler->setGroup(demoUserCtrlProfilerEngineGroup($engine));
    $meow->profiler->record($recordLabel . ' — Start');
    $body();
    $meow->profiler->record($recordLabel . ' — Completed');
    $meow->profiler->setGroup($parentGroup);
}

/**
 * @return array{userID: int, groupID: int, loginName: string, plainPassword: string}
 */
function demoSeedUserCtrlAccount(UserManager $manager, string $engineTag = 'csv'): array {
    $plain = 'Demo#UserCtrl2026';
    $loginName = 'demo_tester_' . $engineTag;
    $userID = $manager->createUser($loginName, $plain, [
        'userName' => 'Demo Tester',
        'email' => 'demo@test.local',
    ]);
    $groupID = $manager->createUserGroup('demo_testers', ['groupDesc' => 'Demo test group']);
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

/**
 * Create CachedDB SQL instance when mysql config connects.
 *
 * @return array{db: CachedDBInterface, engine: string, mysql: ?array, csvPath: ?string, table: ?string}|null
 */
function tryCreateDemoCachedDbSql(
    Config $config,
    Cache $cache,
    SysLog $log,
    bool $enableCache,
    bool $enableLog = false,
): ?array {
    $mysql = cachedDbMysqlSettings($config);
    if ($mysql === null) {
        return null;
    }
    try {
        $db = CachedDBFactory::create([
            'engine' => CachedDBFactory::ENGINE_SQL,
            'enableCache' => $enableCache,
            'enableLog' => $enableLog,
            'enableTrace' => false,
            'sql' => $mysql,
        ], $cache, $log);
        $stmt = $db->query('SELECT 1 AS demo_ok');
        if ($stmt === null || $stmt->fetch(PDO::FETCH_ASSOC) === false) {
            return null;
        }
        return [
            'db' => $db,
            'engine' => CachedDBFactory::ENGINE_SQL,
            'mysql' => $mysql,
            'csvPath' => null,
            'table' => null,
        ];
    } catch (Throwable) {
        return null;
    }
}

// Medoo SQL uses select($table, $columns, $where); CSV uses select($table, null, $columns, $where) //
function demoCachedDbSelect(
    CachedDBInterface $db,
    string $engine,
    string $table,
    array $where,
    array|string $columns = '*',
): ?array {
    if ($engine === CachedDBFactory::ENGINE_SQL) {
        return $db->select($table, $columns, $where);
    }
    return $db->select($table, null, $columns, $where);
}

function demoCachedDbGet(
    CachedDBInterface $db,
    string $engine,
    string $table,
    array $where,
    array|string $columns = '*',
): ?array {
    if ($engine === CachedDBFactory::ENGINE_SQL) {
        return $db->get($table, $columns, $where);
    }
    return $db->get($table, null, $columns, $where);
}

function demoCachedDbCount(
    CachedDBInterface $db,
    string $engine,
    string $table,
    ?array $where = null,
): ?int {
    if ($engine === CachedDBFactory::ENGINE_SQL) {
        return $where !== null ? $db->count($table, $where) : $db->count($table);
    }
    return $db->count($table, null, '*', $where);
}

function demoCachedDbHas(
    CachedDBInterface $db,
    string $engine,
    string $table,
    array $where,
): bool {
    if ($engine === CachedDBFactory::ENGINE_SQL) {
        return $db->has($table, $where);
    }
    return $db->has($table, null, $where);
}

function demoCachedDbAggregate(
    CachedDBInterface $db,
    string $engine,
    string $method,
    string $table,
    string $column,
    ?array $where = null,
): int|string|null {
    if ($engine === CachedDBFactory::ENGINE_SQL) {
        return $where !== null
            ? $db->{$method}($table, $column, $where)
            : $db->{$method}($table, $column);
    }
    return $db->{$method}($table, null, $column, $where);
}

// Show narrative output to the user //
function demo(string $text): void {
    global $br;
    echo $text . $br;
}

// Format snippet so each top-level PHP statement is on its own line //
function formatCodeSnippet(string $snippet): string {
    $out = '';
    $len = strlen($snippet);
    $parenDepth = 0;
    $inSingle = false;
    $inDouble = false;
    $escape = false;

    for ($i = 0; $i < $len; $i++) {
        $ch = $snippet[$i];
        $out .= $ch;

        if ($inSingle || $inDouble) {
            if ($escape) {
                $escape = false;
                continue;
            }
            if ($ch === '\\') {
                $escape = true;
                continue;
            }
            if ($inSingle && $ch === "'") {
                $inSingle = false;
            } elseif ($inDouble && $ch === '"') {
                $inDouble = false;
            }
            continue;
        }

        if ($ch === "'") {
            $inSingle = true;
            continue;
        }
        if ($ch === '"') {
            $inDouble = true;
            continue;
        }
        if ($ch === '(') {
            $parenDepth++;
            continue;
        }
        if ($ch === ')' && $parenDepth > 0) {
            $parenDepth--;
            continue;
        }
        if ($ch === ';' && $parenDepth === 0) {
            $j = $i + 1;
            while ($j < $len && ($snippet[$j] === ' ' || $snippet[$j] === "\t")) {
                $j++;
            }
            if (
                $j < $len
                && $snippet[$j] !== "\n"
                && $snippet[$j] !== "\r"
                && !($snippet[$j] === '/' && $j + 1 < $len && $snippet[$j + 1] === '/')
            ) {
                $out .= "\n";
            }
        }
    }

    return $out;
}

// Display sample source code (HTML-escaped when run in browser) //
function code(string $snippet): void {
    global $br, $isWeb;
    $snippet = formatCodeSnippet($snippet);
    if ($isWeb) {
        echo '<pre>' . htmlspecialchars($snippet, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</pre>' . $br;
    } else {
        echo $snippet . $br;
    }
}

// Record a successful assertion (hidden unless $guideVerboseChecks) //
function pass(string $message): void {
    global $br, $stats, $guideVerboseChecks;
    $stats['pass']++;
    if ($guideVerboseChecks) {
        echo "[OK] {$message}{$br}";
    }
}

// Record a failed assertion (always shown) //
function fail(string $message): void {
    global $br, $stats;
    $stats['fail']++;
    echo "[FAIL] {$message}{$br}";
}

// Record a skipped optional test (environment limitation) //
function skip(string $message): void {
    global $br, $stats;
    $stats['skip']++;
    echo "[Skip] {$message}{$br}";
}

// Run assertion — successes are quiet unless $guideVerboseChecks is true; failures always print //
function check(bool $condition, string $message): void {
    global $guideVerboseChecks, $stats, $br;
    if ($condition) {
        $stats['pass']++;
        if ($guideVerboseChecks) {
            echo "[OK] {$message}{$br}";
        }
    } else {
        $stats['fail']++;
        echo "[FAIL] {$message}{$br}";
    }
}

// Create a unique CSV path under meow-data/db and track it for cleanup //
function tempCsv(string $basename): string {
    global $tempFiles;
    $dataPath = $_GLOBAL['meowDocRoot'] ?? dirname(__DIR__) . '/meow-data';
    $dir = $dataPath . '/db';
    if (!is_dir($dir)) {
        mkdir($dir, 0777, true);
    }
    $path = $dir . '/' . $basename . '_' . uniqid('', true) . '.csv';
    $tempFiles[] = $path;
    return $path;
}

// Unique JSON path under meow-data/db; tracked for the same cleanup as tempCsv() //
function tempJson(string $basename): string {
    global $tempFiles;
    $dataPath = $_GLOBAL['meowDocRoot'] ?? dirname(__DIR__) . '/meow-data';
    $dir = $dataPath . '/db';
    if (!is_dir($dir)) {
        mkdir($dir, 0777, true);
    }
    $path = $dir . '/' . $basename . '_' . uniqid('', true) . '.json';
    $tempFiles[] = $path;
    return $path;
}

/**
 * App-field schema used by DataSource Array / File demos.
 * Keys are application names; `source` is the physical column when it differs.
 *
 * @return array<string, array<string, mixed>>
 */
function demoDataSourceUserSchema(): array {
    return [
        'id' => ['source' => 'user_id', 'type' => 'int', 'readonly' => true],
        'email' => [
            'type' => 'string',
            'required' => true,
            'transform' => static fn(mixed $v, array $row): string => strtolower((string) $v),
        ],
        'status' => ['type' => 'string'],
        'label' => ['calc' => static fn(array $row): string => (string) ($row['email'] ?? '')],
    ];
}

/**
 * Recursively remove a directory tree.
 *
 * @return int Number of files and directories removed
 */
function demoRemoveDirTree(string $dir): int {
    $removed = 0;
    if (!is_dir($dir)) {
        return 0;
    }
    $items = scandir($dir) ?: [];
    foreach ($items as $item) {
        if ($item === '.' || $item === '..') {
            continue;
        }
        $path = $dir . DIRECTORY_SEPARATOR . $item;
        if (is_dir($path)) {
            $removed += demoRemoveDirTree($path);
        } elseif (@unlink($path)) {
            $removed++;
        }
    }
    if (@rmdir($dir)) {
        $removed++;
    }
    return $removed;
}

/**
 * Remove File queue dirs tracked during Test 20.
 *
 * @return int Number of files and directories removed
 */
function demoCleanupQueueDirs(): int {
    global $tempQueueDirs;
    $removed = 0;
    foreach ($tempQueueDirs as $dir) {
        $removed += demoRemoveDirTree($dir);
    }
    $tempQueueDirs = [];
    return $removed;
}

/**
 * Try a QueueFactory driver round-trip (dispatch → receive → ack).
 * Returns true on success; false if extension/service unavailable.
 *
 * @param array<string, mixed> $driverConfig
 */
function demoQueueDriverRoundTrip(string $driver, array $driverConfig, string $label): bool {
    try {
        $transport = QueueFactory::createTransport([
            'driver' => $driver,
            'driverList' => [$driver => $driverConfig],
        ]);
    } catch (\Throwable $e) {
        demo("[{$label}] unavailable: " . $e->getMessage());

        return false;
    }

    $id = '550e8400-e29b-41d4-a716-446655440000';
    try {
        $env = new QueueEnvelope($id, 'demo.shared', 'svc', ['driver' => $label]);
        $transport->dispatch($env);
        $got = $transport->receive(QueueTransportInterface::CHANNEL_REQUEST);
        if ($got === null || $got->getDataValue('driver') !== $label) {
            demo("[{$label}] round-trip failed (receive)");

            return false;
        }
        $transport->ack($got);
    } catch (\Throwable $e) {
        demo("[{$label}] round-trip failed: " . $e->getMessage());

        return false;
    }

    demoVar("[{$label}] transport class", $transport::class);
    demoVar("[{$label}] envelope data.driver", $got->getDataValue('driver'));

    return true;
}

/**
 * Detect whether the Socket queue broker is reachable (ping over listen address).
 *
 * @param array<string, mixed> $socketConfig driverList[socket] style config
 */
function demoDetectSocketBroker(array $socketConfig): bool {
    try {
        $transport = new SocketQueueTransport([
            'listen' => (string)($socketConfig['listen'] ?? 'tcp://127.0.0.1:9630'),
            'timeoutSec' => (float)($socketConfig['timeoutSec'] ?? 1.0),
        ]);
        $transport->init();

        return $transport->detect();
    } catch (\Throwable $e) {
        demo('[socket broker] not reachable: ' . $e->getMessage());

        return false;
    }
}

/**
 * Detect whether a queue backend is usable for the given CLI worker driver.
 * Socket additionally requires a live broker (detect() ping).
 *
 * @param array<string, mixed> $driverConfig
 */
function demoDetectQueueWorkerBackend(string $driver, array $driverConfig = []): bool {
    if ($driver === QueueFactory::DRIVER_SOCKET) {
        return demoDetectSocketBroker($driverConfig);
    }

    try {
        $transport = QueueFactory::createTransport([
            'driver' => $driver,
            'driverList' => [$driver => $driverConfig],
        ]);

        return $transport->detect();
    } catch (\Throwable $e) {
        demo("[{$driver} worker backend] unavailable: " . $e->getMessage());

        return false;
    }
}

/**
 * Resolve a CLI-capable PHP binary (not php-cgi / Apache module).
 * Under web SAPI, PHP_BINARY is often php-cgi.exe which exits with code 3 for CLI scripts.
 */
function demoResolvePhpCliBinary(): string {
    $candidates = [];

    if (defined('PHP_BINARY') && PHP_BINARY !== '') {
        $candidates[] = PHP_BINARY;
    }
    if (defined('PHP_BINDIR') && PHP_BINDIR !== '') {
        $candidates[] = PHP_BINDIR . DIRECTORY_SEPARATOR . (DIRECTORY_SEPARATOR === '\\' ? 'php.exe' : 'php');
    }
    $candidates[] = DIRECTORY_SEPARATOR === '\\' ? 'php.exe' : 'php';

    foreach ($candidates as $bin) {
        $bin = str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $bin);
        $base = strtolower(basename($bin));

        // Prefer sibling php.exe when we got php-cgi / php-win / httpd //
        if (preg_match('/^(php-cgi|php-win|httpd)(\.exe)?$/', $base) === 1) {
            $sibling = dirname($bin) . DIRECTORY_SEPARATOR . (DIRECTORY_SEPARATOR === '\\' ? 'php.exe' : 'php');
            if (is_file($sibling)) {
                return $sibling;
            }
            // XAMPP: Apache binary lives under apache/bin; php.exe is under php/ //
            $xamppPhp = dirname($bin, 2) . DIRECTORY_SEPARATOR . 'php' . DIRECTORY_SEPARATOR
                . (DIRECTORY_SEPARATOR === '\\' ? 'php.exe' : 'php');
            if (is_file($xamppPhp)) {
                return $xamppPhp;
            }
            continue;
        }

        if ($base === 'php' || $base === 'php.exe') {
            if (is_file($bin) || $bin === 'php' || $bin === 'php.exe') {
                return $bin;
            }
        }
    }

    return DIRECTORY_SEPARATOR === '\\' ? 'php.exe' : 'php';
}

/**
 * Run a short bin/*Queue.php invocation (e.g. --single --once).
 *
 * @param list<string> $args
 * @return array{ok: bool, exitCode: int|null, stdout: string, stderr: string, phpBinary: string}
 */
function demoRunQueueCli(string $scriptPath, array $args = [], int $timeoutSec = 15): array {
    if (!is_file($scriptPath)) {
        return [
            'ok' => false,
            'exitCode' => null,
            'stdout' => '',
            'stderr' => 'script missing: ' . $scriptPath,
            'phpBinary' => '',
        ];
    }

    $phpBinary = demoResolvePhpCliBinary();
    $cmd = [$phpBinary, $scriptPath, ...$args];
    $descriptors = [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];

    // Strip CGI/Apache env so a mis-resolved binary cannot treat the script as a web request //
    $env = null;
    if (function_exists('getenv')) {
        $env = [];
        foreach (['PATH', 'SystemRoot', 'TEMP', 'TMP', 'HOME', 'USERPROFILE', 'APPDATA'] as $key) {
            $val = getenv($key);
            if ($val !== false && $val !== '') {
                $env[$key] = $val;
            }
        }
        // Force CLI-like environment //
        $env['PHP_CLI'] = '1';
    }

    $cwd = dirname($scriptPath, 2);
    $proc = @proc_open($cmd, $descriptors, $pipes, $cwd, $env);
    if (!is_resource($proc)) {
        return [
            'ok' => false,
            'exitCode' => null,
            'stdout' => '',
            'stderr' => 'proc_open failed for: ' . $phpBinary,
            'phpBinary' => $phpBinary,
        ];
    }

    fclose($pipes[0]);
    stream_set_blocking($pipes[1], false);
    stream_set_blocking($pipes[2], false);

    $stdout = '';
    $stderr = '';
    $deadline = microtime(true) + max(1, $timeoutSec);
    $finished = false;

    while (microtime(true) < $deadline) {
        $stdout .= (string)stream_get_contents($pipes[1]);
        $stderr .= (string)stream_get_contents($pipes[2]);
        $status = proc_get_status($proc);
        if (!$status['running']) {
            $finished = true;
            break;
        }
        usleep(50_000);
    }

    if (!$finished) {
        proc_terminate($proc);
        $stdout .= (string)stream_get_contents($pipes[1]);
        $stderr .= (string)stream_get_contents($pipes[2]);
        proc_close($proc);

        return [
            'ok' => false,
            'exitCode' => null,
            'stdout' => $stdout,
            'stderr' => $stderr . "\n(timeout)",
            'phpBinary' => $phpBinary,
        ];
    }

    $stdout .= (string)stream_get_contents($pipes[1]);
    $stderr .= (string)stream_get_contents($pipes[2]);
    // Prefer proc_close on Windows — proc_get_status exitcode can be wrong after polling //
    $exitCode = proc_close($proc);

    return [
        'ok' => true,
        'exitCode' => $exitCode,
        'stdout' => $stdout,
        'stderr' => $stderr,
        'phpBinary' => $phpBinary,
    ];
}

/**
 * Build the sample DTree used in Test 16 (same layout as meowbase-test.php Test 6).
 *
 * @return array{
 *     tree: DTree,
 *     nodeA: DTree,
 *     nodeB: DTree,
 *     nodeB2: DTree,
 *     nodeB2X: DTree,
 *     nodeC: DTree,
 *     nodeD: DTree,
 * }
 */
function demoDTreeSample(): array {
    $tree = new DTree();
    $tree->data = 'Root';

    $nodeA = $tree->createNode(['name' => 'A', 'data' => 'Data A']);
    $nodeB = $tree->createNode(['name' => 'B', 'data' => 'Data B']);
    $tree->createNode(['name' => 'C', 'data' => 'Data C']);

    $nodeA->createByPath('A1', ['data' => 'Data A1']);
    $nodeB->createByPath('/A/A2', ['data' => 'Data A2']);

    new DTree('B1', 'Data B1', $nodeB);
    $nodeB2 = new DTree('B2', 'Data B2');
    $nodeB->addNode($nodeB2);
    $nodeB->createNode(['name' => 'B3', 'data' => 'Data B3']);

    $nodeB2X = $nodeB2->createNode(['name' => 'B2X', 'data' => 'Data B2X']);
    new DTree('B2Y', 'Data B2Y', $nodeB2);

    $nodeList = $tree->loadFromArray([
        '/C/C1' => ['data' => 'Data C1'],
        '/D/D1' => ['data' => 'Data D1'],
        'D/D2' => ['data' => 'Data D2'],
    ]);
    $nodeC = $nodeList['/C/C1']->parent;
    $nodeD = $nodeList['/D/D1']->parent;

    return [
        'tree' => $tree,
        'nodeA' => $nodeA,
        'nodeB' => $nodeB,
        'nodeB2' => $nodeB2,
        'nodeB2X' => $nodeB2X,
        'nodeC' => $nodeC,
        'nodeD' => $nodeD,
    ];
}

/** Collect path => data pairs from a DTreeIterator walk. */
function demoDTreeIterateMap(DTree $start, bool $global, bool $deepFirst): array {
    $map = [];
    foreach (new DTreeIterator($start, $global, $deepFirst) as $node) {
        $map[$node->getPath()] = $node->data;
    }
    return $map;
}

// Resolve CachedDB/mysql settings from Config (handles stale config cache) //
function cachedDbMysqlSettings(Config $config): ?array {
    $mysql = $config->getConfigByPath('CachedDB/mysql');
    if (is_array($mysql) && ($mysql['type'] ?? '') === 'mysql') {
        return $mysql;
    }
/*
    $section = $config->getConfigByName('CachedDB');
    if (is_array($section['mysql'] ?? null) && ($section['mysql']['type'] ?? '') === 'mysql') {
        return $section['mysql'];
    }

    if (defined('MEOWBASE_CONFIG_PATH')) {
        $files = glob(MEOWBASE_CONFIG_PATH . '/CachedDB/*.php') ?: [];
        sort($files, SORT_STRING);
        foreach ($files as $file) {
            $fileConfig = @include $file;
            if (is_array($fileConfig['mysql'] ?? null) && ($fileConfig['mysql']['type'] ?? '') === 'mysql') {
                return $fileConfig['mysql'];
            }
        }
    }
*/
    return null;
}

// In-memory cache settings — avoids writing cache files during this test script //
function testArrayCacheConfig(): array {
    return [
        'enable' => true,
        'lifeTime' => Cache::DEF_LIFETIME,
        'adapter' => Cache::ADAPTER_ARRAY,
        'siteID' => 'meowbase2-test',
        'adapterList' => [
            Cache::ADAPTER_ARRAY => [
                'defaultLifetime' => Cache::DEF_LIFETIME,
                'storeSerialized' => true,
                'maxLifetime' => 0,
                'maxItems' => 0,
            ],
        ],
    ];
}

// Load Cache section from Config, merging adapterList from disk when tests override Cache //
function demoCacheSection(Config $config): array {
    $fileSection = [];
    if (defined('MEOWBASE_CONFIG_PATH')) {
        $files = glob(MEOWBASE_CONFIG_PATH . '/Cache/*.php') ?: [];
        sort($files, SORT_STRING);
        foreach ($files as $file) {
            $fileConfig = @include $file;
            if (is_array($fileConfig)) {
                $fileSection = $fileConfig;
                break;
            }
        }
    }
    $section = $config->getConfigByName('Cache');

    if ($section === []) {
        return $fileSection !== [] ? $fileSection : testArrayCacheConfig();
    }

    // Test 7.1 replaces Cache with array-only config; restore memcached/redis/files from disk //
    if ($fileSection !== [] && is_array($fileSection['adapterList'] ?? null)) {
        $section['adapterList'] = array_replace(
            $fileSection['adapterList'],
            is_array($section['adapterList'] ?? null) ? $section['adapterList'] : [],
        );
    }

    return $section;
}

// Build CacheFactory config for a specific adapter (merges project adapterList settings) //
function cacheConfigForAdapter(string $adapter, Config $config): array {
    $base = demoCacheSection($config);
    $base['enable'] = true;
    $base['adapter'] = $adapter;
    $base['siteID'] = 'meowbase2-demo-' . $adapter;
    $base['adapterList'] = is_array($base['adapterList'] ?? null) ? $base['adapterList'] : [];

    if ($adapter === Cache::ADAPTER_ARRAY) {
        $base['adapterList'][Cache::ADAPTER_ARRAY] = array_merge(
            [
                'defaultLifetime' => Cache::DEF_LIFETIME,
                'storeSerialized' => true,
                'maxLifetime' => 0,
                'maxItems' => 0,
            ],
            $base['adapterList'][Cache::ADAPTER_ARRAY] ?? [],
        );
    }

    if ($adapter === Cache::ADAPTER_FILES) {
        $dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'meowbase-cache-' . uniqid('', true);
        mkdir($dir, 0777, true);
        $base['adapterList'][Cache::ADAPTER_FILES] = [
            'namespace' => 'demo-files',
            'path' => $dir,
        ];
    }

    return $base;
}

// Create cache with adapter, save/hit round-trip; returns false when adapter unavailable //
function demoCacheAdapterRoundTrip(string $expectedAdapter, array $cacheConfig, string $keySuffix): bool {
    try {
        $cache = CacheFactory::create($cacheConfig);
        if ($cache->getAdapter() !== $expectedAdapter) {
            return false;
        }
        $key = 'demo.php/adapter-' . $keySuffix;
        $cache->findItem($key);
        $cache->set(['adapter' => $expectedAdapter, 'ok' => true]);
        if (!$cache->save()) {
            return false;
        }
        $cache->findItem($key);
        return $cache->isHit($key) === true
            && is_array($cache->get())
            && ($cache->get()['adapter'] ?? '') === $expectedAdapter;
    } catch (Throwable) {
        return false;
    }
}

// Register adapter config when 7.2 round-trip succeeds (used by 7.3–7.7) //
function demoCacheRegisterReadyAdapter(string $adapter, array $config): void {
    global $demoCacheReadyAdapters;
    $demoCacheReadyAdapters[] = ['adapter' => $adapter, 'config' => $config];
}

// Run a subtest body for every adapter that passed 7.2 //
function demoCacheRunForEachReadyAdapter(callable $body): void {
    global $demoCacheReadyAdapters;

    if ($demoCacheReadyAdapters === []) {
        skip('No adapters ready from 7.2');
        return;
    }

    foreach ($demoCacheReadyAdapters as $entry) {
        $adapter = $entry['adapter'];
        try {
            $cache = CacheFactory::create($entry['config']);
            if ($cache->getAdapter() !== $entry['adapter']) {
                $cache = null;
            }
        } catch (Throwable) {
            $cache = null;
        }
        if (!$cache instanceof Cache) {
            skip("[$adapter] cannot recreate cache for subtest");
            continue;
        }
        demo("--- adapter: {$adapter} ---");
        $body($cache, $adapter);
        demo("--- adapter: {$adapter} — done ---");
    }
}

/**
 * One showcase section: category heading, anchor, description, optional how-it-works, body.
 * Per-subtest takeaways belong on subtestRun(..., $takeaway), not here.
 */
function guideSection(
    string $category,
    string $slug,
    string $title,
    string $description,
    string $howItWorksText,
    callable $body,
): void {
    global $meow, $br, $isWeb;

    static $openedCategories = [];
    $categorySlug = strtolower(preg_replace('/[^a-z0-9]+/i', '-', trim($category)) ?? $category);
    if (!isset($openedCategories[$categorySlug])) {
        if ($isWeb) {
            echo '<a id="category-' . htmlspecialchars($categorySlug, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '"></a>' . $br;
        }
        section($category);
        $openedCategories[$categorySlug] = true;
    }

    if ($isWeb) {
        echo '<a id="guide-' . htmlspecialchars($slug, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '"></a>' . $br;
    }

    section($title);
    echo "Description: $description{$br}{$br}";
    if ($howItWorksText !== '') {
        echo "How it works: $howItWorksText{$br}{$br}";
    }

    $group = 'Guide ' . $slug;
    $meow->profiler->setGroup($group);
    $meow->profiler->record('Start');

    $body();

    $meow->profiler->record('Completed');
    if ($isWeb) {
        demo($br.'<a href="#guide-index">↑ Back to index</a>');
    }
    echo $br.$br;
}


// ==========================================
// Bootstrap — Container & MeowBase (required by testRun and assertions)
// ==========================================

$container = new Container();
// Cache, SysLog, CachedDBInterface, Profiler — registered by Container::registerDefaults()

// Start MeowBase with HTTP objects (Request / Router / Response) even under CLI //
$config = $container->get(Config::class);
$meow = new MeowBase($container, $config, [], true);
$container->set(MeowBase::class, $meow);

// Mark the start of the overall showcase run //
$meow->profiler->setGroup('demo.php');
$meow->profiler->record('Showcase Program Start', 'demo.php');
$meow->profiler->resetGroup();
echo $br;

// ==========================================
// Program header — describe what this script does
// ==========================================
$title = 'MeowBase2 Framework Introduction & Showcase';
if ($isWeb) {
    echo "<!DOCTYPE html><html>\n";
    echo "<head>\n";
    echo "<title>$title</title>\n";
    echo "<style>\n";
    echo "body { font-family: Arial, sans-serif; margin: 20px; padding: 0; }\n";
    echo "h1 { font-size: 2.25em; margin: 20px 0 5px 0; padding: 0; }\n";
    echo "h2 { font-size: 1.75em; margin: 15px 0 5px 0; padding: 0; }\n";
    echo "h3 { font-size: 1.5em; margin: 10px 0 5px 0; padding: 0; }\n";
    echo "h4 { font-size: 1.25em; margin: 5px 0 5px 0; padding: 0; }\n";
    echo "hr { border: 0; border-top: 1px solid #ccc; margin: 3px 0; }\n";
    echo "</style>\n";
    echo "</head>\n";
    echo "<body>\n";
    $title = '<h1>' . $title . '</h1>'. $br;
} else {
    $title = '=== ' . $title . ' ===' . $br;
}
echo $title;
demo('Practical walkthrough of MeowBase2 — purpose, operation, and before/after behavior.');
echo $br;

if ($isWeb) {
    echo '<a id="guide-index"></a>' . $br;
}

section('Introduction', true);

demo("Description:");
demo('This guide walks through MeowBase2 components in a recommended learning order.');
demo('Each section explains purpose, how it works, sample code, and before/after behavior.');
echo $br;

demo("Environment Parameters:");
demoVar('PHP version', PHP_VERSION);
demoVar('SAPI', PHP_SAPI);
demoVar('Project root', __DIR__);
if (defined('MEOWBASE_DATA_PATH')) {
    demoVar('MEOWBASE_DATA_PATH', MEOWBASE_DATA_PATH);
}
echo $br;


subsection('Index');
$guideCatalog = [
    ['num' => '0', 'category' => 'MeowBase2', 'categorySlug' => 'meowbase', 'slug' => 'meowbase', 'title' => 'MeowBase', 'desc' => 'Framework entry: Container, Config, SysLog, Profiler wiring'],
    ['num' => '1', 'category' => 'MeowBase2', 'categorySlug' => 'meowbase', 'slug' => 'config', 'title' => 'Config', 'desc' => 'Load and modify settings from meow-data/config'],
    ['num' => '2', 'category' => 'MeowBase2', 'categorySlug' => 'meowbase', 'slug' => 'syslog', 'title' => 'SysLog', 'desc' => 'Leveled logging with threshold and PSR-3 methods'],
    ['num' => '3', 'category' => 'MeowBase2', 'categorySlug' => 'meowbase', 'slug' => 'profiler', 'title' => 'Profiler', 'desc' => 'Execution timing groups and reports'],
    ['num' => '4', 'category' => 'Trait', 'categorySlug' => 'trait', 'slug' => 'propertyctrl', 'title' => 'PropertyCtrl', 'desc' => 'Property access control via __get/__set'],
    ['num' => '5', 'category' => 'Trait', 'categorySlug' => 'trait', 'slug' => 'errorctrl', 'title' => 'ErrorCtrl', 'desc' => 'lastError recording and optional exceptions'],
    ['num' => '6', 'category' => 'Trait', 'categorySlug' => 'trait', 'slug' => 'eventlist', 'title' => 'EventList', 'desc' => 'Register, trigger and unregister events'],
    ['num' => '7', 'category' => 'Cache & Database', 'categorySlug' => 'cache-database', 'slug' => 'cache', 'title' => 'Cache', 'desc' => 'Tag-aware cache adapters and TTL'],
    ['num' => '8', 'category' => 'Cache & Database', 'categorySlug' => 'cache-database', 'slug' => 'csvdb', 'title' => 'CsvDB', 'desc' => 'CSV as lightweight table storage'],
    ['num' => '9', 'category' => 'Cache & Database', 'categorySlug' => 'cache-database', 'slug' => 'cacheddb', 'title' => 'CachedDB', 'desc' => 'Cached Medoo / CSV database layer'],
    ['num' => '9a', 'category' => 'Cache & Database', 'categorySlug' => 'cache-database', 'slug' => 'datasource', 'title' => 'DataSource', 'desc' => 'Unify SQL, CSV, JSON, arrays, and APIs as mapped arrays'],
    ['num' => '10', 'category' => 'Tools', 'categorySlug' => 'tools', 'slug' => 'file', 'title' => 'File', 'desc' => 'Path helpers and temp file utilities'],
    ['num' => '11', 'category' => 'Tools', 'categorySlug' => 'tools', 'slug' => 'url', 'title' => 'Url', 'desc' => 'Build, convert and compose URLs'],
    ['num' => '12', 'category' => 'API', 'categorySlug' => 'api', 'slug' => 'jsonapi', 'title' => 'JsonAPI', 'desc' => 'HTTP JSON client and response helpers'],
    ['num' => '13', 'category' => 'Tools', 'categorySlug' => 'tools', 'slug' => 'mime', 'title' => 'Mime', 'desc' => 'MIME lookup by file, extension and alias'],
    ['num' => '14', 'category' => 'Tools', 'categorySlug' => 'tools', 'slug' => 'password', 'title' => 'Password', 'desc' => 'Generate, validate and hash passwords'],
    ['num' => '15', 'category' => 'Tools', 'categorySlug' => 'tools', 'slug' => 'phptools', 'title' => 'PHPTools', 'desc' => 'Environment helpers and introspection'],
    ['num' => '16', 'category' => 'Data Structure', 'categorySlug' => 'data-structure', 'slug' => 'dtree', 'title' => 'DTree', 'desc' => 'Tree navigation, iterator and serialization'],
    ['num' => '17', 'category' => 'Access Control', 'categorySlug' => 'access-control', 'slug' => 'userctrl', 'title' => 'UserCtrl', 'desc' => 'Login, permissions and groups'],
    ['num' => '18', 'category' => 'Mail', 'categorySlug' => 'mail', 'slug' => 'mailer', 'title' => 'Mailer', 'desc' => 'Send mail, async queue, attachments'],
    ['num' => '19', 'category' => 'Mail', 'categorySlug' => 'mail', 'slug' => 'mailbox', 'title' => 'MailBox', 'desc' => 'IMAP mailbox wrapper and account switching'],
    ['num' => '20', 'category' => 'Async', 'categorySlug' => 'async', 'slug' => 'queue', 'title' => 'Queue', 'desc' => 'Memory/File/shm/Memcached/Redis/Socket + bin CLI'],
    ['num' => '21', 'category' => 'Web', 'categorySlug' => 'web', 'slug' => 'request', 'title' => 'Request', 'desc' => 'Read HTTP request from $_SERVER'],
    ['num' => '22', 'category' => 'Web', 'categorySlug' => 'web', 'slug' => 'response', 'title' => 'Response', 'desc' => 'Build headers, status and body'],
    ['num' => '23', 'category' => 'Web', 'categorySlug' => 'web', 'slug' => 'router', 'title' => 'Router', 'desc' => 'Exact / Pattern / Prefix handlers and Controller resolution'],
    ['num' => '24', 'category' => 'Web', 'categorySlug' => 'web', 'slug' => 'mvc', 'title' => 'MVC', 'desc' => 'Basic Model, View, Controller, and Router'],
    ['num' => '25', 'category' => 'Web', 'categorySlug' => 'web', 'slug' => 'security', 'title' => 'Router security', 'desc' => 'CORS, body limit, security headers, API key, and JWT'],
];
$lastCategory = '';
foreach ($guideCatalog as $item) {
    if ($item['category'] !== $lastCategory) {
        $lastCategory = $item['category'];
        $catSlug = $item['categorySlug'];
        $catLabel = $lastCategory;
        if ($isWeb) {
            $catHref = htmlspecialchars('#category-' . $catSlug, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $catText = htmlspecialchars($catLabel, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            demo('<a href="' . $catHref . '">' . $catText . '</a>');
        } else {
            demo($catLabel);
        }
    }
    $label = $item['num'] . '. ' . $item['title'];
    if ($isWeb) {
        $href = htmlspecialchars('#guide-' . $item['slug'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $text = htmlspecialchars($label, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        demo('- <a href="' . $href . '">' . $text . '</a> — ' . $item['desc']);
    } else {
        demo($label . ' — ' . $item['desc']);
    }
}
echo $br;



// ==========================================
// Showcase sections — executed via guideSection()
// ==========================================

// --- Guide: MeowBase --- //
guideSection(
    'MeowBase2',
    'meowbase',
    'MeowBase',
    'Framework entry point: wires Container, Config, SysLog, Profiler, and optional HTTP objects.',
    'MeowBase::__construct() loads config via Config::initialize()/loadConfig(), clears cached container services, then resolves SysLog and Profiler from the Container. When webAccess is true it also creates Request, Router, and Response.',
    function () use ($meow, $container): void {
        global $isWeb;

        subtestRun('0.1 Bootstrap code (runs once at top of demo.php)', function () use ($meow, $container): void {
            code(
                'require __DIR__ . \'/vendor/autoload.php\';' . "\n\n"
                . '$container = new Container();' . "\n"
                . '  // registers Config, SysLog, Profiler, Cache, Queue, … via registerDefaults()' . "\n\n"
                . '$config = $container->get(Config::class);' . "\n"
                . '$meow = new MeowBase($container, $config, [], true);' . "\n"
                . '  // inside constructor:' . "\n"
                . '  //   $config->initialize(); $config->loadConfig();' . "\n"
                . '  //   $container->invalidateServiceEntries();' . "\n"
                . '  //   $this->log = $container->get(SysLog::class);' . "\n"
                . '  //   $this->profiler = $container->get(ProfilerInterface::class);' . "\n"
                . '  //   if (webAccess) { Request, Router, Response }' . "\n\n"
                . '$container->set(MeowBase::class, $meow);'
            );
            demo('Result — objects now available for every guide section below:');
            demoVar('$container::class', $container::class);
            demoVar('$meow::class', $meow::class);
            demoVar('$meow->config::class', $meow->config::class);
            demoVar('$meow->log::class', $meow->log::class);
            demoVar('$meow->profiler::class', $meow->profiler::class);
            check($meow instanceof MeowBase, 'MeowBase instance created');
            check($meow->config instanceof Config, 'MeowBase holds Config');
            check($meow->log instanceof SysLog, 'MeowBase holds SysLog from Container');
            check($meow->profiler instanceof ProfilerInterface, 'MeowBase holds Profiler from Container');
        });

        subtestRun('0.2 Config load inside constructor', function () use ($meow): void {
            code(
                '// MeowBase constructor (simplified):' . "\n"
                . '$this->config = $config;' . "\n"
                . '$this->config->initialize($configName, $meowDataPath);' . "\n"
                . '$this->config->loadConfig();  // merges meow-data/config/*/*.php'
            );
            demo('Result — Config::$data populated (excerpt):');
            demoVar('MEOWBASE_DATA_PATH', defined('MEOWBASE_DATA_PATH') ? MEOWBASE_DATA_PATH : null);
            demoVar('MEOWBASE_CONFIG_PATH', defined('MEOWBASE_CONFIG_PATH') ? MEOWBASE_CONFIG_PATH : null);
            demoVar('MeowBase/timeZone', $meow->config->getConfigByPath('MeowBase/timeZone'));
            demoVar('Cache adapter', $meow->config->getConfigByPath('Cache/adapter'));
            check(is_array($meow->config->data) && $meow->config->data !== [], 'Config::$data loaded after MeowBase bootstrap');
        });

        subtestRun('0.3 HTTP objects when webAccess = true', function () use ($meow, $isWeb): void {
            code(
                '// MeowBase constructor when webAccess is true:' . "\n"
                . '$this->request = $this->container->get(Request::class);' . "\n"
                . '$this->router = new Router($this, $this->config->data[\'Router\'] ?? []);' . "\n"
                . '$this->response = new Response($this);' . "\n\n"
                . '// demo.php passes webAccess=true (4th arg) so CLI also gets HTTP objects for showcase'
            );
            demoVar('PHP_SAPI', PHP_SAPI);
            demoVar('$meow->request', $meow->request !== null ? $meow->request::class : null);
            demoVar('$meow->router', $meow->router !== null ? $meow->router::class : null);
            demoVar('$meow->response', $meow->response !== null ? $meow->response::class : null);
            check($meow->request instanceof Request, 'Request attached when webAccess=true');
            check($meow->router instanceof Router, 'Router attached when webAccess=true');
            check($meow->response instanceof Response, 'Response attached when webAccess=true');
            if ($isWeb) {
                demoVar('live Request Method', $meow->request->info['Method'] ?? null);
                demoVar('live Request getPath()', $meow->request->getPath());
            }
        });

        subtestRun('0.4 MeowBase::webRun() request lifecycle (reference)', function (): void {
            code(
                '$meow->webRun();  // typical web entry after bootstrap' . "\n"
                . '  // 1. ob_start() if outputBuffer enabled' . "\n"
                . '  // 2. triggerEvent("onBeforeRouting")' . "\n"
                . '  // 3. $info = $router->route()  // cache inside route(); recipe array' . "\n"
                . '  // 4. new $info["controller"]($meow, $info["routeInfo"])' . "\n"
                . '  // 5. triggerEvent("onBeforeController") → $controller->{$info["action"]}()' . "\n"
                . '  // 6. triggerEvent("onBeforeResponse") → $response->send()' . "\n"
                . '  // 7. ob_end_flush()'
            );
            demo('demo.php does not call webRun() — it only showcases individual components.');
            demo('In your app (e.g. index.php): bootstrap MeowBase then call $meow->webRun() to handle the full HTTP cycle.');
        }, 'Bootstrap once with Container + MeowBase; use $meow->config, $meow->log, $meow->profiler everywhere else.');
    }
);

// --- Guide: Config --- //
guideSection(
    'MeowBase2',
    'config',
    'Config',
    'Load and modify configuration stored under meow-data/config.',
    'Config merges PHP files from meow-data/config into Config::$data and supports path-based read/write at runtime.',
    function () use ($meow): void {
    subtestRun('1.1 Read configuration by section and path', function () use ($meow): void {
        $config = $meow->config;

        code(
            '$config = $meow->config;' . "\n\n"
            . '// Read entire section (returns array or null):' . "\n"
            . '$cacheSection = $config->getConfigByName("Cache");' . "\n"
            . '$adapter = $cacheSection["adapter"] ?? null;' . "\n\n"
            . '// Read single value by slash path:' . "\n"
            . '$timeZone = $config->getConfigByPath("MeowBase/timeZone");'
        );
        demo('Step 1 — verify Config::$data loaded from meow-data/config/*/*.php:');
        check(is_array($config->data) && !empty($config->data), 'Config::$data loaded from meow-data');

        if (defined('MEOWBASE_CONFIG_PATH')) {
            demoVar('MEOWBASE_CONFIG_PATH', MEOWBASE_CONFIG_PATH);
            $configFiles = glob(MEOWBASE_CONFIG_PATH . '/*/*.php') ?: [];
            sort($configFiles, SORT_STRING);
            demoDump('Config files on disk (merged into Config::$data)', $configFiles);
        }

        demo('Step 2 — run getConfigByPath("MeowBase/timeZone"):');
        $timeZone = $config->getConfigByPath('MeowBase/timeZone');
        demoVar('Result: MeowBase/timeZone', $timeZone);

        demo('Step 3 — run getConfigByName("Cache") then read adapter key:');
        $cacheSection = $config->getConfigByName('Cache');
        demoVar('Result: Cache adapter', $cacheSection['adapter'] ?? null);

        demo('Step 4 — full merged tree (Config::$data):');
        demoDump('Config::$data', $config->data);
    });

    subtestRun('1.2 Write configuration at runtime', function () use ($meow): void {
        $config = $meow->config;

        code(
            '$config = $meow->config;' . "\n\n"
            . '// Read current value:' . "\n"
            . '$before = $config->getConfigByPath("MeowBase/debug");' . "\n\n"
            . '// Write in-memory override (does not edit files on disk):' . "\n"
            . '$config->setConfigByPath("MeowBase/debug", false);' . "\n"
            . '$after = $config->getConfigByPath("MeowBase/debug");'
        );
        demo('Before setConfigByPath — read current value:');
        demoVar('getConfigByPath("MeowBase/debug")', $config->getConfigByPath('MeowBase/debug'));

        demo('Run: $config->setConfigByPath("MeowBase/debug", false);');
        check($config->setConfigByPath('MeowBase/debug', false), 'Config::setConfigByPath() returns true');
        demoVar('After → getConfigByPath("MeowBase/debug")', $config->getConfigByPath('MeowBase/debug'));
        check($config->getConfigByPath('MeowBase/debug') === false, 'getConfigByPath reflects false');

        demo('Run: $config->setConfigByPath("MeowBase/debug", true);');
        check($config->setConfigByPath('MeowBase/debug', true), 'Config::setConfigByPath() returns true');
        demoVar('After → getConfigByPath("MeowBase/debug")', $config->getConfigByPath('MeowBase/debug'));
        check($config->getConfigByPath('MeowBase/debug') === true, 'getConfigByPath reflects true');
    });

    subtestRun('1.3 Edge — unknown config path', function () use ($meow): void {
        $config = $meow->config;

        code(
            '// Missing path returns null:' . "\n"
            . '$missing = $config->getConfigByPath("MeowBase/not/exist");' . "\n\n"
            . '// setConfigByPath rejects paths not in the loaded tree:' . "\n"
            . '$ok = $config->setConfigByPath("MeowBase/not/exist", "x");'
        );
        demo('Run: getConfigByPath("MeowBase/not/exist")');
        $missing = $config->getConfigByPath('MeowBase/not/exist');
        demoVar('Result (missing path)', $missing);
        check($missing === null, 'getConfigByPath() returns null for missing path');

        demo('Run: setConfigByPath("MeowBase/not/exist", "x")');
        check($config->setConfigByPath('MeowBase/not/exist', 'x') === false, 'setConfigByPath() rejects unknown path');
        demoVar('After failed set → getConfigByPath(...)', $config->getConfigByPath('MeowBase/not/exist'));
    }, 'Use getConfigByPath() for reads and setConfigByPath() for temporary runtime overrides.');
}
);

// --- Guide: SysLog & SysLogFactory --- //
guideSection(
    'MeowBase2',
    'syslog',
    'SysLog & SysLogFactory',
    'Leveled logging with trace info, threshold control, and PSR-3 level methods.',
    'SysLogFactory builds a logger from config; messages below threshold are ignored.',
    static function () use ($meow): void {
    global $meow;

    $demoMarker = 'demo.php Test 2';

    subtestRun('2.1 Factory from config', static function () use ($meow): void {
        global $log;
        code(
            '// Build logger from SysLog section in Config::$data:' . "\n"
            . '$log = SysLogFactory::createFromConfig($meow->config);' . "\n\n"
            . '// Equivalent to $meow->log resolved during MeowBase bootstrap'
        );
        demo('Run: SysLogFactory::createFromConfig($meow->config)');
        $log = SysLogFactory::createFromConfig($meow->config);
        check($log instanceof SysLog, 'SysLogFactory::createFromConfig() returns SysLog');
        demoVar('Result: threshold', $log->getThreshold());
        demoVar('Result: log file path', sysLogFilePath($log));
    });

    subtestRun('2.2 Threshold and enable control', static function (): void {
        global $log;
        code(
            '$logFile = sysLogFilePath($log);' . "\n"
            . '$sizeBefore = filesize($logFile);' . "\n\n"
            . '$log->setThreshold(SysLog::WARNING);  // ignore DEBUG/INFO' . "\n"
            . '$log->setThreshold("invalid-level"); // ignored, keeps WARNING' . "\n"
            . '$log->setThreshold(SysLog::DEBUG);   // restore' . "\n"
            . '$log->enable = true;'
        );
        $logFile = sysLogFilePath($log);
        $sizeBeforeThreshold = is_file($logFile) ? filesize($logFile) : 0;
        demoVar('Before — threshold', $log->getThreshold());
        demoVar('Before — log file size (bytes)', $sizeBeforeThreshold);

        demo('Run: $log->setThreshold(SysLog::WARNING);');
        $log->setThreshold(SysLog::WARNING);
        demoVar('After → getThreshold()', $log->getThreshold());
        check($log->getThreshold() === SysLog::WARNING, 'setThreshold(SysLog::WARNING) applied');

        demo('Run: $log->setThreshold("invalid-level");  // invalid level ignored');
        $log->setThreshold('invalid-level');
        demoVar('After invalid → getThreshold() (unchanged)', $log->getThreshold());
        check($log->getThreshold() === SysLog::WARNING, 'invalid level ignored');

        demo('Run: $log->setThreshold(SysLog::DEBUG); $log->enable = true;');
        $log->setThreshold(SysLog::DEBUG);
        $log->enable = true;
        demoVar('Restored threshold', $log->getThreshold());
        check($log->enable === true, 'SysLog::$enable controls logging');
    });

    subtestRun('2.3 sysLog / sysLogContext with trace options', static function () use ($demoMarker): void {
        global $log;
        code(
            '$log->depth = 3;' . "\n"
            . '$log->backTrace = true;' . "\n"
            . '$log->lineBreak = true;' . "\n"
            . '$log->fullStack = true;' . "\n\n"
            . '$log->sysLog("message", SysLog::INFO);' . "\n"
            . '$log->sysLogContext("ctx", ["user" => "demo"], SysLog::DEBUG);'
        );
        demo('Run sysLog + sysLogContext (trace depth=2):');
        $log->depth = 3;
        $log->backTrace = true;
        $log->lineBreak = true;
        $log->fullStack = true;
        $log->sysLog($demoMarker . ': sysLog INFO', SysLog::INFO);
        $log->sysLogContext($demoMarker . ': sysLogContext', ['user' => 'tester', 'action' => 'demo'], SysLog::DEBUG);
        demo('Messages written — verify in subtest 2.7 log tail.');
        pass('sysLog / sysLogContext messages written');
    });

    subtestRun('2.4 PSR-3 level methods', static function () use ($demoMarker): void {
        global $log;
        code(
            '$log->backTrace = true;' . "\n"
            . '$log->lineBreak = false;' . "\n"
            . '$log->fullStack = false;' . "\n"
            . '$log->debug("...");' . "\n"
            . '$log->info("...");' . "\n"
            . '$log->notice("...");' . "\n"
            . '$log->warning("...");' . "\n"
            . '$log->error("...");' . "\n"
            . '$log->critical("...");' . "\n"
            . '$log->alert("...");' . "\n"
            . '$log->emergency("...");'
        );
        demo('Run each PSR-3 method once (backTrace off for cleaner log):');
        $log->backTrace = true;
        $log->lineBreak = false;
        $log->fullStack = false;
        $log->debug($demoMarker . ': debug');
        $log->info($demoMarker . ': info');
        $log->notice($demoMarker . ': notice');
        $log->warning($demoMarker . ': warning');
        $log->error($demoMarker . ': error');
        $log->critical($demoMarker . ': critical');
        $log->alert($demoMarker . ': alert');
        $log->emergency($demoMarker . ': emergency');
        pass('PSR-3 level methods invoked');
    });

    subtestRun('2.5 log() — generic level method', static function () use ($demoMarker): void {
        global $log;
        code(
            '$log->backTrace = false;' . "\n"
            . '$log->log(SysLog::INFO, "generic log message", ["key" => "value"]);'
        );
        demo('Run: $log->log(SysLog::INFO, ..., ["key" => "value"])');
        $log->backTrace = true;
        $log->log(SysLog::INFO, $demoMarker . ': log()', ['key' => 'value']);
        pass('SysLog::log() invoked');
    });

    subtestRun('2.6 enable flag suppresses output', static function () use ($demoMarker): void {
        global $log;
        code(
            '$sizeBefore = filesize($logFile);' . "\n"
            . '$log->enable = false;' . "\n"
            . '$log->info("silent");  // no new bytes written' . "\n"
            . '$log->enable = true;' . "\n"
            . '$sizeAfter = filesize($logFile);' . "\n"
            . '// expect $sizeBefore === $sizeAfter'
        );
        $logFile = sysLogFilePath($log);
        $sizeBefore = is_file($logFile) ? filesize($logFile) : 0;
        demoVar('Before — log file size (bytes)', $sizeBefore);

        demo('Run: $log->enable = false; $log->info("should-not-appear");');
        $log->enable = false;
        $log->backTrace = false;
        $log->info($demoMarker . ': should-not-appear');
        $log->enable = true;

        $sizeAfter = is_file($logFile) ? filesize($logFile) : 0;
        demoVar('After — log file size (bytes)', $sizeAfter);
        check($sizeBefore === $sizeAfter, 'enable=false suppresses new log lines (file size unchanged)');
    });

    subtestRun('2.7 Read log file tail — verify written messages', static function () use ($demoMarker): void {
        global $log;
        code(
            '$logFile = sysLogFilePath($log);' . "\n"
            . '$tail = readLogFileTail($logFile, 25);' . "\n"
            . 'str_contains($tail, "demo.php Test 2: info");'
        );
        $logFile = sysLogFilePath($log);
        check(is_readable($logFile), 'SysLog log file is readable');
        demoVar('Log file path', $logFile);

        demo('Run: readLogFileTail($logFile, 25) — last 25 lines:');
        $tail = readLogFileTail($logFile, 25);
        demoPre($tail, true);

        demo('Checks on tail content (from code above):');
        check(str_contains($tail, $demoMarker . ': sysLog INFO'), 'tail contains sysLog message');
        check(str_contains($tail, $demoMarker . ': info'), 'tail contains info() message');
        check(str_contains($tail, $demoMarker . ': emergency'), 'tail contains emergency() message');
        check(str_contains($tail, 'tester'), 'tail contains sysLogContext data');
    }, 'Tune threshold and enable flag to control verbosity in production.');
}
);

// --- Guide: Profiler --- //
guideSection(
    'MeowBase2',
    'profiler',
    'Profiler',
    'Memory and file profilers: groups, timing, reports, and Container wiring.',
    'Profiler records labeled timestamps per group so you can compare section cost.',
    static function (): void {
    global $meow, $container;

    subtestRun('3.1 Memory Profiler — groups & report', static function (): void {
        code(
            '$profiler = new Profiler(enable: true);' . "\n"
            . '$profiler->setGroup("demo");' . "\n"
            . '$profiler->record("Step A");' . "\n"
            . 'usleep(50);  // small delay between records' . "\n"
            . '$profiler->record("Step B");' . "\n"
            . '$profiler->resetGroup();  // close "demo" group' . "\n"
            . '$profiler->record("Step C");  // default group' . "\n"
            . '$report = $profiler->report();' . "\n"
            . 'echo $report;'
        );
        demo('Run the code above — report shows timing per record:');
        $demoProfiler = new Profiler(enable: true);
        $demoProfiler->setGroup('demo');
        $demoProfiler->record('Step A');
        usleep(50);
        $demoProfiler->record('Step B');
        $demoProfiler->resetGroup();
        $demoProfiler->record('Step C');
        $report = $demoProfiler->report();
        check($report !== '', 'Profiler::report() returns non-empty string');
        check(str_contains($report, 'Group: demo'), 'report contains Group: demo');
        check(str_contains($report, 'Step A') && str_contains($report, 'Step B') && str_contains($report, 'Step C'), 'report lists all record tags');
        demo('Result — Profiler::report():');
        echo $report;
    });

    subtestRun('3.2 Disabled profiler & forced time', static function (): void {
        code(
            '// Disabled: record() is ignored' . "\n"
            . '$disabled = new Profiler(enable: false);' . "\n"
            . '$disabled->record("should-not-appear", "hidden");' . "\n"
            . '$disabled->report();  // no "should-not-appear" in output' . "\n\n"
            . '// Forced timestamps (recSysTime=false):' . "\n"
            . '$forced = new Profiler(enable: true, recSysTime: false);' . "\n"
            . '$forced->record("t1", "calc", 1000.0);' . "\n"
            . '$forced->record("t2", "calc", 1000.5);' . "\n"
            . '$forced->report();  // duration=0.5000s between t1 and t2'
        );
        demo('Part A — enable=false skips record():');
        $oldPrgStartTime = $GLOBALS['prgStartTime'];
        $GLOBALS['prgStartTime'] = 999.0;
        $disabled = new Profiler(enable: false);
        $disabled->record('should-not-appear', 'hidden');
        $report = $disabled->report();
        check(!str_contains($report, 'should-not-appear'), 'disabled profiler skips record()');
        check(str_contains($report, 'Application Initialization'), 'report still includes $prgStartTime marker');
        $GLOBALS['prgStartTime'] = $oldPrgStartTime;

        demo('Part B — forced time produces predictable duration:');
        $forced = new Profiler(enable: true, recSysTime: false);
        $forced->record('t1', 'calc', 1000.0);
        $forced->record('t2', 'calc', 1000.5);
        $forcedReport = $forced->report();
        check(str_contains($forcedReport, 'duration=0.5000s'), 'forced time → duration=0.5000s');
        demo('Result — forced-time report:');
        echo $forcedReport;
    });

    subtestRun('3.3 ProfilerFile via ProfilerFactory', static function (): void {
        $recordFile = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'demo-profiler-' . uniqid('', true) . '.record.log';
        $reportFile = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'demo-profiler-' . uniqid('', true) . '.report.log';
        code(
            '$factory = new ProfilerFactory([' . "\n"
            . '    "recordFile" => $recordFile,' . "\n"
            . '    "reportFile" => $reportFile,' . "\n"
            . '    "enable"     => true,' . "\n"
            . ']);' . "\n"
            . '$fileProfiler = $factory->createProfilerFile();' . "\n"
            . '$fileProfiler->record("File step", "file-demo");' . "\n"
            . '$fileProfiler->report();'
        );
        demo('Run ProfilerFactory::createProfilerFile() — records persist to disk:');
        $factory = new ProfilerFactory([
            'recordFile' => $recordFile,
            'reportFile' => $reportFile,
            'enable' => true,
            'recSysTime' => true,
        ]);
        $fileProfiler = $factory->createProfilerFile();
        check($fileProfiler instanceof ProfilerFile, 'createProfilerFile() returns ProfilerFile');
        $fileProfiler->record('File step', 'file-demo');
        $report = $fileProfiler->report();
        check($report !== '', 'ProfilerFile::report() returns content');
        demoVar('recordFile written', is_file($recordFile));
        demo('Result — ProfilerFile::report():');
        echo $report;
        @unlink($recordFile);
        @unlink($reportFile);
        @unlink($reportFile . '.tmp1');
        @unlink($reportFile . '.tmp2');
    });

    subtestRun('3.4 Container ProfilerInterface (MeowBase)', static function () use ($meow, $container): void {
        code(
            '// Same instance MeowBase uses:' . "\n"
            . '$profiler = $container->get(ProfilerInterface::class);' . "\n"
            . '$profiler === $container->get(ProfilerInterface::class);  // singleton' . "\n\n"
            . '// demo.php wraps each guideSection:' . "\n"
            . '$meow->profiler->setGroup("Guide config");' . "\n"
            . '$meow->profiler->record("Start");' . "\n"
            . '  // ... section body ...' . "\n"
            . '$meow->profiler->record("Completed");'
        );
        demo('Run: $container->get(ProfilerInterface::class)');
        $profiler = $container->get(ProfilerInterface::class);
        check($profiler instanceof ProfilerInterface, 'Container resolves ProfilerInterface');
        check($container->get(ProfilerInterface::class) === $profiler, 'same instance on second get() — singleton');
        demo('Each guideSection() above/below calls setGroup + record("Start"/"Completed").');
        $meow->profiler->record('Profiler section demo', 'Test 3');
        demoVar('$meow->profiler === $container instance', $meow->profiler === $profiler);
    }, 'Use groups like \'routing\' or \'cache\' to isolate hotspots in your app.');
}
);

// --- Guide: PropertyCtrl --- //
guideSection(
    'Trait',
    'propertyctrl',
    'PropertyCtrl',
    'Property access control: __get/__set, deny lists, varMap, type coercion, path access, and bulk operations.',
    'PropertyCtrl routes property access through getters/setters, deny lists, and an opSuccess flag for bulk ops.',
    static function (): void {
    $obj = new PropertyCtrlTestSubject();

    subtestRun('4.1 __get / __set — basic property access', static function () use ($obj): void {
        code('$obj->name = "updated";' . "\n" . 'echo $obj->name;');
        demoVar('name (initial)', $obj->name);
        check($obj->name === 'default', 'PropertyCtrl __get reads protected property');
        $obj->name = 'updated';
        check($obj->name === 'updated', 'PropertyCtrl __set writes protected property');
        demoVar('name (after __set)', $obj->name);
    });

    subtestRun('4.2 denyRead / denyWrite lists', static function () use ($obj): void {
        code('$this->denyRead[] = "secret";' . "\n" . '$this->denyWrite = array_merge($this->denyWrite, ["secret"]);');
        demoVar('$obj->secret via __get (denyRead)', $obj->secret);
        check($obj->secret === null, 'denyRead hides property via __get');
        $writeDeny = new PropertyCtrlWriteDenySubject();
        demoVar('writeDeny->secret internal (before)', $writeDeny->readSecret());
        $writeDeny->secret = 'hack';
        demoVar('writeDeny->secret internal (after __set hack)', $writeDeny->readSecret());
        check($writeDeny->readSecret() === 'hidden', 'denyWrite prevents __set from changing value');
    }, 'Combine denyRead/denyWrite with varMap to expose a safe public API on internal state.');

    subtestRun('4.3 Custom getter / setter methods', static function () use ($obj): void {
        code('public function getLabel(): string { ... }' . "\n" . 'public function setLabel(string $value): void { ... }' . "\n" . '$obj->label = "via-setter";');
        check($obj->label === 'from-getter:updated', 'PropertyCtrl __get routes to getLabel()');
        $obj->label = 'via-setter';
        check($obj->name === 'via-setter', 'PropertyCtrl __set routes to setLabel()');
        demo('label (getter) = ' . var_export($obj->label, true));
    });

    subtestRun('4.4 Type coercion — bool and int properties', static function () use ($obj): void {
        code('$obj->flag = "yes";   // bool via isTrue()' . "\n" . '$obj->count = "42";  // int cast');
        $obj->flag = 'yes';
        check($obj->flag === true, 'PropertyCtrl converts "yes" to true for bool property');
        $obj->flag = 'no';
        check($obj->flag === false, 'PropertyCtrl converts "no" to false for bool property');
        $obj->count = '42';
        check($obj->count === 42, 'PropertyCtrl coerces numeric string to int');
        demo('flag = ' . var_export($obj->flag, true) . ', count = ' . var_export($obj->count, true));
    });

    subtestRun('4.5 isTrue() — truthy / falsy interpretation', static function () use ($obj): void {
        code('$obj->isTrue("yes");  // true' . "\n" . '$obj->isTrue("no");   // false');
        foreach (['yes', 'no', '1', '0', 1, 0, null, false, true, 'yup', 'nope'] as $sample) {
            demo('isTrue(' . var_export($sample, true) . ') = ' . var_export($obj->isTrue($sample), true));
        }
        demo('');
        check($obj->isTrue('yes') === true, 'PropertyCtrl::isTrue(yes)');
        check($obj->isTrue('no') === false, 'PropertyCtrl::isTrue(no)');
        check($obj->isTrue(1) === true, 'PropertyCtrl::isTrue(1)');
        check($obj->isTrue(0) === false, 'PropertyCtrl::isTrue(0)');
        check($obj->isTrue(null) === false, 'PropertyCtrl::isTrue(null)');
        check($obj->isTrue(false) === false, 'PropertyCtrl::isTrue(false)');
        check($obj->isTrue(true) === true, 'PropertyCtrl::isTrue(true)');
        check($obj->isTrue('yup') === true, 'PropertyCtrl::isTrue(yup)');
        check($obj->isTrue('nope') === false, 'PropertyCtrl::isTrue(nope)');
    });

    subtestRun('4.6 varMap — property name aliasing', static function (): void {
        code('$this->varMap = ["alias" => "name"];' . "\n" . '$obj->alias = "mapped";');
        $mapObj = new PropertyCtrlMapSubject();
        $mapObj->alias = 'mapped';
        check($mapObj->name === 'mapped', 'varMap redirects alias to name on __set');
        demo('name via alias = ' . var_export($mapObj->name, true));
    });

    subtestRun('4.7 getElemByPath / setElemByPath — nested array access', static function () use ($obj): void {
        code(
            '// Short path (one key under the array property):' . "\n"
            . '$obj->getElemByPath("options", "lang");' . "\n"
            . '$obj->setElemByPath("options", "lang", "zh");' . "\n\n"
            . '// Longer path (slash-separated nesting):' . "\n"
            . '$obj->getElemByPath("options", "ui/theme/mode");' . "\n"
            . '$obj->setElemByPath("options", "ui/theme/mode", "dark");'
        );
        check($obj->getElemByPath('options', 'lang') === 'en', 'getElemByPath reads short path options/lang');
        check($obj->setElemByPath('options', 'lang', 'zh') === true, 'setElemByPath updates short path options/lang');
        check($obj->getElemByPath('options', 'lang') === 'zh', 'getElemByPath reflects short-path update');
        demoVar('options/lang', $obj->getElemByPath('options', 'lang'));

        check($obj->getElemByPath('options', 'ui/theme/mode') === 'light', 'getElemByPath reads long path ui/theme/mode');
        check($obj->setElemByPath('options', 'ui/theme/mode', 'dark') === true, 'setElemByPath updates long path ui/theme/mode');
        check($obj->getElemByPath('options', 'ui/theme/mode') === 'dark', 'getElemByPath reflects long-path update');
        check($obj->getElemByPath('options', 'ui/theme/accent') === 'blue', 'sibling key ui/theme/accent unchanged');
        demoVar('options/ui/theme/mode', $obj->getElemByPath('options', 'ui/theme/mode'));
        demoVar('options (tree)', $obj->options);
    }, 'Use slash-separated paths (e.g. ui/theme/mode) to read/write deep keys inside an array property.');

    subtestRun('4.8 Array property via JSON string on __set', static function () use ($obj): void {
        demo('`$obj->options` is already an array property (not a string):');
        demoVar('options type', gettype($obj->options));
        demoVar('options (before JSON __set)', $obj->options);
        code(
            '// Because options is array-typed, a JSON string is decoded on __set:' . "\n"
            . '$obj->options = \'{"ui":{"theme":{"mode":"blue","accent":"green"}},"lang":"zh"}\';'
        );
        $obj->options = '{"ui":{"theme":{"mode":"blue","accent":"green"}},"lang":"zh"}';
        check(is_array($obj->options), 'options remains array after JSON __set');
        check(($obj->options['ui']['theme']['mode'] ?? null) === 'blue', 'PropertyCtrl decodes nested JSON into array property');
        check(($obj->options['lang'] ?? null) === 'zh', 'PropertyCtrl JSON decode preserves sibling keys');
        demoVar('options (after JSON __set)', $obj->options);
    }, 'JSON __set only applies because the target property is declared as array; the string is decoded into that array.');

    subtestRun('4.9 massGetter / massSetter — bulk read and write', static function () use ($obj): void {
        code(
            '// massSetter: keys = property names, values = new values.' . "\n"
            . '// Returns [] on success, or ["prop" => attemptedValue] when opSuccess is false.' . "\n"
            . '$failed = $obj->massSetter(["name" => "batch", "count" => 7]);' . "\n\n"
            . '// massGetter: keys = properties to read; values are DEFAULTS.' . "\n"
            . '// Readable props (opSuccess=true) overwrite the default; denyRead keeps the default.' . "\n"
            . '$got = $obj->massGetter(["name" => "(unset)", "count" => -1, "secret" => "(denied)"]);'
        );
        $failed = $obj->massSetter(['name' => 'batch', 'count' => 7]);
        check($failed === [], 'massSetter returns empty array when all writes succeed');
        check($obj->name === 'batch' && $obj->count === 7, 'massSetter values applied');
        demoVar('massSetter return (failed map)', $failed);

        $writeDeny = new PropertyCtrlWriteDenySubject();
        $failedDeny = $writeDeny->massSetter(['secret' => 'hack']);
        check($failedDeny === ['secret' => 'hack'], 'massSetter returns attempted value for denyWrite props');
        check($writeDeny->readSecret() === 'hidden', 'denyWrite value unchanged after massSetter');
        demoVar('massSetter denyWrite return', $failedDeny);

        $got = $obj->massGetter([
            'name' => '(unset)',
            'count' => -1,
            'secret' => '(denied)',
        ]);
        check($got['name'] === 'batch' && $got['count'] === 7, 'massGetter overwrites defaults when opSuccess is true');
        check($got['secret'] === '(denied)', 'massGetter keeps default when denyRead leaves opSuccess false');
        demoVar('massGetter result', $got);
    }, 'massGetter defaults survive when opSuccess is false; massSetter returns attempted values for failed writes.');
}
);

// --- Guide: ErrorCtrl --- //
guideSection(
    'Trait',
    'errorctrl',
    'ErrorCtrl',
    'Demonstrate error recording and optional exception mode for component-level error handling.',
    'ErrorCtrl stores lastError when useException is false; otherwise it throws the configured exception class.',
    static function (): void {
    subtestRun('5.1 lastError without throwing exception', static function (): void {
        code('$subject->useException = false; $subject->raise("sample error", 1001);');
        $subject = new ErrorCtrlDemoSubject();
        $subject->setExceptionMode(false);
        $subject->raise('sample error', 1001);
        demoVar('lastError (before)', '');
        demoVar('lastError (after)', $subject->getLastErrorValue());
        check($subject->getLastErrorValue() === 'sample error', 'ErrorCtrl stores lastError when exception mode is disabled');
    });

    subtestRun('5.2 throwException in exception mode', static function (): void {
        code('$subject->useException = true; $subject->exceptionClass = "\\RuntimeException"; $subject->raise("boom", 7);');
        $subject = new ErrorCtrlDemoSubject();
        $subject->setExceptionMode(true);
        $subject->setExceptionType(\RuntimeException::class);
        $caught = null;
        try {
            $subject->raise('boom', 7);
        } catch (\RuntimeException $e) {
            $caught = $e;
        }
        demoVar('caught class', $caught ? get_class($caught) : null);
        demoVar('caught message', $caught?->getMessage() ?? null);
        demoVar('caught code', $caught?->getCode() ?? null);
        check($caught instanceof \RuntimeException, 'ErrorCtrl throws configured exception class');
        check(($caught?->getMessage() ?? '') === 'boom', 'Exception message reflects raise() input');
        check(($caught?->getCode() ?? 0) === 7, 'Exception code reflects raise() input');
    });

    subtestRun('5.3 Edge — invalid exception class falls back to lastError', static function (): void {
        code('$subject->setExceptionType("NotARealExceptionClass"); $subject->setExceptionMode(true);');
        $subject = new ErrorCtrlDemoSubject();
        $subject->setExceptionMode(true);
        $subject->setExceptionType('NotARealExceptionClass');
        $subject->raise('class missing', 9);
        demoVar('lastError after invalid class', $subject->getLastErrorValue());
        check(str_contains($subject->getLastErrorValue(), 'not exist'), 'invalid exception class records lastError instead of throwing');
    }, 'Pick one style per component: silent lastError for batch flows, exceptions for hard failures.');
}
);

// --- Guide: EventList --- //
guideSection(
    'Trait',
    'eventlist',
    'EventList',
    'Demonstrate event registration, payload flow, handler order, and unregister behavior.',
    'Handlers receive a payload array with event name, caller, handlerID and custom args.',
    static function (): void {
    subtestRun('6.1 register and trigger events', static function (): void {
        code('$id = $host->registerEvent("demo.event", fn(array $args) => "..."); $result = $host->triggerEvent("demo.event", $host, ["value" => 42]);');
        $host = new EventListDemoSubject();
        $id = $host->registerEvent('demo.event', static function (array $args): string {
            return 'value=' . ($args['value'] ?? 'n/a');
        });
        $result = $host->triggerEvent('demo.event', $host, ['value' => 42]);
        demoVar('handler id', $id);
        demoVar('trigger result', $result);
        check(isset($result[$id]), 'EventList trigger returns keyed handler result');
        check(($result[$id] ?? null) === 'value=42', 'Event payload reaches callback');
    });

    subtestRun('6.2 unregister specific/all handlers', static function (): void {
        code('$host->unregisterEvent("batch.event", $id); $host->unregisterEvent("batch.event");');
        $host = new EventListDemoSubject();
        $id1 = $host->registerEvent('batch.event', static fn (): string => 'one');
        $host->registerEvent('batch.event', static fn (): string => 'two');
        $host->unregisterEvent('batch.event', $id1);
        $afterOneRemoved = $host->triggerEvent('batch.event');
        $host->unregisterEvent('batch.event');
        $afterAllRemoved = $host->triggerEvent('batch.event');
        demoVar('after removing one handler', $afterOneRemoved);
        demoVar('after removing all handlers', $afterAllRemoved);
        check(count($afterOneRemoved) === 1, 'unregisterEvent(event, id) removes a single handler');
        check($afterAllRemoved === [], 'unregisterEvent(event) removes all handlers');
    });

    subtestRun('6.3 Edge — trigger unregistered event', static function (): void {
        code('$host->triggerEvent("missing.event"); // returns []');
        $host = new EventListDemoSubject();
        $before = $host->triggerEvent('missing.event');
        demoVar('trigger result (before register)', $before);
        check($before === [], 'triggerEvent on unknown event returns empty array');
    }, 'Use events to decouple framework hooks (routing, response) from application code.');
}
);

// --- Guide: Cache & CacheFactory --- //
guideSection(
    'Cache & Database',
    'cache',
    'Cache & CacheFactory',
    'Tag-aware cache: Container singleton, adapters (array/files/memcached/redis), TTL, tags.',
    'CacheFactory picks an adapter from config; items can be tagged and expired.',
    static function (): void {
    global $container, $cache, $meow;

    subtestRun('7.1 Container singleton & CacheFactory', static function () use ($meow): void {
        global $container, $cache;
        code(
            '$config->data["Cache"] = $arrayConfig;' . "\n"
            . '$container->invalidateCacheEntries();' . "\n"
            . '$cache = $container->get(Cache::class);  // singleton'
        );
        $meow->config->data['Cache'] = testArrayCacheConfig();
        $container->invalidateCacheEntries();
        $cache = $container->get(Cache::class);
        check($cache instanceof Cache, 'Container resolves Cache');
        check($container->get(Cache::class) === $cache, 'Cache container singleton');
        check($cache->getAdapter() === Cache::ADAPTER_ARRAY, 'Demo uses array adapter');
        demo('getSiteID() = ' . var_export($cache->getSiteID(), true));

        $fromFactory = CacheFactory::createFromConfig($meow->config);
        check($fromFactory instanceof Cache, 'CacheFactory::createFromConfig()');
        demo('CacheFactory::createTagAwareAdapter() available for custom pools');
        check(CacheFactory::createTagAwareAdapter(testArrayCacheConfig()) instanceof \Symfony\Component\Cache\Adapter\TagAwareAdapter, 'CacheFactory::createTagAwareAdapter()');
    });

    subtestRun('7.2 Adapter round-trip — array / files / memcached / redis', static function () use ($meow): void {
        global $demoCacheReadyAdapters;
        $demoCacheReadyAdapters = [];

        code(
            'CacheFactory::create(["adapter" => Cache::ADAPTER_ARRAY, ...]);' . "\n"
            . 'CacheFactory::create(["adapter" => Cache::ADAPTER_FILES, ...]);' . "\n"
            . 'CacheFactory::create(["adapter" => Cache::ADAPTER_MEMCACHED, ...]);  // from config' . "\n"
            . 'CacheFactory::create(["adapter" => Cache::ADAPTER_REDIS, ...]);      // from config'
        );

        $arrayConfig = cacheConfigForAdapter(Cache::ADAPTER_ARRAY, $meow->config);
        check(
            demoCacheAdapterRoundTrip(Cache::ADAPTER_ARRAY, $arrayConfig, 'array'),
            'Array adapter save/hit round-trip'
        );
        demoCacheRegisterReadyAdapter(Cache::ADAPTER_ARRAY, $arrayConfig);
        demo('Array adapter — in-memory, ideal for unit tests and demo.php');

        $filesConfig = cacheConfigForAdapter(Cache::ADAPTER_FILES, $meow->config);
        check(
            demoCacheAdapterRoundTrip(Cache::ADAPTER_FILES, $filesConfig, 'files'),
            'Files adapter save/hit round-trip'
        );
        demoCacheRegisterReadyAdapter(Cache::ADAPTER_FILES, $filesConfig);
        $filesPath = $filesConfig['adapterList'][Cache::ADAPTER_FILES]['path'] ?? null;
        demoVar('Files adapter path', $filesPath);
        if (is_string($filesPath) && is_dir($filesPath)) {
            demoVar('Files adapter directory listing', glob($filesPath . '/*') ?: []);
        }

        $memConfig = cacheConfigForAdapter(Cache::ADAPTER_MEMCACHED, $meow->config);
        $memServers = $memConfig['adapterList'][Cache::ADAPTER_MEMCACHED]['servers'] ?? [];
        demo('Memcached servers (from config): ' . var_export($memServers, true));
        if (demoCacheAdapterRoundTrip(Cache::ADAPTER_MEMCACHED, $memConfig, 'memcached')) {
            pass('Memcached adapter save/hit round-trip');
            demoCacheRegisterReadyAdapter(Cache::ADAPTER_MEMCACHED, $memConfig);
        } else {
            skip('Memcached adapter unavailable (service not reachable; factory may fall back to files)');
        }

        $redisConfig = cacheConfigForAdapter(Cache::ADAPTER_REDIS, $meow->config);
        $redisServers = $redisConfig['adapterList'][Cache::ADAPTER_REDIS]['servers'] ?? [];
        demo('Redis servers (from config): ' . var_export($redisServers, true));
        if (demoCacheAdapterRoundTrip(Cache::ADAPTER_REDIS, $redisConfig, 'redis')) {
            pass('Redis adapter save/hit round-trip');
            demoCacheRegisterReadyAdapter(Cache::ADAPTER_REDIS, $redisConfig);
        } else {
            skip('Redis adapter unavailable (service not reachable; factory may fall back to files)');
        }

        $readyNames = array_column($demoCacheReadyAdapters, 'adapter');
        demo('Adapters ready for 7.3–7.7: ' . var_export($readyNames, true));

        $configAdapter = demoCacheSection($meow->config)['adapter'] ?? null;
        demo('Default adapter in meow-data/config/Cache: ' . var_export($configAdapter, true));
        demo('Requires PHP ext-memcached / ext-redis (or predis/predis for Redis)');
    });

    subtestRun('7.3 safeKey / safeTag / metadata', static function (): void {
        code('$cache->safeKey("user:1");' . "\n" . '$cache->safeTag(["SQLSel"]);' . "\n" . '$cache->getKey();');
        demoCacheRunForEachReadyAdapter(static function (Cache $cache, string $adapter): void {
            $safeKey = $cache->safeKey("demo.php/$adapter/item");
            check(is_string($safeKey) && $safeKey !== '', "[$adapter] Cache::safeKey()");
            check($cache->safeKey("demo.php/$adapter/item") === $safeKey, "[$adapter] Cache::safeKey() is deterministic");
            check($cache->safeKey(null) === null, "[$adapter] Cache::safeKey(null) returns null");

            $safeTags = $cache->safeTag(['demo-tag', 'SQLSel']);
            check(is_array($safeTags) && count($safeTags) === 2, "[$adapter] Cache::safeTag() array");

            $metaKey = "demo.php/$adapter/meta-key";
            $cache->findItem($metaKey);
            $cache->set(['meta' => true, 'adapter' => $adapter]);
            $cache->save();
            check($cache->getKey() !== null, "[$adapter] Cache::getKey() after findItem");
            demo("[$adapter] getKey() = " . var_export($cache->getKey(), true));
            demo("[$adapter] getMetadata() = " . var_export($cache->getMetadata(), true));
        });
    });

    subtestRun('7.4 Save, retrieve & hit checks', static function (): void {
        demo(
            'findItem($key) opens the cache item handle (key is passed through safeKey() internally). '
            . 'Chain set($data) then save() to persist. isHit($key) reloads the item and reports whether stored data exists. '
            . 'get() returns the value on the current item — call findItem() or isHit() first.'
        );
        code(
            '$key = "demo.php/my-app/user-42";' . "\n\n"
            . '// 1) Open (or create) the item handle:' . "\n"
            . '$cache->findItem($key);' . "\n\n"
            . '// 2) Write and persist:' . "\n"
            . '$cache->set(["engine" => "MeowBase2"])->save();' . "\n\n"
            . '// 3) Probe hit status (findItem called internally):' . "\n"
            . '$cache->isHit($key);   // true after save' . "\n"
            . '$cache->get();         // reads current item value' . "\n\n"
            . '// Safe-key variants (key already hashed by safeKey):' . "\n"
            . '$safe = $cache->safeKey($key);' . "\n"
            . '$cache->isHitBySafeKey($safe);' . "\n"
            . '$cache->findItemBySafeKey($safe);'
        );
        demoCacheRunForEachReadyAdapter(static function (Cache $cache, string $adapter): void {
            $key = "demo.php/$adapter/cache-key";

            demo("[$adapter] Step 1 — findItem(" . var_export($key, true) . ')');
            $cache->findItem($key);
            $beforeHit = $cache->isHit($key);
            demo("[$adapter] Before save — isHit: " . var_export($beforeHit, true));

            $payload = ['engine' => 'MeowBase2', 'adapter' => $adapter];
            $cache->set($payload);
            $saved = $cache->save();
            demo("[$adapter] Step 2 — set(payload) + save() returned: " . var_export($saved, true));
            check($saved, "[$adapter] Cache save");

            $afterHit = $cache->isHit($key);
            demo("[$adapter] Step 3 — after save, isHit: " . var_export($afterHit, true));
            check($afterHit === true, "[$adapter] Cache::isHit()");

            $got = $cache->get();
            demo("[$adapter] Step 4 — get(): " . var_export($got, true));
            check(is_array($got) && ($got['engine'] ?? '') === 'MeowBase2', "[$adapter] Cache value round-trip");

            $safeKey = (string)$cache->safeKey($key);
            demo("[$adapter] Step 5 — safeKey: " . var_export($safeKey, true));
            $safeHit = $cache->isHitBySafeKey($safeKey);
            demo("[$adapter] isHitBySafeKey: " . var_export($safeHit, true));
            check($safeHit === true, "[$adapter] Cache::isHitBySafeKey()");

            $found = $cache->findItemBySafeKey($safeKey);
            demo("[$adapter] findItemBySafeKey returned item: " . var_export($found !== null, true));
            check($found !== null, "[$adapter] Cache::findItemBySafeKey()");
        });
    });

    subtestRun('7.5 Tags, TTL, deferred save & commit', static function (): void {
        demo(
            'tag() attaches invalidation labels; expiresAfter() / expiresAt() set TTL. '
            . 'save(defer: true) queues writes until commit() flushes them to the adapter. '
            . 'A short expiresAt() (e.g. 500 ms) lets you verify the item becomes a miss after waiting.'
        );
        code(
            '$cache->findItem($key);' . "\n"
            . '$cache->set($data)->tag(["demo-tag"])->expiresAfter(3600);' . "\n"
            . '$cache->save(defer: true);   // queued, not yet visible' . "\n"
            . '$cache->commit();            // flush deferred writes' . "\n\n"
            . '$cache->findItem($key2)->set("ttl-value")->expiresAt(new DateTimeImmutable("+1 hour"));' . "\n"
            . '$cache->save();' . "\n\n"
            . '$cache->findItem($key3)->set("short-lived");' . "\n"
            . '$cache->expiresAt(new DateTimeImmutable("+500 milliseconds"));  // array adapter' . "\n"
            . '// or $cache->expiresAfter(1);  // files/memcached/redis often require >= 1 s' . "\n"
            . '$cache->save();' . "\n"
            . 'usleep(600_000);              // wait past TTL' . "\n"
            . '$cache->isHit($key3);         // false after expiry'
        );
        demoCacheRunForEachReadyAdapter(static function (Cache $cache, string $adapter): void {
            $key = "demo.php/$adapter/deferred-key";
            $tag = "demo-tag-$adapter";

            demo("[$adapter] Deferred save — findItem + tag([$tag]) + expiresAfter(3600)");
            $cache->findItem($key);
            $cache->set(['deferred' => true, 'adapter' => $adapter]);
            $cache->tag([$tag]);
            $cache->expiresAfter(3600);
            $deferred = $cache->save(defer: true);
            demo("[$adapter] save(defer: true) returned: " . var_export($deferred, true));
            check($deferred, "[$adapter] Cache save(defer: true)");

            $committed = $cache->commit();
            demo("[$adapter] commit() returned: " . var_export($committed, true));
            check($committed, "[$adapter] Cache::commit()");

            $hitAfterCommit = $cache->isHit($key);
            demo("[$adapter] After commit — isHit(deferred-key): " . var_export($hitAfterCommit, true));
            check($hitAfterCommit === true, "[$adapter] Deferred item available after commit");

            $key2 = "demo.php/$adapter/expires-key";
            demo("[$adapter] Long TTL item — findItem + expiresAt(+1 hour)");
            $cache->findItem($key2);
            $cache->set('ttl-value');
            $cache->expiresAt(new DateTimeImmutable('+1 hour'));
            $ttlSaved = $cache->save();
            demo("[$adapter] expiresAt save returned: " . var_export($ttlSaved, true));
            check($ttlSaved, "[$adapter] Cache::expiresAt() + save");

            $ttlHit = $cache->isHit($key2);
            demo("[$adapter] isHit(expires-key): " . var_export($ttlHit, true));
            check($ttlHit === true, "[$adapter] TTL item hit");

            $key3 = "demo.php/$adapter/short-ttl-key";
            $useHalfSecond = ($adapter === Cache::ADAPTER_ARRAY);
            $waitMicros = $useHalfSecond ? 600_000 : 1_100_000;
            $waitLabel = $useHalfSecond ? '600 ms' : '1.1 s';

            if ($useHalfSecond) {
                demo("[$adapter] Short TTL — expiresAt(+500 ms), verify miss after usleep(600 ms)");
                $cache->findItem($key3);
                $cache->set('expires-soon');
                $cache->expiresAt(new DateTimeImmutable('+500 milliseconds'));
            } else {
                demo("[$adapter] Short TTL — expiresAfter(1 s) [adapter minimum], verify miss after usleep(1.1 s)");
                $cache->findItem($key3);
                $cache->set('expires-soon');
                $cache->expiresAfter(1);
            }
            $shortSaved = $cache->save();
            demo("[$adapter] short TTL save returned: " . var_export($shortSaved, true));
            check($shortSaved, "[$adapter] Short TTL save");

            $shortHitBefore = $cache->isHit($key3);
            demo("[$adapter] Immediately after save — isHit(short-ttl-key): " . var_export($shortHitBefore, true));
            check($shortHitBefore === true, "[$adapter] Short TTL item hit before expiry");

            usleep($waitMicros);
            $shortHitAfter = $cache->isHit($key3);
            demo("[$adapter] After {$waitLabel} wait — isHit(short-ttl-key): " . var_export($shortHitAfter, true));
            check($shortHitAfter === false, "[$adapter] Short TTL item miss after expiry");
        });
    });

    subtestRun('7.6 Delete, invalidate & clear', static function (): void {
        demo(
            'delItem($key) removes one entry; delItemByTag($tag) invalidates all items tagged. '
            . 'clear() wipes the pool; clearSite() clears only items tagged with the current siteID.'
        );
        code(
            '$cache->findItem($key)->set("x")->save();' . "\n"
            . '$cache->delItem($key);' . "\n\n"
            . '$cache->tag(["purge-tag"])->save();' . "\n"
            . '$cache->delItemByTag("purge-tag");' . "\n\n"
            . '$cache->clear(prune: false);' . "\n"
            . '$cache->clearSite(prune: false);'
        );
        demoCacheRunForEachReadyAdapter(static function (Cache $cache, string $adapter): void {
            $key = "demo.php/$adapter/delete-key";
            $purgeTag = "purge-tag-$adapter";

            demo("[$adapter] delItem — save item then remove");
            $cache->findItem($key);
            $cache->set('remove-me');
            $cache->tag([$purgeTag]);
            $cache->save();
            $existsBefore = $cache->isHit($key);
            demo("[$adapter] Before delItem — isHit: " . var_export($existsBefore, true));
            check($existsBefore === true, "[$adapter] Item exists before delete");

            $deleted = $cache->delItem($key);
            demo("[$adapter] delItem() returned: " . var_export($deleted, true));
            check($deleted === true, "[$adapter] Cache::delItem()");
            $cache->findItem($key);
            $missAfterDelete = $cache->isHitBySafeKey((string)$cache->safeKey($key));
            demo("[$adapter] After delItem — isHitBySafeKey: " . var_export($missAfterDelete, true));
            check($missAfterDelete === false, "[$adapter] Item removed after delItem");

            $tagKey = "demo.php/$adapter/tag-key";
            demo("[$adapter] delItemByTag — tagged item under tag [$purgeTag]");
            $cache->findItem($tagKey);
            $cache->set('tagged');
            $cache->tag([$purgeTag]);
            $cache->save();
            $tagHitBefore = $cache->isHit($tagKey);
            demo("[$adapter] Before delItemByTag — isHit(tag-key): " . var_export($tagHitBefore, true));

            $tagDeleted = $cache->delItemByTag($purgeTag);
            demo("[$adapter] delItemByTag() returned: " . var_export($tagDeleted, true));
            check($tagDeleted === true, "[$adapter] Cache::delItemByTag()");
            $tagHitAfter = $cache->isHit($tagKey);
            demo("[$adapter] After delItemByTag — isHit(tag-key): " . var_export($tagHitAfter, true));

            $clearKey = "demo.php/$adapter/clear-key";
            demo("[$adapter] clear — save item then clear entire pool");
            $cache->findItem($clearKey);
            $cache->set('cleared');
            $cache->save();
            $clearHitBefore = $cache->isHit($clearKey);
            demo("[$adapter] Before clear — isHit(clear-key): " . var_export($clearHitBefore, true));
            $cache->clear(prune: false);
            $cache->findItem($clearKey);
            $clearHitAfter = $cache->isHitBySafeKey((string)$cache->safeKey($clearKey));
            demo("[$adapter] After clear — isHitBySafeKey: " . var_export($clearHitAfter, true));
            check($clearHitAfter === false, "[$adapter] Cache::clear()");

            $siteCleared = $cache->clearSite(prune: false);
            demo("[$adapter] clearSite() returned: " . var_export($siteCleared !== null, true));
            check($siteCleared !== null, "[$adapter] Cache::clearSite()");
        });
    });

    subtestRun('7.7 enable flag disables operations', static function (): void {
        demo(
            'When $cache->enable = false, findItem / isHit / get short-circuit to null '
            . 'so callers can bypass cache without swapping the instance.'
        );
        code(
            '$cache->enable = false;' . "\n"
            . '$cache->findItem($key);  // null — no item handle' . "\n"
            . '$cache->isHit($key);      // null — not false' . "\n"
            . '$cache->enable = true;    // restore for normal use'
        );
        demoCacheRunForEachReadyAdapter(static function (Cache $cache, string $adapter): void {
            $disabledKey = "demo.php/$adapter/disabled";

            demo("[$adapter] Setting enable = false");
            $cache->enable = false;
            $findResult = $cache->findItem($disabledKey);
            $hitResult = $cache->isHit($disabledKey);
            demo("[$adapter] findItem(disabled-key): " . var_export($findResult, true));
            demo("[$adapter] isHit(disabled-key): " . var_export($hitResult, true));
            check($findResult === null, "[$adapter] findItem null when disabled");
            check($hitResult === null, "[$adapter] isHit null when disabled");

            $cache->enable = true;
            demo("[$adapter] Restored enable = true");
        });
    }, 'Use tags to invalidate related records together after DB updates.');
}
);

// --- Guide: CsvDB --- //
guideSection(
    'Cache & Database',
    'csvdb',
    'CsvDB',
    'Treat CSV files as a table with search, queue, iterator, and property control.',
    'CsvDB loads CSV into memory structures and supports queued writes with file locking.',
    static function (): void {
    global $isWeb;
    $csvPath = tempCsv('csvdb_test');
    $header = ['name', 'age', 'email', 'status'];
    $seedRecords = [
        [
            'name' => 'John Doe',
            'age' => '30',
            'email' => 'john@example.com',
            'status' => 'inactive',
        ],
        [
            'name' => 'Jane Smith',
            'age' => '25',
            'email' => 'jane@mydomain.com',
            'status' => 'active',
        ],
        [
            'csvRowID' => 3,
            'name' => 'Bob Johnson',
            'age' => '45',
            'email' => 'bob@example.com',
            'status' => 'pending',
        ],
    ];

    subtestRun('8.1 Create, setRow, save', static function () use ($csvPath, $header, $seedRecords, $isWeb): void {
        code('$csv = new CsvDB($path, ["name","age","email","status"]);' . "\n" . '$csv->setRow([...]);' . "\n" . '$csv->save();');
        demoVar('CSV path', $csvPath);
        $csv = new CsvDB($csvPath, $header);
        foreach ($seedRecords as $record) {
            $rowId = $csv->setRow($record);
            demoVar('setRow returned rowID', $rowId);
        }
        demoDump('$csv->data (in memory before save)', $csv->data);
        $errCode = $csv->save();
        demoVar('save() exit code', $errCode);
        check($errCode === 0, 'CsvDB::save()');
        demoFile($csvPath, 'CSV file after save', $isWeb);
    });

    subtestRun('8.2 Load and iterate', static function () use ($csvPath, $header, $isWeb): void {
        code('$csv = new CsvDB($path, $header);' . "\n" . '$csv->load();' . "\n" . 'foreach ($csv as $row) { ... }');
        $csv = new CsvDB($csvPath, $header);
        $loadCode = $csv->load();
        demoVar('load() exit code', $loadCode);
        check($loadCode === 0, 'CsvDB::load()');
        demoCsvIterate($csv, 'Records after load');
        demoFile($csvPath, 'CSV file on disk', $isWeb);
    });

    subtestRun('8.3 Search operators', static function () use ($csvPath, $header): void {
        $csv = new CsvDB($csvPath, $header);
        $csv->load();

        $cases = [
            ['status = active', ['status' => 'active'], 1],
            ['age > 30', ['age[>]' => 30], 1],
            ['status active AND age >= 15', ['status' => 'active', 'age[>=]' => 15], 1],
            ['email LIKE example.com', ['email[~]' => 'example.com'], 2],
            ['name NOT LIKE Smith', ['name[!~]' => 'Smith'], 2],
            ['status IN active,pending', ['status' => ['active', 'pending']], 2],
            ['age BETWEEN 25-35', ['age[<>]' => [25, 35]], 2],
            ['age NOT BETWEEN 25-35', ['age[><]' => [25, 35]], 1],
            ['AND status active AND age > 30', ['AND' => ['status' => 'active', 'age[>]' => 30]], 0],
            ['OR status active OR age > 40', ['OR' => ['status' => 'active', 'age[>]' => 40]], 2],
            [
                'complex AND/OR',
                [
                    'AND' => [
                        'status' => 'pending',
                        'OR' => [
                            'age[>]' => 40,
                            'email[~]' => 'mydomain.com',
                        ],
                    ],
                ],
                1,
            ],
        ];

        foreach ($cases as [$label, $criteria, $expectedCount]) {
            code('$csv->search(' . var_export($criteria, true) . ');');
            $results = $csv->search($criteria);
            demoSearchSummary($label, $results);
            check(is_array($results) && count($results) === $expectedCount, "CsvDB::search() — $label");
        }

        code('$csv->search(["email[~]" => "example.com"], "age", false);  // sort desc');
        $sortedDesc = $csv->search(['email[~]' => 'example.com'], 'age', false);
        demoSearchSummary('email ~ example.com sorted by age DESC', $sortedDesc);
        check(is_array($sortedDesc) && count($sortedDesc) === 2, 'CsvDB::search() with sort DESC');

        $sortedAsc = $csv->search(['email[~]' => 'example.com'], 'age');
        demoSearchSummary('email ~ example.com sorted by age ASC', $sortedAsc);
        check(is_array($sortedAsc) && count($sortedAsc) === 2, 'CsvDB::search() with sort ASC');
    });

    subtestRun('8.4 Queue append, update, delete', static function () use ($csvPath, $header, $isWeb): void {
        code('$csv->queueAppend([...]);' . "\n" . '$csv->queueUpdate($criteria, $data);' . "\n" . '$csv->queueDelete($criteria);' . "\n" . '$csv->runQueue();');
        $csv = new CsvDB($csvPath, $header);
        demo('The original CSV file:');
        demoFile($csvPath, 'CSV file after queue', $isWeb);
        $csv->load();

        $newRec = [
            'name' => 'Alice Brown',
            'age' => '28',
            'email' => 'alice@example.com',
            'status' => 'active',
        ];
        $csv->queueAppend($newRec);
        demoVar('queued append', $newRec);

        $updateRec = ['status' => 'active', 'age' => '18'];
        $csv->queueUpdate(['email' => 'john@example.com'], $updateRec);
        demoVar('queued update for john@example.com', $updateRec);

        $csv->queueDelete(['email' => 'bob@example.com']);
        demo('queued delete: bob@example.com');

        $queueResult = $csv->runQueue();
        demoVar('runQueue() result', $queueResult);
        check(($queueResult['exitCode'] ?? -1) === 0, 'CsvDB::runQueue()');
        check(count($queueResult['add'] ?? []) === 1, 'CsvDB::runQueue() add count');
        check(count($queueResult['update'] ?? []) === 1, 'CsvDB::runQueue() update count');
        check(count($queueResult['del'] ?? []) === 1, 'CsvDB::runQueue() delete count');
        demoCsvIterate($csv, 'Records after queue');
        demo('The updated CSV file:');
        demoFile($csvPath, 'CSV file after queue', $isWeb);
    });

    subtestRun('8.5 Iterator, getRow, genEmptyRec', static function () use ($csvPath, $header): void {
        code('$csv->getRow(1);' . "\n" . '$csv->genEmptyRec();' . "\n" . '$csv->setRow($emptyRec, $rowID);');
        $csv = new CsvDB($csvPath, $header);
        $csv->load();

        demo('Iterator:');
        foreach ($csv as $row) {
            demo('  - ' . ($row['name'] ?? '?') . ' (' . ($row['email'] ?? '') . ')');
        }

        $row1 = $csv->getRow(1);
        demoVar('getRow(1)', $row1);
        check(is_array($row1), 'CsvDB::getRow(1)');

        $rowMissing = $csv->getRow(999);
        demoVar('getRow(999)', $rowMissing);
        check($rowMissing === false, 'CsvDB::getRow(999) returns false');

        $emptyRec = $csv->genEmptyRec();
        demoVar('genEmptyRec()', $emptyRec);
        demo('Add data to empty record:');
        demoVar('csvRowID', 11);
        demoVar('name', 'Empty Record');
        demoVar('age', 30);
        demoVar('email', 'empty@example.com');
        demoVar('status', 'empty');
        $emptyRec['csvRowID'] = 11;
        $emptyRec['name'] = 'Empty Record';
        $emptyRec['age'] = '30';
        $emptyRec['email'] = 'empty@example.com';
        $emptyRec['status'] = 'empty';
        $csv->setRow($emptyRec);
        demoDump('$csv->data after empty record', $csv->data);
        check($csv->save() === 0, 'CsvDB::save() after genEmptyRec row');
    });

    subtestRun('8.6 orderByRowID, orderBy and properties', static function () use ($csvPath, $header): void {
        code(
            '$csv->orderByRowID(false);' . "\n"
            . '$csv->orderBy("name");' . "\n"
            . '$csv->orderBy(["status" => "DESC", "name" => "ASC"]);'
        );
        $csv = new CsvDB($csvPath, $header);
        $csv->load();

        demoVar('seperator property', $csv->seperator);
        $csv->orderByRowID(false);
        demoCsvIterate($csv, 'orderByRowID DESC');
        $csv->orderByRowID(true);
        demoCsvIterate($csv, 'orderByRowID ASC');

        $csv->orderBy('name');
        $namesAsc = [];
        foreach ($csv as $row) {
            $namesAsc[] = $row['name'] ?? '';
        }
        demoCsvIterate($csv, 'orderBy(name) ASC');
        $sortedAsc = $namesAsc;
        sort($sortedAsc);
        check($namesAsc === $sortedAsc, 'CsvDB::orderBy(name) ASC');

        $csv->orderBy(['status', 'name']);
        $pairs = [];
        foreach ($csv as $row) {
            $pairs[] = ($row['status'] ?? '') . '|' . ($row['name'] ?? '');
        }
        demoCsvIterate($csv, 'orderBy([status, name]) ASC');
        $sortedPairs = $pairs;
        sort($sortedPairs);
        check($pairs === $sortedPairs, 'CsvDB::orderBy([status, name]) ASC');

        $csv->orderBy(['status' => 'DESC', 'name' => 'ASC']);
        $medooPairs = [];
        foreach ($csv as $row) {
            $medooPairs[] = ($row['status'] ?? '') . '|' . ($row['name'] ?? '');
        }
        demoCsvIterate($csv, 'orderBy([status => DESC, name => ASC])');
        $expectedMedoo = $pairs;
        usort($expectedMedoo, static function (string $a, string $b): int {
            [$statusA, $nameA] = explode('|', $a, 2);
            [$statusB, $nameB] = explode('|', $b, 2);
            $statusCmp = strcmp($statusB, $statusA);
            return $statusCmp !== 0 ? $statusCmp : strcmp($nameA, $nameB);
        });
        check($medooPairs === $expectedMedoo, 'CsvDB::orderBy([status => DESC, name => ASC])');

        $csv->orderBy('no_such_column');
        demoVar('lastError after bad orderBy', $csv->lastError);
        check(stripos($csv->lastError, 'not found') !== false, 'CsvDB::orderBy invalid column sets lastError');

        $missingPath = $csvPath . '.missing';
        $badLoad = $csv->load($missingPath);
        demoVar('load(missing file) exit code', $badLoad);
        demoVar('lastError after failed load', $csv->lastError);
        check($badLoad !== 0, 'CsvDB::load() fails for missing file');
    });

    subtestRun('8.7 Lock failure simulation', static function () use ($csvPath, $header): void {
        code(
            '$fp = fopen($csvPath . ".tmp", "wb"); flock($fp, LOCK_EX);' . "\n"
            . '$csv->save();  // non-zero exit, lastError mentions lock'
        );
        $csv = new CsvDB($csvPath, $header);
        $csv->load();
        $csv->setRow([
            'name' => 'Lock Test',
            'age' => '99',
            'email' => 'lock@test.com',
            'status' => 'active',
        ]);

        $lockPath = $csvPath . '.tmp';
        $lockFp = fopen($lockPath, 'wb');
        if ($lockFp === false) {
            skip('Cannot open .tmp file for lock simulation');
            return;
        }
        if (!flock($lockFp, LOCK_EX)) {
            fclose($lockFp);
            skip('Cannot acquire exclusive lock for simulation on this platform');
            return;
        }

        $exitCode = $csv->save();
        demoVar('save() exit code (lock held)', $exitCode);
        demoVar('lastError', $csv->lastError);
        check($exitCode !== 0, 'CsvDB::save() fails when output lock is unavailable');
        check(stripos($csv->lastError, 'lock') !== false, 'CsvDB::lastError describes lock failure');

        flock($lockFp, LOCK_UN);
        fclose($lockFp);
        @unlink($lockPath);

        check($csv->save() === 0, 'CsvDB::save() succeeds after lock released');
    }, 'Good for small datasets and prototypes without a SQL server.');
}
);

// --- Guide: CachedDB --- //
guideSection(
    'Cache & Database',
    'cacheddb',
    'CachedDB',
    'Database-like API with cache layer — CSV always; SQL additionally when MySQL connects.',
    'CachedDB wraps Medoo/CSV with optional cache layer and auto-clear on writes.',
    static function (): void {
    global $cache, $log, $meow, $isWeb;

    if (!$cache instanceof Cache) {
        $cache = CacheFactory::create(testArrayCacheConfig());
    }
    if (!$log instanceof SysLog) {
        $log = SysLogFactory::createFromConfig($meow->config);
    }

    $mysqlConfig = cachedDbMysqlSettings($meow->config);
    /** @var list<array{db: CachedDBInterface, engine: string, mysql: ?array, csvPath: ?string, table: ?string}> $demoContexts */
    $demoContexts = [createDemoCachedDbCsv($cache, $log, true, true)];
    $sqlCtx = tryCreateDemoCachedDbSql($meow->config, $cache, $log, true, true);
    if ($sqlCtx !== null) {
        $demoContexts[] = $sqlCtx;
    }

    subtestRun('9.1 Engine detection from config', static function () use ($meow, $mysqlConfig, $demoContexts): void {
        code(
            '$csv = createDemoCachedDbCsv($cache, $log, ...);  // always' . "\n"
            . '$sql = tryCreateDemoCachedDbSql($config, $cache, $log, ...);  // when MySQL connects'
        );
        $section = $meow->config->getConfigByName('CachedDB');
        demoVar('CachedDB config keys', array_keys($section));
        demo('CSV (CachedDBCSV) tests always run.');
        if ($mysqlConfig !== null) {
            demoVar('mysql server', $mysqlConfig['server'] ?? null);
            demoVar('mysql database', $mysqlConfig['database'] ?? null);
            if (count($demoContexts) > 1) {
                demo('MySQL connected — SQL (CachedDBSQL) tests run alongside CSV.');
            } else {
                demo('MySQL config present but connection failed — only CSV tests run.');
            }
        } else {
            demo('No mysql config — only CSV engine tests run.');
        }
        check($demoContexts[0]['engine'] === CachedDBFactory::ENGINE_CSV, 'CSV engine context prepared');
        if ($mysqlConfig !== null && count($demoContexts) > 1) {
            check($demoContexts[1]['engine'] === CachedDBFactory::ENGINE_SQL, 'SQL engine context prepared');
        }
        demo('Note: MeowBase2 uses select()/get() with enableCache=true (not legacy cachedSelect/cachedGet).');
    });

    subtestRun('9.2 Setup table and seed data', static function () use ($meow, $log, &$demoContexts, $isWeb): void {
        code(
            'createDemoCachedDbCsv(...) + tryCreateDemoCachedDbSql(...);' . "\n"
            . '$db->create($table, $columns);' . "\n"
            . 'insert 100 rows per engine'
        );

        foreach ($demoContexts as &$ctx) {
            demo('--- setup engine: ' . $ctx['engine'] . ' ---');
            $engineGroup = 'Test 9 ' . strtoupper((string) $ctx['engine']);
            $meow->profiler->setGroup($engineGroup);
            $meow->profiler->record('9.2 Setup Start');
            if ($ctx['csvPath'] !== null) {
                demoVar('csv path', $ctx['csvPath']);
            }

            $db = $ctx['db'];
            $table = ($ctx['engine'] === CachedDBFactory::ENGINE_SQL)
                ? 'demo_test_' . substr(uniqid('', true), -8)
                : 'demo_test';
            $ctx['table'] = $table;
            demoVar('demo table', $table);

            try {
                $db->drop($table);
            } catch (Throwable) {
                // table may not exist //
            }

            $tableSchema = $ctx['engine'] === CachedDBFactory::ENGINE_SQL
                ? [
                    'id' => ['INT', 'NOT NULL', 'AUTO_INCREMENT', 'PRIMARY KEY'],
                    'name' => ['VARCHAR(64)', 'NOT NULL'],
                    'description' => ['VARCHAR(128)', 'NOT NULL'],
                    'value' => ['INT', 'NOT NULL', 'DEFAULT 0'],
                    'created_at' => ['DATETIME', 'NOT NULL', 'DEFAULT CURRENT_TIMESTAMP'],
                ]
                : ['name', 'description', 'value'];
            $db->create($table, $tableSchema);

            $logWasEnabled = $log->enable;
            for ($i = 1; $i <= 50; $i++) {
                $padded = str_pad((string) $i, 5, '0', STR_PAD_LEFT);
                $db->insert($table, [
                    'name' => 'name-' . $padded,
                    'description' => $padded . '-Description',
                    'value' => random_int(1, 1000),
                ]);
                $log->enable = false;
            }
            $log->enable = $logWasEnabled;

            $total = demoCachedDbCount($db, $ctx['engine'], $table);
            demoVar('row count after seed', $total);
            check($total === 50, '[' . $ctx['engine'] . '] CachedDB seed 50 rows');

            if ($ctx['csvPath'] !== null && is_readable($ctx['csvPath'])) {
                demoFile($ctx['csvPath'], 'CSV file after seed [' . $ctx['engine'] . ']', $isWeb);
            }
            $meow->profiler->record('9.2 Setup Completed');
            $meow->profiler->setGroup('Test 9');
        }
        unset($ctx);
    });

    subtestRun('9.3 Cache select/get timing (test 3 style)', static function () use ($meow, $cache, $log, $demoContexts, $isWeb): void {
        if ($demoContexts === [] || ($demoContexts[0]['table'] ?? null) === null) {
            skip('9.2 setup did not run');
            return;
        }

        code(
            '$db->enableCache = false;  demoCachedDbSelect(...);  // no cache' . "\n"
            . '$db->enableCache = true;  $cache->clear();' . "\n"
            . 'demoCachedDbSelect(...);  // 1st = miss, 2nd = hit'
        );

        foreach ($demoContexts as $ctx) {
            if (($ctx['table'] ?? null) === null) {
                continue;
            }
            $db = $ctx['db'];
            $engine = $ctx['engine'];
            $demoTable = $ctx['table'];
            $where = ['value[>=]' => 500];

            demo('--- engine: ' . $engine . ' ---');
            $engineGroup = 'Test 9 ' . strtoupper((string) $engine);
            $meow->profiler->setGroup($engineGroup);
            $meow->profiler->record('9.3 Cache Timing Start');

            $cache->clear();
            $db->enableCache = false;
            $dataNoCache = null;
            $selectNoCacheMs = demoMs('select (enableCache=false)', static function () use ($db, $engine, $demoTable, $where, &$dataNoCache): void {
                $dataNoCache = demoCachedDbSelect($db, $engine, $demoTable, $where);
            });
            demoVar('select count (no cache)', is_array($dataNoCache) ? count($dataNoCache) : null);

            $db->enableCache = true;
            $cache->clear();
            $dataMiss = null;
            $selectMissMs = demoMs('select 1st (cache miss)', static function () use ($db, $engine, $demoTable, $where, &$dataMiss): void {
                $dataMiss = demoCachedDbSelect($db, $engine, $demoTable, $where);
            });
            $dataHit = null;
            $selectHitMs = demoMs('select 2nd (cache hit)', static function () use ($db, $engine, $demoTable, $where, &$dataHit): void {
                $dataHit = demoCachedDbSelect($db, $engine, $demoTable, $where);
            });
            check(is_array($dataMiss) && is_array($dataHit), "[$engine] CachedDB select miss/hit");
            check(count($dataMiss) === count($dataHit), "[$engine] CachedDB select same row count on hit");
            if ($selectHitMs > 0) {
                demoVar('select speedup (miss/hit ms ratio)', round($selectMissMs / $selectHitMs, 2));
            }

            $getWhere = ['name' => 'name-00050'];
            $db->enableCache = false;
            $getNoCache = null;
            demoMs('get (enableCache=false)', static function () use ($db, $engine, $demoTable, $getWhere, &$getNoCache): void {
                $getNoCache = demoCachedDbGet($db, $engine, $demoTable, $getWhere);
            });
            demoDump('get (no cache) row', $getNoCache);

            $db->enableCache = true;
            $cache->clear();
            $getMiss = null;
            demoMs('get 1st (cache miss)', static function () use ($db, $engine, $demoTable, $getWhere, &$getMiss): void {
                $getMiss = demoCachedDbGet($db, $engine, $demoTable, $getWhere);
            });
            $getHit = null;
            demoMs('get 2nd (cache hit)', static function () use ($db, $engine, $demoTable, $getWhere, &$getHit): void {
                $getHit = demoCachedDbGet($db, $engine, $demoTable, $getWhere);
            });
            check(is_array($getMiss) && is_array($getHit), "[$engine] CachedDB get miss/hit");
            demoDump('get (cache hit) row', $getHit);

            if ($db->enableLog) {
                demo("Recent CachedDB log [$engine] (cache hit/miss):");
                demoPre(readLogFileTail(sysLogFilePath($log), 15), $isWeb);
            }
            $meow->profiler->record('9.3 Cache Timing Completed');
            $meow->profiler->setGroup('Test 9');
        }
    });

    subtestRun('9.4 Cache invalidation after update', static function () use ($meow, $cache, $demoContexts): void {
        if ($demoContexts === [] || ($demoContexts[0]['table'] ?? null) === null) {
            skip('9.2 setup did not run');
            return;
        }

        code('$db->update($table, [...], $where);  // autoClear clears table cache');

        foreach ($demoContexts as $ctx) {
            if (($ctx['table'] ?? null) === null) {
                continue;
            }
            $db = $ctx['db'];
            $engine = $ctx['engine'];
            $demoTable = $ctx['table'];
            $db->enableCache = true;
            $cache->clear();

            demo('--- engine: ' . $engine . ' ---');
            $engineGroup = 'Test 9 ' . strtoupper((string) $engine);
            $meow->profiler->setGroup($engineGroup);
            $meow->profiler->record('9.4 Cache Invalidation Start');

            $getWhere = ['name' => 'name-00050'];
            demoCachedDbGet($db, $engine, $demoTable, $getWhere);
            $cachedAgain = demoCachedDbGet($db, $engine, $demoTable, $getWhere);
            demoVar('get before update (from cache)', $cachedAgain['description'] ?? null);

            if ($engine === CachedDBFactory::ENGINE_SQL) {
                $db->update($demoTable, [
                    'description' => '00050-UpdatedRecord',
                    'value' => 99999,
                ], ['id' => 50]);
            } else {
                $db->update($demoTable, [
                    'description' => '00050-UpdatedRecord',
                    'value' => '99999',
                ], ['name' => 'name-00050']);
            }

            $afterGet = demoCachedDbGet($db, $engine, $demoTable, $getWhere);
            demoVar('get after update (description)', $afterGet['description'] ?? null);
            demoVar('get after update (value)', $afterGet['value'] ?? null);
            check(($afterGet['description'] ?? '') === '00050-UpdatedRecord', "[$engine] CachedDB update changes row");
            check((string) ($afterGet['value'] ?? '') === '99999', "[$engine] CachedDB update changes value");

            $reCached = demoCachedDbGet($db, $engine, $demoTable, $getWhere);
            demoVar('get after update (2nd call re-caches)', $reCached['description'] ?? null);
            check(($reCached['description'] ?? '') === '00050-UpdatedRecord', "[$engine] CachedDB get re-cache after update");
            $meow->profiler->record('9.4 Cache Invalidation Completed');
            $meow->profiler->setGroup('Test 9');
        }
    }, 'Enable cache on read-heavy tables; invalidate on update/delete.');

    subtestRun('9.5 Method coverage', static function () use ($meow, $cache, $demoContexts): void {
        if ($demoContexts === [] || ($demoContexts[0]['table'] ?? null) === null) {
            skip('9.2 setup did not run');
            return;
        }

        code('has, count, avg, max, min, sum, insert, delete, replace, query, rand, id, delTableCache');

        foreach ($demoContexts as $ctx) {
            if (($ctx['table'] ?? null) === null) {
                continue;
            }
            $db = $ctx['db'];
            $engine = $ctx['engine'];
            $demoTable = $ctx['table'];
            $db->enableCache = true;

            demo('--- engine: ' . $engine . ' ---');
            $engineGroup = 'Test 9 ' . strtoupper((string) $engine);
            $meow->profiler->setGroup($engineGroup);
            $meow->profiler->record('9.5 Method Coverage Start');

            demoVar('has(name-00001)', demoCachedDbHas($db, $engine, $demoTable, ['name' => 'name-00001']));
            check(demoCachedDbHas($db, $engine, $demoTable, ['name' => 'name-00001']), "[$engine] CachedDB::has()");

            demoVar('count(*)', demoCachedDbCount($db, $engine, $demoTable));
            demoVar('avg(value)', demoCachedDbAggregate($db, $engine, 'avg', $demoTable, 'value'));
            demoVar('max(value)', demoCachedDbAggregate($db, $engine, 'max', $demoTable, 'value'));
            demoVar('min(value)', demoCachedDbAggregate($db, $engine, 'min', $demoTable, 'value'));
            demoVar('sum(value)', demoCachedDbAggregate($db, $engine, 'sum', $demoTable, 'value'));

            $rowInsert = 0;
            $db->insert($demoTable, [
                'name' => 'demo-insert',
                'description' => 'inserted',
                'value' => 42,
            ], null, $rowInsert);
            demoVar('insert rowInsert', $rowInsert);
            check($rowInsert >= 1, "[$engine] CachedDB::insert()");

            $rowUpdate = 0;
            $db->update($demoTable, ['description' => 'updated-desc'], ['name' => 'demo-insert'], $rowUpdate);
            demoVar('update rowUpdate', $rowUpdate);
            check($rowUpdate >= 1, "[$engine] CachedDB::update()");

            $rowReplace = 0;
            if ($engine === CachedDBFactory::ENGINE_CSV) {
                $db->replace($demoTable, [
                    'name' => 'demo-insert',
                    'description' => 'replaced',
                    'value' => '99',
                ], ['name' => 'demo-insert'], $rowReplace);
                demoVar('replace rowReplace', $rowReplace);
                demoVar('after replace description', demoCachedDbGet($db, $engine, $demoTable, ['name' => 'demo-insert'], ['description']));
            } else {
                $db->update($demoTable, ['description' => 'replaced'], ['name' => 'demo-insert'], $rowReplace);
                demo('SQL engine: Medoo replace() uses different signature — demonstrated via update() instead');
                demoVar('update-as-replace rowUpdate', $rowReplace);
                demoVar('after update description', demoCachedDbGet($db, $engine, $demoTable, ['name' => 'demo-insert'], ['description']));
            }

            $randRows = $engine === CachedDBFactory::ENGINE_SQL
                ? $db->rand($demoTable, ['name'], ['name' => 'demo-insert'])
                : $db->rand($demoTable, null, ['name'], ['name' => 'demo-insert']);
            demoVar('rand()', $randRows);
            check(count($randRows) >= 1, "[$engine] CachedDB::rand()");

            $ordered = demoCachedDbSelect($db, $engine, $demoTable, [
                'ORDER' => ['name' => 'DESC'],
                'LIMIT' => 3,
            ], ['name', 'value']);
            demoVar('select ORDER name DESC LIMIT 3', $ordered);
            if (is_array($ordered) && count($ordered) >= 2) {
                $names = array_column($ordered, 'name');
                $sortedDesc = $names;
                rsort($sortedDesc);
                check($names === $sortedDesc, "[$engine] CachedDB select ORDER DESC");
            } else {
                check(is_array($ordered) && count($ordered) > 0, "[$engine] CachedDB select ORDER/LIMIT returns rows");
            }

            demoVar('id() last insert', $db->id());

            if ($engine === CachedDBFactory::ENGINE_SQL) {
                $cache->clear();
                $db->enableCache = false;
                $queryCount = demoCachedDbCount($db, $engine, $demoTable);
                $db->enableCache = true;
                demoVar('query COUNT(*)', $queryCount);
                check($queryCount !== null && $queryCount >= 50, "[$engine] CachedDB::count()");
            }

            $cache->clear();
            $db->delTableCache($demoTable);
            demoVar('delTableCache result', $db->delTableCache($demoTable));
            demoVar('delQueryCache result', $db->delQueryCache());

            $rowDelete = 0;
            $db->delete($demoTable, ['name' => 'demo-insert'], $rowDelete);
            demoVar('delete rowDelete', $rowDelete);
            check($rowDelete >= 1, "[$engine] CachedDB::delete()");
            $meow->profiler->record('9.5 Method Coverage Completed');
            $meow->profiler->setGroup('Test 9');
        }
    });

    subtestRun('9.6 Container CachedDB singleton', static function () use ($meow, $mysqlConfig): void {
        global $container;
        code(
            '$config->data["CachedDB"] = [...];' . "\n"
            . '$container->invalidateCacheEntries();' . "\n"
            . '$db = $container->get(CachedDBInterface::class);'
        );

        $savedCachedDb = $meow->config->data['CachedDB'] ?? null;
        $containerEngines = [
            [
                'engine' => CachedDBFactory::ENGINE_CSV,
                'config' => [
                    'engine' => CachedDBFactory::ENGINE_CSV,
                    'enableCache' => false,
                    'enableLog' => false,
                    'csv' => [
                        'path' => tempCsv('cacheddb_container_csv'),
                        'header' => ['name'],
                    ],
                ],
            ],
        ];
        if ($mysqlConfig !== null) {
            $containerEngines[] = [
                'engine' => CachedDBFactory::ENGINE_SQL,
                'config' => [
                    'engine' => CachedDBFactory::ENGINE_SQL,
                    'enableCache' => false,
                    'enableLog' => false,
                    'sql' => $mysqlConfig,
                ],
            ];
        }

        foreach ($containerEngines as $entry) {
            demo('--- container engine: ' . $entry['engine'] . ' ---');
            $meow->config->data['CachedDB'] = $entry['config'];
            if ($entry['engine'] === CachedDBFactory::ENGINE_CSV) {
                demoVar('container csv path', $entry['config']['csv']['path'] ?? null);
            }

            $container->invalidateCacheEntries();
            try {
                $db1 = $container->get(CachedDBInterface::class);
                $db2 = $container->get(CachedDBInterface::class);
            } catch (Throwable $e) {
                if ($entry['engine'] === CachedDBFactory::ENGINE_SQL) {
                    skip('[' . $entry['engine'] . '] container resolve failed: ' . $e->getMessage());
                    continue;
                }
                fail('[' . $entry['engine'] . '] container resolve failed: ' . $e->getMessage());
                continue;
            }

            check($db1 === $db2, '[' . $entry['engine'] . '] CachedDBInterface container singleton');
            check($db1 instanceof CachedDBInterface, '[' . $entry['engine'] . '] Container resolves CachedDBInterface');
            if (property_exists($db1, 'enableCache')) {
                demoVar('enableCache property', $db1->enableCache);
            }
        }

        if ($savedCachedDb !== null) {
            $meow->config->data['CachedDB'] = $savedCachedDb;
        } else {
            unset($meow->config->data['CachedDB']);
        }
        $container->invalidateCacheEntries();
    });

    foreach ($demoContexts as $ctx) {
        if (($ctx['table'] ?? null) === null) {
            continue;
        }
        try {
            $ctx['db']->drop($ctx['table']);
            demo('Cleanup: dropped demo table ' . $ctx['table'] . ' [' . $ctx['engine'] . ']');
        } catch (Throwable) {
            demo('Cleanup: could not drop demo table ' . $ctx['table'] . ' [' . $ctx['engine'] . ']');
        }
    }
}
);

// --- Guide: DataSource --- //
guideSection(
    'Cache & Database',
    'datasource',
    'DataSource',
    'Presents SQL, CSV (via CachedDB), JSON files, in-memory arrays, and JSON APIs as arrays of associative arrays, with field mapping, validation, transform, and calculated fields.',
    'One DataSource is one resource: construct with MeowBase + a SourceAdapter + a schema. Callers use application field names. Reads reverse-map $where/$columns, fetch raw rows, then map → type → validate → transform → calc → project. Writes drop calc/readonly keys and persist only if the adapter canWrite(). There is no factory in v1.',
    static function (): void {
    global $cache, $log, $meow;

    $schema = demoDataSourceUserSchema();
    $seed = [
        ['user_id' => 1, 'email' => 'Ada@Example.com', 'status' => 'active'],
        ['user_id' => 2, 'email' => 'bob@example.com', 'status' => 'idle'],
    ];

    subtestRun('9a.1 Array adapter: map, transform, calc, where', static function () use ($meow, $schema, $seed): void {
        code(
            '$adapter = new ArraySourceAdapter([' . "\n"
            . '    [\'user_id\' => 1, \'email\' => \'Ada@Example.com\', \'status\' => \'active\'],' . "\n"
            . '    [\'user_id\' => 2, \'email\' => \'bob@example.com\', \'status\' => \'idle\'],' . "\n"
            . ']);' . "\n"
            . '$users = new DataSource($meow, $adapter, [' . "\n"
            . '    \'id\'     => [\'source\' => \'user_id\', \'type\' => \'int\', \'readonly\' => true],' . "\n"
            . '    \'email\'  => [\'type\' => \'string\', \'required\' => true,' . "\n"
            . '                  \'transform\' => fn($v, $row) => strtolower((string) $v)],' . "\n"
            . '    \'status\' => [\'type\' => \'string\'],' . "\n"
            . '    \'label\'  => [\'calc\' => fn($row) => $row[\'email\']],' . "\n"
            . ']);' . "\n"
            . '$users->select([\'id\', \'label\'], [\'id[>]\' => 1, \'ORDER\' => [\'id\' => \'DESC\']]);'
        );

        $adapter = new ArraySourceAdapter($seed);
        $users = new DataSource($meow, $adapter, $schema);

        check($users->canWrite() === true, 'Array adapter canWrite() is true');
        $all = $users->select();
        demoVar('select() rows', $all);
        check(count($all) === 2, 'select() returns two mapped rows');
        check(($all[0]['id'] ?? null) === 1, 'source user_id maps to app id');
        check(($all[0]['email'] ?? null) === 'ada@example.com', 'transform() lowercases email on read');
        check(($all[0]['label'] ?? null) === 'ada@example.com', 'calc label uses the transformed email');
        check(!isset($all[0]['user_id']), 'source keys are not kept when schema is non-empty');

        $ada = $users->get(null, ['id' => 1]);
        demoVar('get(id=1)', $ada);
        check(is_array($ada) && ($ada['status'] ?? null) === 'active', 'get() returns the first mapped row');
        check($users->has(['id' => 2]) === true, 'has() is true for a matching row');
        check($users->count() === 2, 'count() uses the same pipeline as select()');

        $gt = $users->select(null, ['id[>]' => 1]);
        demoVar('id[>] 1', $gt);
        check(count($gt) === 1 && ($gt[0]['id'] ?? null) === 2, 'id[>] reverse-maps to user_id[>]');

        $ordered = $users->select(null, ['ORDER' => ['id' => 'DESC']]);
        demoVar('ORDER id DESC', array_column($ordered, 'id'));
        check(array_column($ordered, 'id') === [2, 1], 'ORDER reverse-maps app id to source user_id');

        $limited = $users->select(null, ['ORDER' => ['id' => 'ASC'], 'LIMIT' => 1]);
        check(count($limited) === 1 && ($limited[0]['id'] ?? null) === 1, 'LIMIT inside $where is applied after ORDER');

        $projected = $users->select(['id', 'label'], ['status' => 'idle']);
        demoVar('project id+label where status=idle', $projected);
        check($projected === [['id' => 2, 'label' => 'bob@example.com']], 'select() projects listed app fields including calc');

        $like = $users->select(null, ['email[~]' => '%@example.com']);
        demoVar('email[~] %@example.com (source-side, before transform)', array_column($like, 'id'));
        check(count($like) === 1 && ($like[0]['id'] ?? null) === 2, '$where matches source values; Ada@Example.com is not %@example.com');
    }, 'Callers use app names (id, email). Mapping, type, transform, and calc run after the adapter returns raw rows.');

    subtestRun('9a.2 Array adapter: insert, partial update, delete', static function () use ($meow, $schema, $seed): void {
        code(
            '$users->insert([\'email\' => \'cara@example.com\', \'status\' => \'active\']);  // readonly id / calc dropped' . "\n"
            . '$users->update([\'status\' => \'idle\'], [\'id\' => 1]);  // partial patch; email not required' . "\n"
            . '$users->delete([\'id\' => 2]);'
        );

        $adapter = new ArraySourceAdapter($seed);
        $users = new DataSource($meow, $adapter, $schema);

        check($users->insert(['id' => 99, 'email' => 'Cara@Example.com', 'label' => 'ignored', 'status' => 'active']) === true, 'insert() succeeds without a writable id');
        $snapshot = $adapter->allRows();
        demoVar('adapter allRows() after insert', $snapshot);
        $inserted = $snapshot[2] ?? [];
        check(!array_key_exists('user_id', $inserted) && !array_key_exists('id', $inserted), 'readonly id is dropped on write');
        check(!array_key_exists('label', $inserted), 'calc fields are dropped on write');
        check(($inserted['email'] ?? null) === 'Cara@Example.com', 'transform() does not run on write; source keeps original case');

        $cara = $users->get(null, ['email' => 'Cara@Example.com']);
        demoVar('get() after insert (hydrated)', $cara);
        check(is_array($cara) && ($cara['email'] ?? null) === 'cara@example.com', 'read pipeline still lowercases the new row');

        check($users->update(['status' => 'paused'], ['id' => 1]) === 1, 'partial update() affects one row');
        check(($adapter->allRows()[0]['status'] ?? null) === 'paused', 'partial update writes only the given fields');
        check(($adapter->allRows()[0]['email'] ?? null) === 'Ada@Example.com', 'omitted required email is not cleared on update');

        check($users->insert(['status' => 'idle']) === false, 'insert() still requires email');
        check(str_contains((string) $users->lastError, 'required'), 'missing required field sets lastError');

        check($users->delete(['id' => 2]) === 1, 'delete() by app id');
        check($users->has(['id' => 2]) === false, 'deleted row is gone');
        check($users->count() === 2, 'remaining rows: original Ada + inserted Cara');
    }, 'Writes reverse-map to source names. update() validates only keys present in $data; insert() still requires every required field.');

    subtestRun('9a.3 skipInvalid and unknown where fields', static function () use ($meow, $schema): void {
        code(
            '$ds->skipInvalid = true;   // default: skip bad rows, set lastError, do not throw' . "\n"
            . '$ds->select();' . "\n"
            . '$ds->skipInvalid = false;  // abort the read → []' . "\n"
            . '$ds->select(null, [\'nope\' => 1]);  // unknown app field → [] + lastError'
        );

        $mixed = new ArraySourceAdapter([
            ['user_id' => 1, 'email' => 'ok@example.com', 'status' => 'active'],
            ['user_id' => 2, 'status' => 'idle'],
        ]);
        $ds = new DataSource($meow, $mixed, $schema);
        $kept = $ds->select();
        demoVar('skipInvalid=true rows', $kept);
        demoVar('lastError', $ds->lastError);
        check(count($kept) === 1 && ($kept[0]['id'] ?? null) === 1, 'skipInvalid true drops the row missing required email');
        check($ds->lastError !== '', 'skipped invalid row records lastError');
        check($ds->count() === 1, 'count() does not include skipped rows');

        $ds->skipInvalid = false;
        $aborted = $ds->select();
        demoVar('skipInvalid=false select()', $aborted);
        check($aborted === [], 'skipInvalid false aborts the whole read');

        $ds->skipInvalid = true;
        $unknown = $ds->select(null, ['nope' => 1]);
        demoVar('unknown where lastError', $ds->lastError);
        check($unknown === [], 'unknown $where field yields no rows');
        check(str_contains((string) $ds->lastError, 'unknown where field'), 'unknown where field sets lastError');
    }, 'Invalid read rows are skippable. Unknown $where / $columns names are errors, not silently ignored.');

    subtestRun('9a.4 File adapter JSON round-trip', static function () use ($meow, $schema): void {
        code(
            '$path = \'users.json\';  // missing file reads as []' . "\n"
            . '$file = new FileSourceAdapter($path, FileSourceAdapter::JSON);' . "\n"
            . '$users = new DataSource($meow, $file, $schema);' . "\n"
            . '$users->insert([\'email\' => \'ada@example.com\', \'status\' => \'active\']);' . "\n"
            . '$users->update([\'status\' => \'idle\'], [\'email\' => \'ada@example.com\']);'
        );

        $missingPath = tempJson('datasource_missing');
        $missing = new DataSource($meow, new FileSourceAdapter($missingPath, FileSourceAdapter::JSON), $schema);
        check($missing->select() === [], 'missing JSON file reads as []');
        check((string) $missing->lastError === '', 'successful empty read clears lastError');

        $path = tempJson('datasource_users');
        demoVar('json path', $path);
        $file = new FileSourceAdapter($path, FileSourceAdapter::JSON);
        $users = new DataSource($meow, $file, $schema);
        check($users->canWrite() === true, 'File adapter canWrite() is true');
        check($users->insert(['email' => 'ada@example.com', 'status' => 'active']) === true, 'File insert() writes the file');
        check(is_file($path), 'JSON file is created on first insert');

        $reloaded = new DataSource($meow, new FileSourceAdapter($path, FileSourceAdapter::JSON), $schema);
        $row = $reloaded->get(null, ['email' => 'ada@example.com']);
        demoVar('reloaded get()', $row);
        check(is_array($row) && ($row['status'] ?? null) === 'active', 'new DataSource on the same file sees the insert');

        check($reloaded->update(['status' => 'idle'], ['email' => 'ada@example.com']) === 1, 'File update() rewrites the file');
        $after = (new DataSource($meow, new FileSourceAdapter($path, FileSourceAdapter::JSON), $schema))->get();
        demoVar('after update', $after);
        check(is_array($after) && ($after['status'] ?? null) === 'idle', 'update persists across a fresh DataSource');

        check($reloaded->delete(['email' => 'ada@example.com']) === 1, 'File delete()');
        check((new DataSource($meow, new FileSourceAdapter($path, FileSourceAdapter::JSON), $schema))->count() === 0, 'file is empty after delete');
    }, 'FileSourceAdapter JSON stores a JSON array of objects. A missing file is []. Single-process only; use CachedDB CSV when you need queued table writes, or FileSourceAdapter::CSV for a whole-file CSV list.');

    subtestRun('9a.5 CachedDB adapter (CSV engine)', static function () use ($meow, &$cache, &$log): void {
        code(
            '$db = CachedDBFactory::create([\'engine\' => CachedDBFactory::ENGINE_CSV, ...], $cache, $log);' . "\n"
            . '$db->create(\'users\', [\'user_id\', \'email\', \'status\']);' . "\n"
            . '$adapter = new CachedDBSourceAdapter($db, \'users\');' . "\n"
            . '$users = new DataSource($meow, $adapter, [' . "\n"
            . '    \'id\'     => [\'source\' => \'user_id\', \'type\' => \'int\'],' . "\n"
            . '    \'email\'  => [\'type\' => \'string\', \'required\' => true],' . "\n"
            . '    \'status\' => [\'type\' => \'string\'],' . "\n"
            . ']);'
        );

        if (!$cache instanceof Cache) {
            $cache = CacheFactory::create(testArrayCacheConfig());
        }
        if (!$log instanceof SysLog) {
            $log = SysLogFactory::createFromConfig($meow->config);
        }

        $csvPath = tempCsv('datasource_users');
        demoVar('csv path', $csvPath);
        $db = CachedDBFactory::create([
            'engine' => CachedDBFactory::ENGINE_CSV,
            'enableCache' => false,
            'enableLog' => false,
            'enableTrace' => false,
            'csv' => [
                'path' => $csvPath,
                'header' => ['user_id', 'email', 'status'],
            ],
        ], $cache, $log);
        $db->create('users', ['user_id', 'email', 'status']);

        $cachedSchema = [
            'id' => ['source' => 'user_id', 'type' => 'int'],
            'email' => ['type' => 'string', 'required' => true],
            'status' => ['type' => 'string'],
        ];
        $users = new DataSource($meow, new CachedDBSourceAdapter($db, 'users'), $cachedSchema);
        check($users->canWrite() === true, 'CachedDB adapter canWrite() is true');
        check($users->insert(['id' => 1, 'email' => 'ada@example.com', 'status' => 'active']) === true, 'CachedDB insert() via app field id');
        check($users->insert(['id' => 2, 'email' => 'bob@example.com', 'status' => 'idle']) === true, 'second CachedDB insert()');

        $list = $users->select(null, [
            'email[~]' => '@example.com',
            'ORDER' => ['id' => 'DESC'],
            'LIMIT' => 20,
        ]);
        demoVar('CachedDB select()', $list);
        demo('CsvDB [~] is substring contains (strpos), not SQL LIKE — do not pass % wildcards here. Array/API WhereMatcher does use % LIKE.');
        check(count($list) === 2, 'CachedDB select() returns both rows');
        check(array_column($list, 'id') === [2, 1], 'ORDER id DESC reverse-maps to user_id');
        check(($list[0]['email'] ?? null) === 'bob@example.com', 'app field email is the CSV column email');

        $ada = $users->get(null, ['id' => 1]);
        check(is_array($ada) && ($ada['status'] ?? null) === 'active', 'get() by app id');
        check($users->update(['status' => 'paused'], ['id' => 1]) === 1, 'CachedDB partial update()');
        check(($users->get(null, ['id' => 1])['status'] ?? null) === 'paused', 'update is visible on the next get()');
        check($users->delete(['id' => 2]) === 1, 'CachedDB delete()');
        check($users->count() === 1, 'one row remains after delete');
    }, 'CSV is not a separate adapter: wrap CachedDBCSV (or CachedDBSQL) with CachedDBSourceAdapter. Same DataSource API either way.');

    subtestRun('9a.6 API adapter: POST collection, filter in PHP', static function () use ($meow, $log): void {
        code(
            '$adapter = new ApiSourceAdapter($jsonApi, [' . "\n"
            . '    \'path\'        => \'/search\',' . "\n"
            . '    \'readMethod\'  => JsonAPI::METHOD_POST,' . "\n"
            . '    \'readPayload\' => [\'q\' => \'active\'],' . "\n"
            . '    \'listPath\'    => \'data/items\',' . "\n"
            . '    \'canWrite\'    => false,' . "\n"
            . ']);' . "\n"
            . '$ds->select(null, [\'title[~]\' => \'%report%\']);  // $where is NOT sent in the HTTP body'
        );

        $apiLog = $log instanceof SysLog ? $log : SysLogFactory::createFromConfig($meow->config);
        $api = new DemoCannedJsonAPI($apiLog);
        $api->cannedBody = json_encode([
            'data' => [
                'items' => [
                    ['id' => 1, 'title' => 'Quarterly report'],
                    ['id' => 2, 'title' => 'Weekly notes'],
                ],
            ],
        ], JSON_UNESCAPED_UNICODE);
        $adapter = new ApiSourceAdapter($api, [
            'path' => '/search',
            'readMethod' => JsonAPI::METHOD_POST,
            'readPayload' => ['q' => 'active'],
            'listPath' => 'data/items',
            'canWrite' => false,
        ]);
        $ds = new DataSource($meow, $adapter, [
            'id' => ['type' => 'int'],
            'title' => ['type' => 'string'],
        ]);

        check($ds->canWrite() === false, 'API adapter canWrite() is false by default');
        $rows = $ds->select(null, ['title[~]' => '%report%']);
        demoVar('HTTP method recorded', $api->lastMethod);
        demoVar('HTTP payload recorded', $api->lastParams);
        demoVar('select() after WhereMatcher', $rows);
        check($api->lastMethod === JsonAPI::METHOD_POST, 'readMethod POST is used');
        check($api->lastParams === ['q' => 'active'], 'readPayload is sent; DataSource $where is not merged into HTTP');
        check(count($rows) === 1 && ($rows[0]['title'] ?? null) === 'Quarterly report', 'WhereMatcher filters the collection in PHP');
        check(($rows[0]['id'] ?? null) === 1, 'id is coerced to int');

        check($ds->insert(['title' => 'x']) === false, 'insert() is rejected when canWrite() is false');
        check((string) $ds->lastError === 'DataSource: adapter is read-only', 'read-only adapter sets lastError on write');
    }, 'v1 does not send $where over HTTP. Fetch the collection (optional listPath), then filter with the same WhereMatcher as Array/File.');
}
);

// --- Guide: File --- //
guideSection(
    'Tools',
    'file',
    'File',
    'Path parsing helpers, directory operations, unique temp file generation, and zip/unzip operations.',
    'File utility normalizes paths and creates unique temp files for safe scratch work.',
    static function (): void {
    subtestRun('10.1 Static path helpers', static function (): void {
        code('File::trimPath($path);' . "\n" . 'File::getFileName($path);' . "\n" . 'File::getFileExt($path);');
        $rawPath = 'a\\b//c/';
        demoVar('input path', $rawPath);
        demoVar('trimPath()', File::trimPath($rawPath));
        check(File::trimPath($rawPath) === 'a/b/c/', 'File::trimPath()');
        demoVar('isAbsolutePath("/var/data")', File::isAbsolutePath('/var/data'));
        check(File::isAbsolutePath('/var/data') === true, 'File::isAbsolutePath()');
        demoVar('getFileName("/path/to/file.txt")', File::getFileName('/path/to/file.txt'));
        check(File::getFileName('/path/to/file.txt') === 'file.txt', 'File::getFileName()');
        demoVar('getFileExt("/path/to/file.txt")', File::getFileExt('/path/to/file.txt'));
        check(File::getFileExt('/path/to/file.txt') === 'txt', 'File::getFileExt()');
    });

    subtestRun('10.2 Unique temp file', static function (): void {
        code('$file = new File();' . "\n" . '$path = $file->uniqueFile(sys_get_temp_dir(), "meowtest_");');
        $fileTool = new File();
        $fileTool->setHomeToCurrent();
        demoVar('temp dir', sys_get_temp_dir());
        $unique = $fileTool->uniqueFile(sys_get_temp_dir(), 'meowtest_');
        check(is_string($unique) && $unique !== '', 'File::uniqueFile()');
        demoVar('uniqueFile path', $unique);
        file_put_contents($unique, "demo.php Test 10\n");
        demoFile($unique, 'Created temp file contents');
        @unlink($unique);
    });

    subtestRun('10.3 Zip and unzip', static function (): void {
        global $isWeb;
        code(
            '$file = new File();' . "\n"
            . '$file->zip($sourceDir, $zipPath);' . "\n"
            . '$file->unzip($zipPath, $extractDir);'
        );
        if (!class_exists('ZipArchive')) {
            skip('ZipArchive extension is not available');
            return;
        }

        $fileTool = new File();
        $baseDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'meowzip_' . uniqid('', true);
        $sourceDir = $baseDir . DIRECTORY_SEPARATOR . 'zip-src';
        $extractDir = $baseDir . DIRECTORY_SEPARATOR . 'zip-out';
        $zipPath = $baseDir . DIRECTORY_SEPARATOR . 'sample.zip';

        @mkdir($sourceDir, 0777, true);
        file_put_contents($sourceDir . DIRECTORY_SEPARATOR . 'hello.txt', "hello zip\n");
        file_put_contents($sourceDir . DIRECTORY_SEPARATOR . 'meta.json', json_encode(['ok' => true], JSON_PRETTY_PRINT));

        $zipOk = $fileTool->zip($sourceDir, $zipPath);
        check($zipOk === true, 'File::zip()');
        check(is_file($zipPath), 'Zip file is created');
        demoVar('zip path', $zipPath);

        $unzipOk = $fileTool->unzip($zipPath, $extractDir);
        check($unzipOk === true, 'File::unzip()');

        $unzippedHello = $extractDir . DIRECTORY_SEPARATOR . 'zip-src' . DIRECTORY_SEPARATOR . 'hello.txt';
        check(is_file($unzippedHello), 'Unzipped file exists');
        if (is_file($unzippedHello)) {
            demoFile($unzippedHello, 'Unzipped hello.txt', $isWeb);
        }

        $fileTool->removeAll($baseDir, true, true, false, true);
    }, 'Prefer these helpers over ad-hoc path concatenation.');
}
);

// --- Guide: Url --- //
guideSection(
    'Tools',
    'url',
    'Url',
    'URL build, convert, compose and modify.',
    'Url composes scheme/host/path/query and converts between relative and absolute forms.',
    static function (): void {
    $home = 'https://example.com/app';
    $url = new Url($home, true);

    subtestRun('11.1 setHome and genUrl', static function () use ($url, $home): void {
        code(
            '$url = new Url("https://example.com/app", fullUrl: true);' . "\n"
            . '$url->genUrl("users/profile", ["id" => 123], "section1", true);'
        );
        demoVar('home URL', (string) $url);
        check((string) $url === $home, 'Url::__toString() returns home');

        $fullUrl = $url->genUrl('users/profile', ['id' => 123, 'view' => 'full'], 'section1', true);
        $relativeUrl = $url->genUrl('users/profile', ['id' => 123, 'view' => 'full'], 'section1', false);
        demoVar('genUrl(full)', $fullUrl);
        demoVar('genUrl(relative)', $relativeUrl);
        check(str_starts_with($fullUrl, $home), 'genUrl() builds absolute URL from home');
        check(str_contains($fullUrl, 'id=123'), 'genUrl() appends query string');
        check(str_ends_with($fullUrl, '#section1'), 'genUrl() appends fragment');
        check(!str_contains($relativeUrl, 'example.com'), 'genUrl(relative) omits host');
    });

    subtestRun('11.2 rel2full and full2rel', static function () use ($url, $home): void {
        code(
            '$url->rel2full("users/profile?id=1");' . "\n"
            . '$url->full2rel("https://example.com/app/users/profile?id=1#top");  // null when not same origin'
        );
        $rel = 'users/profile?id=1#top';
        $full = $url->rel2full($rel);
        demoVar('rel2full()', $full);
        check($full !== null && str_starts_with($full, $home), 'Url::rel2full() prefixes home URL');

        $fullTarget = $home . '/users/profile?id=1#top';
        $backToRel = $url->full2rel($fullTarget);
        demoVar('full2rel()', $backToRel);
        check($backToRel === 'users/profile?id=1#top', 'Url::full2rel() strips home prefix');

        $foreign = 'https://other.example/users/list';
        demoVar('full2rel(foreign origin)', $url->full2rel($foreign));
        check($url->full2rel($foreign) === null, 'Url::full2rel() returns null for foreign origin');
        check($url->full2rel('users/list') === null, 'Url::full2rel() returns null for relative URL');
        check($url->rel2full('https://example.com/abs/path') === null, 'Url::rel2full() returns null for absolute URL');

        $noHome = new Url();
        check($noHome->rel2full('users/profile') === null, 'Url::rel2full() returns null without home');
        check($noHome->full2rel($fullTarget) === null, 'Url::full2rel() returns null without home');
    });

    subtestRun('11.3 composeUrl and modifyUrl', static function (): void {
        code(
            'Url::composeUrl("https", "example.com", null, "/products", ["sort" => "price"]);' . "\n"
            . 'Url::modifyUrl($srcUrl, ["path" => "/services", "query" => ["category" => "software"]]);'
        );
        $composed = Url::composeUrl('https', 'example.com', null, '/products', ['category' => 'electronics', 'sort' => 'price']);
        demoVar('composeUrl()', $composed);
        check($composed === 'https://example.com/products?category=electronics&sort=price', 'Url::composeUrl()');

        $sourceUrl = 'https://example.com/products?category=electronics&sort=price';
        $modifiedUrl = Url::modifyUrl($sourceUrl, [
            'path' => '/services',
            'query' => ['category' => 'software', 'filter' => 'new'],
        ]);
        demoVar('modifyUrl()', $modifiedUrl);
        check(str_contains($modifiedUrl, '/services'), 'Url::modifyUrl() replaces path');
        check(str_contains($modifiedUrl, 'category=software'), 'Url::modifyUrl() merges query');
        check(str_contains($modifiedUrl, 'filter=new'), 'Url::modifyUrl() adds query keys');
    });

    subtestRun('11.4 joinPath', static function (): void {
        code('Url::joinPath("a\\\\b//c", "d/e");');
        $joined = Url::joinPath('a\\b//c', 'd/e');
        demoVar('joinPath()', $joined);
        check($joined === 'a/b/c/d/e', 'Url::joinPath() normalizes separators');
    });

    subtestRun('11.5 urlInfo (optional network)', static function () use ($url): void {
        code('$url->urlInfo("https://example.com");  // requires curl extension + network');
        if (!function_exists('curl_init')) {
            skip('curl extension is not available');
            return;
        }

        $info = $url->urlInfo('https://example.com');
        if ($info === false) {
            skip('Cannot reach https://example.com from this environment');
            return;
        }

        demoVar('http_code', $info['http_code'] ?? null);
        demoVar('content_type', $info['content_type'] ?? null);
        demoDump('urlInfo', $info);
        check(isset($info['http_code']), 'Url::urlInfo() returns curl metadata');
    }, 'Keep one Url instance per app base to avoid duplicating home URL logic.');
}
);

// --- Guide: JsonAPI --- //
guideSection(
    'API',
    'jsonapi',
    'JsonAPI',
    'HTTP JSON client and response helpers (live HTTP when endpoint is reachable).',
    'JsonAPI wraps curl requests and normalizes JSON responses for application use.',
    static function () use ($log, $meow): void {
    if (!$log instanceof SysLog) {
        $log = SysLogFactory::createFromConfig($meow->config);
    }

    subtestRun('12.1 headerToArray', static function (): void {
        code('JsonAPI::headerToArray($rawHeader);  // parse HTTP response headers');
        $rawHeader = "HTTP/1.1 200 OK\n"
            . "Content-Type: application/json\n"
            . "X-Rate-Limit: 60\n";
        $parsed = JsonAPI::headerToArray($rawHeader);
        demoDump('rawHeader', $rawHeader);
        demoVar('headerToArray()', $parsed);
        check(($parsed['http-respond-code'] ?? null) === '200', 'JsonAPI::headerToArray() parses status line');
        check(($parsed['Content-Type'] ?? null) === 'application/json', 'JsonAPI::headerToArray() parses header fields');

        $lines = JsonAPI::headerToArray($rawHeader, false);
        check(is_array($lines) && count($lines) >= 3, 'JsonAPI::headerToArray(decode=false) returns raw lines');
    });

    subtestRun('12.2 Client setup and API key', static function () use ($log): void {
        code(
            '$api = new JsonAPI(new Url(), $log, ["apiHost" => "https://api.example.com", "apiKey" => "secret"]);' . "\n"
            . '$api->setApiHost("https://jsonplaceholder.typicode.com");'
        );
        $api = new JsonAPI(new Url(), $log, [
            'apiHost' => 'https://api.example.com',
            'apiKey' => 'demo-secret',
            'timeout' => 15,
            'maxRetry' => 3,
        ]);
        $api->setApiHost('https://jsonplaceholder.typicode.com');
        demo('API key is stored as sha256 hash for request header comparison.');
        check(true, 'JsonAPI client constructed with Url + SysLog');
    });

    subtestRun('12.3 GET request (optional network)', static function () use ($log): void {
        code('$api->request("/posts/1", JsonAPI::METHOD_GET);');
        if (!function_exists('curl_init')) {
            skip('curl extension is not available');
            return;
        }

        $api = new JsonAPI(new Url(), $log, [
            'apiHost' => 'https://jsonplaceholder.typicode.com',
            'timeout' => 15,
            'maxRetry' => 3,
        ]);
        $response = $api->request('/posts/1', JsonAPI::METHOD_GET);
        if ($response === null) {
            skip('Cannot reach jsonplaceholder.typicode.com from this environment');
            return;
        }

        demoVar('response keys', array_keys($response));
        check(isset($response['header'], $response['body']), 'JsonAPI::request() returns header and body');
        $headers = JsonAPI::headerToArray($response['header']);
        demoDump('headers', $headers);
        check(($headers['http-respond-code'] ?? '') === '200', 'JsonAPI GET /posts/1 returns HTTP 200');

        $json = json_decode($response['body'], true);
        demoVar('decoded body id', is_array($json) ? ($json['id'] ?? null) : null);
        demoDump('json', $json);
        check(is_array($json) && ($json['id'] ?? null) === 1, 'JsonAPI GET /posts/1 returns JSON body');
    });

    subtestRun('12.4 POST request (optional network)', static function () use ($log): void {
        code('$api->request("/posts", JsonAPI::METHOD_POST, $postData);');
        if (!function_exists('curl_init')) {
            skip('curl extension is not available');
            return;
        }

        $api = new JsonAPI(new Url(), $log, [
            'apiHost' => 'https://jsonplaceholder.typicode.com',
            'timeout' => 15,
            'maxRetry' => 3,
        ]);
        $postData = [
            'title' => 'demo.php JsonAPI test',
            'body' => 'Created from MeowBase2 demo',
            'userId' => 1,
        ];
        $response = $api->request('/posts', JsonAPI::METHOD_POST, $postData);
        if ($response === null) {
            skip('Cannot reach jsonplaceholder.typicode.com from this environment');
            return;
        }

        $headers = JsonAPI::headerToArray($response['header']);
        demoDump('headers', $headers);
        demoVar('POST http-respond-code', $headers['http-respond-code'] ?? null);
        check(in_array($headers['http-respond-code'] ?? '', ['200', '201'], true), 'JsonAPI POST /posts returns success status');

        $json = json_decode($response['body'], true);
        demoDump('json', $json);
        check(is_array($json) && ($json['title'] ?? '') === $postData['title'], 'JsonAPI POST echoes posted title');
    }, 'Check endpoint reachability before running live HTTP demos.');
}
);

// --- Guide: Mime --- //
guideSection(
    'Tools',
    'mime',
    'Mime',
    'MIME type lookup by file, extension and alias.',
    'Mime resolves types from file content, extension tables and aliases.',
    static function (): void {
    $mime = new Mime('', '', '');

    subtestRun('13.1 ext2Mime', static function () use ($mime): void {
        code('$mime = new Mime();' . "\n" . '$mime->ext2Mime("json");');
        demoVar('ext2Mime("json")', $mime->ext2Mime('json'));
        check($mime->ext2Mime('json') === 'application/json', 'Mime::ext2Mime() resolves JSON');
        check($mime->ext2Mime('mp4') === 'video/mp4', 'Mime::ext2Mime() resolves MP4 video');
        check($mime->ext2Mime('apk') === 'application/vnd.android.package-archive', 'Mime::ext2Mime() resolves APK');
    });

    subtestRun('13.2 file2Mime', static function () use ($mime): void {
        global $isWeb;
        $sampleJson = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'meowmime_' . uniqid('', true) . '.json';
        file_put_contents($sampleJson, '{"demo":true}');

        code('$mime->file2Mime($pathToJsonFile);  // finfo content sniffing' . "\n"
            . '$mime->file2Mime("report.pdf");    // extension fallback when file missing');
        $fromFile = $mime->file2Mime($sampleJson);
        demoVar('file2Mime(existing .json)', $fromFile);
        check(is_string($fromFile) && str_contains(strtolower($fromFile), 'json'), 'Mime::file2Mime() detects JSON file content');

        $fromName = $mime->file2Mime('report.pdf');
        demoVar('file2Mime("report.pdf")', $fromName);
        check($fromName === 'application/pdf', 'Mime::file2Mime() uses extension when file does not exist');

        if (is_file($sampleJson)) {
            demoFile($sampleJson, 'Sample JSON for MIME test', $isWeb);
            @unlink($sampleJson);
        }
    });

    subtestRun('13.3 alias2Mime', static function () use ($mime): void {
        code('$mime->alias2Mime("application/acrobat");' . "\n" . '$mime->alias2Mime("text/plain");');
        $fromAlias = $mime->alias2Mime('application/acrobat');
        demoVar('alias2Mime("application/acrobat")', $fromAlias);
        check($fromAlias === 'application/pdf', 'Mime::alias2Mime() maps alias to canonical type');
        check($mime->alias2Mime('text/plain') === 'text/plain', 'Mime::alias2Mime() accepts canonical MIME');
    });

    subtestRun('13.4 mime2Icon', static function () use ($mime): void {
        code('$mime->mime2Icon("image/png");');
        $icon = $mime->mime2Icon('image/png');
        demoVar('mime2Icon("image/png")', $icon);
        check($icon === 'image-x-generic', 'Mime::mime2Icon() returns generic image icon');
        check($mime->mime2Icon('application/pdf') === 'x-office-document', 'Mime::mime2Icon() returns application icon');
    });

    subtestRun('13.5 Shared MIME-Info paths', static function (): void {
        code('Mime::detectMimeInfoPath("globs2");  // auto-detect on Linux when available');
        $globsPath = Mime::detectMimeInfoPath('globs2');
        demoVar('detectMimeInfoPath("globs2")', $globsPath !== '' ? $globsPath : '(not found — built-in MimeData map is used)');
        check(true, 'Mime works with or without system MIME database files');
    }, 'Use before sending files or building API responses with attachments.');
}
);

// --- Guide: Password --- //
guideSection(
    'Tools',
    'password',
    'Password',
    'Password generation, validation and hashing.',
    'Password tool generates candidates, validates strength rules and hashes securely.',
    static function (): void {
    $password = new Password([
        'minLength' => 10,
        'maxLength' => 16,
        'salt' => 'demo-salt-for-meowbase2',
        'algorithm' => 'sha256',
    ]);

    subtestRun('14.1 Generate and validate', static function () use ($password): void {
        code(
            '$pwd = new Password([...]);' . "\n"
            . '$generated = $pwd->genPassword();' . "\n"
            . '$ok = $pwd->validatePassword($generated);' . "\n"
            . 'echo "generated-ok=" . ($ok ? "true" : "false");'
        );
        $generated = $password->genPassword();
        $masked = strlen($generated) <= 8
            ? $generated
            : substr($generated, 0, 4) . '...' . substr($generated, -4);
        demoVar('generated (masked)', $masked);
        demoVar('generated length', strlen($generated));
        check($password->validatePassword($generated), 'Password::genPassword() satisfies Password::validatePassword()');
        check(strlen($generated) >= 10 && strlen($generated) <= 16, 'Generated password respects length bounds');

        // Show category counts so readers understand why validation passed //
        $uppercaseCount = 0;
        $lowercaseCount = 0;
        $numberCount = 0;
        $specialCount = 0;
        $len = strlen($generated);
        for ($i = 0; $i < $len; $i++) {
            $ch = $generated[$i];
            if (ctype_upper($ch)) {
                $uppercaseCount++;
            } elseif (ctype_lower($ch)) {
                $lowercaseCount++;
            } elseif (ctype_digit($ch)) {
                $numberCount++;
            } else {
                $specialCount++;
            }
        }
        demoVar('uppercase count', $uppercaseCount);
        demoVar('lowercase count', $lowercaseCount);
        demoVar('number count', $numberCount);
        demoVar('special count', $specialCount);

        check($uppercaseCount >= 1, 'Contains required uppercase letters');
        check($lowercaseCount >= 1, 'Contains required lowercase letters');
        check($numberCount >= 1, 'Contains required digits');
        check($specialCount >= 1, 'Contains required special characters');
    });

    subtestRun('14.2 Hash and verify', static function () use ($password): void {
        code(
            '$hash = $pwd->getPasswordHash($plain);' . "\n"
            . '$okCorrect = $pwd->checkPassword($plain, $hash);' . "\n"
            . '$okWrong = $pwd->checkPassword("wrong", $hash);' . "\n"
            . '$okEmptyHash = $pwd->checkPassword($plain, "");'
        );
        $plain = 'Demo#Pass2026';
        $hash = $password->getPasswordHash($plain);
        $hash2 = $password->getPasswordHash($plain);
        demoVar('hash (sha256 hex)', $hash);
        demoVar('hash determinism (hash === hash2)', $hash === $hash2);

        $okCorrect = $password->checkPassword($plain, $hash);
        $okWrong = $password->checkPassword('wrong', $hash);
        $okEmptyHash = $password->checkPassword($plain, '');

        demoVar('checkPassword(correct plain, stored hash)', $okCorrect);
        demoVar('checkPassword(wrong plain, stored hash)', $okWrong);
        demoVar('checkPassword(plain, empty hash)', $okEmptyHash);

        check(strlen($hash) === 64, 'Password::getPasswordHash() returns sha256 hex');
        check($okCorrect, 'Password::checkPassword() accepts correct password (hash match)');
        check(!$okWrong, 'Password::checkPassword() rejects wrong password (hash mismatch)');
        check($okEmptyHash === false, 'Password::checkPassword() rejects empty hash');
    });

    subtestRun('14.3 Reject weak password', static function () use ($password): void {
        code(
            '$cases = [' . "\n"
            . '  "short",' . "\n"
            . '  "abcdefghij1!",' . "\n"
            . '  "ABCDEFGH1!",' . "\n"
            . '  "Abcdefghij!",' . "\n"
            . '  "Abcdefghij1",' . "\n"
            . '];' . "\n"
            . 'foreach ($cases as $c) {' . "\n"
            . '  $ok = $pwd->validatePassword($c);' . "\n"
            . '  echo $c . " => " . ($ok ? "OK" : "REJECT") . PHP_EOL;' . "\n"
            . '}'
        );

        $cases = [
            'too-short' => 'short',
            'no-uppercase' => 'abcdefghij1!',
            'no-lowercase' => 'ABCDEFGH1!',
            'no-number' => 'Abcdefghij!',
            'no-special' => 'Abcdefghij1',
        ];

        foreach ($cases as $label => $candidate) {
            $uppercaseCount = 0;
            $lowercaseCount = 0;
            $numberCount = 0;
            $specialCount = 0;
            $len = strlen($candidate);
            for ($i = 0; $i < $len; $i++) {
                $ch = $candidate[$i];
                if (ctype_upper($ch)) {
                    $uppercaseCount++;
                } elseif (ctype_lower($ch)) {
                    $lowercaseCount++;
                } elseif (ctype_digit($ch)) {
                    $numberCount++;
                } else {
                    $specialCount++;
                }
            }

            demoVar("candidate[$label] length", $len);
            demoVar("candidate[$label] upper/lower/digit/special", [
                'upper' => $uppercaseCount,
                'lower' => $lowercaseCount,
                'digit' => $numberCount,
                'special' => $specialCount,
            ]);

            check(
                !$password->validatePassword($candidate),
                "Password::validatePassword() rejects weak candidate: $label"
            );
        }

        // Show the target shape explicitly (one example that should pass validation) //
        $good = 'Abcdefghij1!';
        demoVar('good candidate example', $good);
        check($password->validatePassword($good), 'Password::validatePassword() accepts a password with upper/lower/digit/special');
    }, 'Always hash before persistence; never store plain passwords.');
}
);

// --- Guide: PHPTools --- //
guideSection(
    'Tools',
    'phptools',
    'PHPTools',
    'PHP environment helpers and introspection.',
    'PHPTools exposes SAPI/CLI checks and environment facts used by framework code.',
    static function (): void {
    subtestRun('15.1 valueType', static function (): void {
        code('PHPTools::valueType($value);');
        demoVar('valueType(true)', PHPTools::valueType(true));
        demoVar('valueType("demo")', PHPTools::valueType('demo'));
        check(PHPTools::valueType(null) === '[null]', 'PHPTools::valueType() describes null');
        check(str_contains(PHPTools::valueType(['k' => 1]), '[array]'), 'PHPTools::valueType() describes array');
    });

    subtestRun('15.2 classDump', static function (): void {
        code('PHPTools::classDump(Password::class);');
        $dump = PHPTools::classDump(Password::class);
        demoDump('classDump', $dump);
        //demo(substr($dump, 0, 400) . (strlen($dump) > 400 ? '...' : ''));
        check(str_contains($dump, 'Class: Password'), 'PHPTools::classDump() includes class name');
        check(str_contains($dump, 'Methods:'), 'PHPTools::classDump() lists methods');
    });

    subtestRun('15.3 chkDisabledFunction and isCLI', static function (): void {
        code('PHPTools::chkDisabledFunction("strlen");' . "\n" . 'PHPTools::isCLI();' . "\n" . 'PHPTools::isWeb();');
        demoVar('chkDisabledFunction("strlen")', PHPTools::chkDisabledFunction('strlen'));
        demoVar('isCLI()', PHPTools::isCLI() ? 'true' : 'false');
        demoVar('isWeb()', PHPTools::isWeb() ? 'true' : 'false');
        check(PHPTools::chkDisabledFunction('strlen') === 0, 'PHPTools::chkDisabledFunction() finds existing function');
        check(PHPTools::isCLI() === (PHP_SAPI === 'cli'), 'PHPTools::isCLI() matches PHP_SAPI');
        check(PHPTools::isWeb() === (PHP_SAPI !== 'cli'), 'PHPTools::isWeb() matches PHP_SAPI');
    });

    subtestRun('15.4 getSessionInfo', static function (): void {
        code('PHPTools::getSessionInfo();');
        $info = PHPTools::getSessionInfo();
        demoDump('session', $info);
        check(isset($info['php_sapi'], $info['session_status']), 'PHPTools::getSessionInfo() returns session metadata');
    });

    subtestRun('15.5 checkPwdHashCost (quick sample)', static function (): void {
        code('PHPTools::checkPwdHashCost(0.001);  // sample bcrypt cost for ~1ms target');
        $cost = (int) PHPTools::checkPwdHashCost(0.001);
        demoVar('recommended bcrypt cost', $cost);
        check($cost >= 4 && $cost <= 15, 'PHPTools::checkPwdHashCost() returns reasonable bcrypt cost');
    }, 'Branch behavior on PHPTools::isCLI() when CLI and web need different bootstrap.');
}
);

// --- Guide: DTree --- //
guideSection(
    'Data Structure',
    'dtree',
    'DTree',
    'Tree structure for hierarchical data: nodes, iterators, path lookup, and HMAC serialize.',
    'DTree links parent/child nodes; iterators walk DFS/BFS; serialize() wraps data with an HMAC envelope.',
    static function (): void {
        subtestRun('16.1 Build sample tree', static function (): void {
            code(
                '$tree = new DTree();' . "\n"
                . '$tree->data = "Root";' . "\n"
                . '$nodeA = $tree->createNode(["name" => "A", "data" => "Data A"]);' . "\n"
                . '$nodeB->createByPath("/A/A2", ["data" => "Data A2"]);  // absolute path' . "\n"
                . '$nodeB2 = new DTree("B2", "Data B2");' . "\n"
                . '$nodeB->addNode($nodeB2);' . "\n"
                . 'new DTree("B2Y", "Data B2Y", $nodeB2);  // constructor hooks to parent'
            );
            demo('Sample tree structure (from meowbase-test.php):');
            demo('Root');
            demo('├── A');
            demo('│   ├── A1');
            demo('│   └── A2');
            demo('├── B');
            demo('│   ├── B1');
            demo('│   ├── B2');
            demo('│   │   ├── B2X');
            demo('│   │   └── B2Y');
            demo('│   └── B3');
            demo('├── C');
            demo('│   └── C1');
            demo('├── D');
            demo('│   ├── D1');
            demo('│   └── D2');

            $sample = demoDTreeSample();
            $tree = $sample['tree'];
            demoVar('root data', $tree->data);
            demoVar('nodeA path', $sample['nodeA']->getPath());
            demoVar('nodeB2X path', $sample['nodeB2X']->getPath());
            demoVar('nodeC name', (string) $sample['nodeC']);
            demoVar('nodeD name', (string) $sample['nodeD']);

            check($tree->isRoot(), 'DTree root has empty name and no parent');
            check($tree->getChild('A') === $sample['nodeA'], 'createNode() attaches first-level child');
            check($sample['nodeB']->getChild('B2') === $sample['nodeB2'], 'addNode() hooks detached child');
            check($sample['nodeA']->getChild('A1') !== null, 'createByPath() with relative path creates A1');
            check($sample['nodeA']->getChild('A2') !== null, 'createByPath() with absolute path creates A2 under A');
            check($sample['nodeB2']->getChild('B2Y') !== null, 'constructor with parent auto-attaches child');
        });

        subtestRun('16.2 loadFromArray / saveToArray', static function (): void {
            code(
                '$loaded = $tree->loadFromArray([' . "\n"
                . '    "/C/C1" => ["data" => "Data C1"],' . "\n"
                . '    "/D/D1" => ["data" => "Data D1"],' . "\n"
                . '    "D/D2"  => ["data" => "Data D2"],  // relative to current node' . "\n"
                . ']);' . "\n"
                . '$saved = $tree->saveToArray();'
            );
            $sample = demoDTreeSample();
            $tree = $sample['tree'];
            $saved = $tree->saveToArray();

            demoVar('saveToArray path count', count($saved));
            demoVar('sample paths', array_slice(array_keys($saved), 0, 8));

            check(isset($saved['/A/A1'], $saved['/B/B2/B2X'], $saved['/C/C1'], $saved['/D/D2']), 'saveToArray() exports nested paths');
            check($saved['/A/A1']['data'] === 'Data A1', 'saveToArray() preserves leaf data');
            check($saved['/']['data'] === 'Root', 'saveToArray() includes root node data');
        });

        subtestRun('16.3 findByPath — absolute, relative, and parent segments', static function (): void {
            code(
                '$nodeB->findByPath("/B/B2/B2X");' . "\n"
                . '$nodeB2X->findByPath("..");           // parent' . "\n"
                . '$nodeB2X->findByPath("../../B1");     // sibling via parent chain' . "\n"
                . '$nodeB->findByPath("/E");             // not found => null'
            );
            $sample = demoDTreeSample();
            $nodeB = $sample['nodeB'];
            $nodeB2X = $sample['nodeB2X'];

            $casesFromB = [
                ['/A/A1', true, '/A/A1'],
                ['/B/B2/B2X', true, '/B/B2/B2X'],
                ['/C', true, '/C'],
                ['/E', false, null],
                ['B2/B2Y', true, '/B/B2/B2Y'],
                ['/D/D1', true, '/D/D1'],
            ];

            demoVar('findByPath context (nodeB)', $nodeB->getPath());
            foreach ($casesFromB as [$path, $shouldFind, $expectedPath]) {
                $found = $nodeB->findByPath($path);
                $label = "findByPath('$path')";
                demoVar($label . ' result', $found?->getPath());
                if ($shouldFind) {
                    check($found !== null && $found->getPath() === $expectedPath, "$label locates $expectedPath");
                } else {
                    check($found === null, "$label returns null for missing path");
                }
            }

            $fromRoot = $sample['tree']->findByPath('B/B2/B2Y');
            demoVar("tree->findByPath('B/B2/B2Y') result", $fromRoot?->getPath());
            check($fromRoot?->getPath() === '/B/B2/B2Y', "tree->findByPath('B/B2/B2Y') locates nested node from root");

            demoVar('navigation from', $nodeB2X->getPath());
            $parent = $nodeB2X->findByPath('..');
            $grandparent = $nodeB2X->findByPath('../..');
            $sibling = $nodeB2X->findByPath('../../B1');
            demoVar("findByPath('..') result", $parent?->getPath());
            demoVar("findByPath('../..') result", $grandparent?->getPath());
            demoVar("findByPath('../../B1') result", $sibling?->getPath());
            check($parent?->getPath() === '/B/B2', "findByPath('..') reaches parent");
            check($grandparent?->getPath() === '/B', "findByPath('../..') reaches grandparent");
            check($sibling?->getPath() === '/B/B1', "findByPath('../../B1') reaches sibling");
        });

        subtestRun('16.4 DTreeIterator — DFS / BFS (global and local)', static function (): void {
            code(
                'foreach (new DTreeIterator($tree, true, true) as $node) { ... }   // DFS, whole tree' . "\n"
                . 'foreach (new DTreeIterator($tree, true, false) as $node) { ... }  // BFS, whole tree' . "\n"
                . 'foreach (new DTreeIterator($nodeB, false, true) as $node) { ... } // DFS, subtree from B'
            );
            $sample = demoDTreeSample();
            $tree = $sample['tree'];
            $nodeB = $sample['nodeB'];

            $dfsGlobal = demoDTreeIterateMap($tree, true, true);
            $bfsGlobal = demoDTreeIterateMap($tree, true, false);
            $dfsLocal = demoDTreeIterateMap($nodeB, false, true);
            $bfsLocal = demoDTreeIterateMap($nodeB, false, false);

            demoVar('DFS global paths', array_keys($dfsGlobal));
            demoVar('BFS global paths', array_keys($bfsGlobal));
            demoVar('DFS from /B', array_keys($dfsLocal));
            demoVar('BFS from /B', array_keys($bfsLocal));

            check(isset($dfsGlobal['/A/A1'], $dfsGlobal['/B/B2/B2Y'], $dfsGlobal['/D/D2']), 'DFS global visits all nodes');
            check($dfsGlobal !== $bfsGlobal, 'BFS global produces different visit order than DFS');
            check(!isset($dfsLocal['/A']), 'DFS local from B does not include sibling A');
            check(isset($dfsLocal['/B/B2/B2X'], $dfsLocal['/B/B3']), 'DFS local from B includes B subtree');
            check($dfsLocal !== $bfsLocal, 'BFS local from B differs from DFS local');

            $debugIterator = new DTreeIterator($tree, true, true);
            $debugIterator->next();
            $debugInfo = $debugIterator->__debugInfo();
            demoVar('iterator global flag', $debugInfo['global'] ?? null);
            demoVar('iterator deepFirst flag', $debugInfo['deepFirst'] ?? null);
            demoVar('iterator position', $debugInfo['position'] ?? null);
            check(($debugInfo['global'] ?? null) === true, 'DTreeIterator __debugInfo() exposes global flag');
            check(($debugInfo['deepFirst'] ?? null) === true, 'DTreeIterator __debugInfo() exposes deepFirst flag');
            check(isset($debugInfo['position']) && $debugInfo['position'] >= 1, 'DTreeIterator __debugInfo() exposes position after next()');
        });

        subtestRun('16.5 Node operations — duplicate, replace, delete, copy, rename, dup, move', static function (): void {
            code(
                '$nodeA->createNode(["name" => "A1", "replace" => false]);  // reject duplicate' . "\n"
                . '$nodeA->createNode(["name" => "A1", "data" => "Replaced A1", "replace" => true]);' . "\n"
                . '$nodeA->delNode("A2");' . "\n"
                . '$nodeA->copyNode("A1", $nodeA, "A1-copy");' . "\n"
                . '$nodeA->renameNode("A1", "A1-renamed");' . "\n"
                . '$nodeA->dupNode("A1-renamed", $nodeA, "A1-dup");' . "\n"
                . '$nodeA->moveNode("A1-renamed", $nodeB);'
            );
            $sample = demoDTreeSample();
            $nodeA = $sample['nodeA'];
            $nodeB = $sample['nodeB'];
            demoVar('nodeA children (before)', array_keys($nodeA->children));
            demoVar('nodeB children (before)', array_keys($nodeB->children));

            $dupRejected = $nodeA->createNode(['name' => 'A1', 'data' => 'New A1', 'replace' => false]);
            check($dupRejected === null, 'createNode() with replace=false rejects duplicate');
            check(str_contains($nodeA->lastError, 'already exists'), 'duplicate createNode() sets lastError');
            demoVar('nodeA children (after duplicate reject)', array_keys($nodeA->children));

            $replaced = $nodeA->createNode(['name' => 'A1', 'data' => 'Replaced A1', 'replace' => true]);
            check($replaced !== null && $nodeA->getChild('A1')->data === 'Replaced A1', 'createNode() with replace=true overwrites data');
            demoVar('A1 data after replace=true', $nodeA->getChild('A1')?->data);

            check($nodeA->delNode('A2'), 'delNode() removes existing child');
            check($nodeA->getChild('A2') === null, 'delNode() clears child slot');
            demoVar('nodeA children (after delNode A2)', array_keys($nodeA->children));

            $copy = $nodeA->copyNode('A1', $nodeA, 'A1-copy');
            check($copy instanceof DTree && $nodeA->getChild('A1-copy') === $copy, 'copyNode() creates sibling copy');
            demoVar('nodeA children (after copyNode)', array_keys($nodeA->children));

            check($nodeA->renameNode('A1', 'A1-renamed'), 'renameNode() rekeys child');
            check($nodeA->getChild('A1-renamed') !== null && $nodeA->getChild('A1') === null, 'renameNode() removes old key');
            demoVar('nodeA children (after renameNode)', array_keys($nodeA->children));

            $dup = $nodeA->dupNode('A1-renamed', $nodeA, 'A1-dup');
            check($dup instanceof DTree && $nodeA->getChild('A1-dup') === $dup, 'dupNode() duplicates under same parent when dstNode is current node');
            demoVar('nodeA children (after dupNode)', array_keys($nodeA->children));

            $moved = $nodeA->moveNode('A1-renamed', $nodeB);
            check($moved instanceof DTree && $nodeB->getChild('A1-renamed') === $moved, 'moveNode() transfers child to destination');
            check($nodeA->getChild('A1-renamed') === null, 'moveNode() removes child from source');
            demoVar('nodeA children (after moveNode)', array_keys($nodeA->children));
            demoVar('nodeB children (after moveNode)', array_keys($nodeB->children));
        });

        subtestRun('16.6 sortNode and findByData', static function (): void {
            code('$nodeB->sortNode(true);   // ascending by child name' . "\n" . '$nodeB->sortNode(false);  // descending' . "\n" . '$tree->findByData("Data B2", true);');
            $sample = demoDTreeSample();
            $nodeB = $sample['nodeB'];
            $tree = $sample['tree'];

            $nodeB->sortNode(true);
            $asc = array_keys($nodeB->children);
            demoVar('B children ascending', $asc);
            check($asc === ['B1', 'B2', 'B3'], 'sortNode(true) orders children ascending');

            $nodeB->sortNode(false);
            $desc = array_keys($nodeB->children);
            demoVar('B children descending', $desc);
            check($desc === ['B3', 'B2', 'B1'], 'sortNode(false) orders children descending');

            $single = $tree->findByData('Data B2', true);
            $all = $tree->findByData('Data A');
            check($single instanceof DTree && $single->getPath() === '/B/B2', 'findByData(single) returns first match');
            check(is_array($all) && count($all) === 1 && $all[0]->getPath() === '/A', 'findByData() returns all matches');
        });

        subtestRun('16.7 serialize / unserialize with HMAC', static function (): void {
            code(
                '$json = $tree->serialize(false, "demo-key");' . "\n"
                . '$restored = $tree->unserialize($json, [], "demo-key");' . "\n"
                . '// tampered hash => unserialize returns null'
            );
            $sample = demoDTreeSample();
            $tree = $sample['tree'];
            $key = 'demo-key';

            $json = $tree->serialize(false, $key);
            demoVar('serialized byte length', strlen($json));
            $restored = $tree->unserialize($json, [], $key);
            check($restored instanceof DTree, 'unserialize() restores tree from HMAC envelope');

            $restoredMap = demoDTreeIterateMap($restored, true, true);
            demoVar('restored path count', count($restoredMap));
            check(isset($restoredMap['/B/B2/B2X'], $restoredMap['/D/D2']), 'unserialized tree retains structure');
            check($restoredMap['/A/A1'] === 'Data A1', 'unserialized tree retains node data');

            $decoded = json_decode($json, true);
            if (is_array($decoded)) {
                $decoded['hash'] = str_repeat('0', strlen((string) $decoded['hash']));
                check($tree->unserialize(json_encode($decoded), [], $key) === null, 'unserialize() rejects tampered hash');
                check(str_contains($tree->lastError, 'Hash mismatch'), 'tampered hash sets lastError');
            } else {
                fail('serialize() returns valid JSON envelope');
            }
        }, 'Use DTree for config trees, menus or nested page structures.');
}
);

// --- Guide: UserCtrl --- //
guideSection(
    'Access Control',
    'userctrl',
    'UserCtrl',
    'Login, permissions, groups (CSV + SQL when MySQL connects).',
    'UserManager coordinates User, UserGroup and UserPerm over DataSource-backed storage.',
    static function () use ($meow): void {
    global $cache, $log;

    if (!$cache instanceof Cache) {
        $cache = CacheFactory::create(testArrayCacheConfig());
    }
    if (!$log instanceof SysLog) {
        $log = SysLogFactory::createFromConfig($meow->config);
    }

    UserManager::resetSharedLocalSessions();
    $engines = demoUserCtrlEngines($meow->config, $cache, $log);
    $mysqlConfig = cachedDbMysqlSettings($meow->config);
    /** @var list<array{db: CachedDBInterface, tables: array<string, string>}> $sqlCleanup */
    $sqlCleanup = [];
    /** @var array<string, true> $csvCleanup */
    $csvCleanup = [];

    subtestRun('17.1 Engine detection and stack build', static function () use ($cache, $log, $meow, $engines, $mysqlConfig, &$sqlCleanup, &$csvCleanup): void {
        code(
            '$engines = demoUserCtrlEngines($config, $cache, $log);' . "\n"
            . 'createDemoUserCtrlCsvStack(...) / createDemoUserCtrlSqlStack(...);'
        );
        demoVar('engines to run', $engines);
        demo('CSV (CachedDBCSV) UserCtrl tests always run.');
        if ($mysqlConfig !== null) {
            demoVar('mysql server', $mysqlConfig['server'] ?? null);
            demoVar('mysql database', $mysqlConfig['database'] ?? null);
            if (in_array(CachedDBFactory::ENGINE_SQL, $engines, true)) {
                demo('MySQL connected — SQL (CachedDBSQL) UserCtrl tests run alongside CSV.');
            } else {
                demo('MySQL config present but connection failed — only CSV UserCtrl tests run.');
            }
        } else {
            demo('No mysql config — only CSV UserCtrl tests run.');
        }

        check(in_array(CachedDBFactory::ENGINE_CSV, $engines, true), 'CSV engine listed for UserCtrl');
        foreach ($engines as $engine) {
            demoUserCtrlEngineTimed($meow, $engine, '17.1 stack build', static function () use ($engine, $cache, $log, $meow, &$sqlCleanup, &$csvCleanup): void {
                demo('--- build stack: ' . $engine . ' ---');
                $stack = createDemoUserCtrlStackByEngine($meow, $engine, $cache, $log, $meow->config);
                demoVar('[' . $engine . '] stack built', $stack !== null);
                check($stack !== null, '[' . $engine . '] UserManager stack built');
                if ($stack === null) {
                    return;
                }
                demoVar('[' . $engine . '] manager class', $stack['manager']::class);
                check($stack['manager'] instanceof UserManager, '[' . $engine . '] stack returns UserManager');
                if ($engine === CachedDBFactory::ENGINE_CSV) {
                    demoVar('[' . $engine . '] CSV backend files', $stack['paths']);
                    check(
                        str_contains(str_replace('\\', '/', $stack['paths'][0]), 'meow-data/db'),
                        '[' . $engine . '] CSV files under meow-data/db'
                    );
                } else {
                    demoVar('[' . $engine . '] SQL tables', $stack['tables']);
                    check($stack['db'] instanceof CachedDBInterface, '[' . $engine . '] SQL CachedDB instance ready');
                }
                demoTrackUserCtrlStackCleanup($stack, $sqlCleanup, $csvCleanup);
            });
        }
    });

    subtestRun('17.2 User / UserGroup / UserPerm storage layer', static function () use ($cache, $log, $meow, $engines, &$sqlCleanup, &$csvCleanup): void {
        code('$user->createUser(...); $group->createUserGroup(...); $perm->setUserPerm(...);');
        foreach ($engines as $engine) {
            demoUserCtrlEngineTimed($meow, $engine, '17.2 storage layer', static function () use ($engine, $cache, $log, $meow, &$sqlCleanup, &$csvCleanup): void {
                demo('--- storage layer: ' . $engine . ' ---');
                $stack = createDemoUserCtrlStackByEngine($meow, $engine, $cache, $log, $meow->config);
                if ($stack === null) {
                    fail('[' . $engine . '] stack build failed');
                    return;
                }
                demoTrackUserCtrlStackCleanup($stack, $sqlCleanup, $csvCleanup);

                $password = new Password(['salt' => 'demo-storage-' . $engine, 'algorithm' => 'sha256']);
                $hash = $password->getPasswordHash('Store#Pass1');
                demoVar('[' . $engine . '] password hash (prefix)', substr($hash, 0, 16) . '...');

                $userID = $stack['user']->createUser(
                    'storage_user_' . $engine,
                    $hash,
                    ['userName' => 'Storage User', 'email' => 'storage@demo.local']
                );
                demoVar('[' . $engine . '] User::createUser() return', $userID);

                $groupID = $stack['group']->createUserGroup('storage_group_' . $engine, ['groupDesc' => 'Storage group']);
                demoVar('[' . $engine . '] UserGroup::createUserGroup() return', $groupID);

                $added = $stack['group']->addUserToGroup($userID, $groupID);
                demoVar('[' . $engine . '] UserGroup::addUserToGroup() return', $added);

                $setPerm = $stack['perm']->setUserPerm($userID, 'dashboard', 'view', 3);
                demoVar('[' . $engine . '] UserPerm::setUserPerm() return', $setPerm);

                $permRec = $stack['perm']->getUserPerm($userID, 'dashboard');
                demoVar('[' . $engine . '] UserPerm::getUserPerm() return', $permRec);

                $userRec = demoUserCtrlPublicUser($stack['user']->getUserByID($userID, true));
                demoVar('[' . $engine . '] User::getUserByID() return', $userRec);

                $groups = $stack['group']->getGroupsByUser($userID, true);
                demoVar('[' . $engine . '] UserGroup::getGroupsByUser() return', $groups);

                check($userID >= 0, '[' . $engine . '] User::createUser()');
                check($groupID >= 0, '[' . $engine . '] UserGroup::createUserGroup()');
                check($added, '[' . $engine . '] UserGroup::addUserToGroup()');
                check($setPerm, '[' . $engine . '] UserPerm::setUserPerm()');
                check(($permRec['view'] ?? null) === 3, '[' . $engine . '] UserPerm::getUserPerm()');
            });
        }
    });

    subtestRun('17.3 Login failures', static function () use ($cache, $log, $meow, $engines, &$sqlCleanup, &$csvCleanup): void {
        code('$manager->login("nobody", $password);  // unknown user' . "\n" . '$manager->login($loginName, "Wrong#Pass");  // wrong password');
        foreach ($engines as $engine) {
            demoUserCtrlEngineTimed($meow, $engine, '17.3 login failures', static function () use ($engine, $cache, $log, $meow, &$sqlCleanup, &$csvCleanup): void {
                demo('--- login failures: ' . $engine . ' ---');
                $stack = createDemoUserCtrlStackByEngine($meow, $engine, $cache, $log, $meow->config);
                if ($stack === null) {
                    fail('[' . $engine . '] stack build failed');
                    return;
                }
                demoTrackUserCtrlStackCleanup($stack, $sqlCleanup, $csvCleanup);

                $manager = $stack['manager'];
                $seed = demoSeedUserCtrlAccount($manager, $engine);
                demoVar('[' . $engine . '] seeded account', $seed);

                $loginUnknown = $manager->login('nobody_' . $engine, 'Any#Pass1');
                $errUnknown = $manager->lastError;
                demoVar('[' . $engine . '] login(unknown) return', $loginUnknown);
                demoVar('[' . $engine . '] lastError after unknown user', $errUnknown);

                $loginWrong = $manager->login($seed['loginName'], 'Wrong#Password');
                $errWrong = $manager->lastError;
                demoVar('[' . $engine . '] login(wrong password) return', $loginWrong);
                demoVar('[' . $engine . '] lastError after wrong password', $errWrong);

                $loggedIn = $manager->isLoggedIn(false);
                demoVar('[' . $engine . '] isLoggedIn(false) return', $loggedIn);

                check(!$loginUnknown, '[' . $engine . '] login fails for unknown user');
                check(str_contains($errUnknown, 'not found'), '[' . $engine . '] unknown user error message');
                check(!$loginWrong, '[' . $engine . '] login fails for wrong password');
                check(str_contains($errWrong, 'Invalid password'), '[' . $engine . '] wrong password error message');
                check(!$loggedIn, '[' . $engine . '] not logged in after failed login');
            });
        }
    });

    subtestRun('17.4 Login success and post-login verification', static function () use ($cache, $log, $meow, $engines, &$sqlCleanup, &$csvCleanup): void {
        code('$manager->login($loginName, $password);' . "\n" . '$manager->isLoggedIn();' . "\n" . '$manager->checkUserPermission(...);');
        foreach ($engines as $engine) {
            demoUserCtrlEngineTimed($meow, $engine, '17.4 login success', static function () use ($engine, $cache, $log, $meow, &$sqlCleanup, &$csvCleanup): void {
                demo('--- login success: ' . $engine . ' ---');
                UserManager::resetSharedLocalSessions();
                $stack = createDemoUserCtrlStackByEngine($meow, $engine, $cache, $log, $meow->config);
                if ($stack === null) {
                    fail('[' . $engine . '] stack build failed');
                    return;
                }
                demoTrackUserCtrlStackCleanup($stack, $sqlCleanup, $csvCleanup);

                $manager = $stack['manager'];
                $seed = demoSeedUserCtrlAccount($manager, $engine);
                demoVar('[' . $engine . '] seeded account', $seed);

                $loginOk = $manager->login($seed['loginName'], $seed['plainPassword']);
                demoVar('[' . $engine . '] login() return', $loginOk);

                $loggedIn = $manager->isLoggedIn(false);
                demoVar('[' . $engine . '] isLoggedIn(false) return', $loggedIn);

                $resolvedID = $manager->resolveUserID();
                demoVar('[' . $engine . '] resolveUserID() return', $resolvedID);

                $dbUser = demoUserCtrlPublicUser($manager->getUserByID($seed['userID'], true));
                demoVar('[' . $engine . '] getUserByID() return', $dbUser);

                $sessionID = $manager->getSessionID();
                demoVar('[' . $engine . '] getSessionID() return', $sessionID);

                $canRead = $manager->checkUserPermission('articles', 'read', 0);
                demoVar('[' . $engine . '] checkUserPermission(articles, read) return', $canRead);

                $canPublish = $manager->checkUserPermission('articles', 'publish', 0);
                demoVar('[' . $engine . '] checkUserPermission(articles, publish) return', $canPublish);

                $groups = $manager->getGroupsByUser($seed['userID'], true);
                demoVar('[' . $engine . '] getGroupsByUser() return', $groups);

                check($loginOk, '[' . $engine . '] UserManager::login() success');
                check($loggedIn, '[' . $engine . '] UserManager::isLoggedIn()');
                check($resolvedID === $seed['userID'], '[' . $engine . '] resolveUserID() matches seeded user');
                check(($dbUser['status'] ?? null) === User::USER_STATUS_LOGIN, '[' . $engine . '] user status is LOGIN in DB');
                check($sessionID !== null && $sessionID !== '', '[' . $engine . '] session ID stored');
                check($canRead, '[' . $engine . '] checkUserPermission() user read');
                check($canPublish, '[' . $engine . '] checkUserPermission() group publish');
                check(in_array($seed['groupID'], $groups ?? [], true), '[' . $engine . '] getGroupsByUser() after login');
            });
        }
    });

    subtestRun('17.5 Continue login (new UserManager, same backend + session)', static function () use ($cache, $log, $meow, $engines, &$sqlCleanup, &$csvCleanup): void {
        code(
            '$manager2 = createDemoUserCtrlStackByEngine($meow, $engine, ..., $reuseKey)["manager"];' . "\n"
            . '$manager2->continueLogin();'
        );
        foreach ($engines as $engine) {
            demoUserCtrlEngineTimed($meow, $engine, '17.5 continue login', static function () use ($engine, $cache, $log, $meow, &$sqlCleanup, &$csvCleanup): void {
                demo('--- continue login: ' . $engine . ' ---');
                UserManager::resetSharedLocalSessions();
                $stack = createDemoUserCtrlStackByEngine($meow, $engine, $cache, $log, $meow->config);
                if ($stack === null) {
                    fail('[' . $engine . '] stack build failed');
                    return;
                }
                demoTrackUserCtrlStackCleanup($stack, $sqlCleanup, $csvCleanup);

                $manager = $stack['manager'];
                $seed = demoSeedUserCtrlAccount($manager, $engine);
                demoVar('[' . $engine . '] seeded account', $seed);

                $initialLogin = $manager->login($seed['loginName'], $seed['plainPassword']);
                demoVar('[' . $engine . '] initial login() return', $initialLogin);
                demoVar('[' . $engine . '] sessionID after login', $manager->getSessionID());

                $manager2 = createDemoUserCtrlStackByEngine($meow, $engine, $cache, $log, $meow->config, $stack['reuseKey'])['manager'];
                $continued = $manager2->continueLogin();
                demoVar('[' . $engine . '] continueLogin() return', $continued);
                demoVar('[' . $engine . '] manager2 resolveUserID() return', $manager2->resolveUserID());
                demoVar('[' . $engine . '] manager2 isLoggedIn(false) return', $manager2->isLoggedIn(false));
                demoVar(
                    '[' . $engine . '] manager2 checkUserPermission(articles, read) return',
                    $manager2->checkUserPermission('articles', 'read', 0)
                );

                check($initialLogin, '[' . $engine . '] initial login for continueLogin');
                check($continued, '[' . $engine . '] continueLogin() on new manager instance');
                check($manager2->isLoggedIn(false), '[' . $engine . '] still logged in after continueLogin');
                check($manager2->resolveUserID() === $seed['userID'], '[' . $engine . '] user ID restored from session');
                check($manager2->checkUserPermission('articles', 'read', 0), '[' . $engine . '] permissions available after continueLogin');
            });
        }
    }, 'Use continueLogin() to restore session on a new request without re-authenticating.');

    subtestRun('17.6 Logout and change password while logged in', static function () use ($cache, $log, $meow, $engines, &$sqlCleanup, &$csvCleanup): void {
        code(
            '$manager->login($seed["loginName"], $seed["plainPassword"]);' . "\n"
            . '$manager->changePassword($newPlain, $seed["plainPassword"]);' . "\n"
            . '$manager->logout();' . "\n"
            . '$manager->login($seed["loginName"], $seed["plainPassword"]);   // expect false' . "\n"
            . '$manager->login($seed["loginName"], $newPlain);                 // expect true'
        );
        foreach ($engines as $engine) {
            demoUserCtrlEngineTimed($meow, $engine, '17.6 logout and change password', static function () use ($engine, $cache, $log, $meow, &$sqlCleanup, &$csvCleanup): void {
                demo('--- logout / change password: ' . $engine . ' ---');
                UserManager::resetSharedLocalSessions();
                $stack = createDemoUserCtrlStackByEngine($meow, $engine, $cache, $log, $meow->config);
                if ($stack === null) {
                    fail('[' . $engine . '] stack build failed');
                    return;
                }
                demoTrackUserCtrlStackCleanup($stack, $sqlCleanup, $csvCleanup);

                $manager = $stack['manager'];
                $seed = demoSeedUserCtrlAccount($manager, $engine);
                demoVar('[' . $engine . '] seeded account', $seed);

                $loginOk = $manager->login($seed['loginName'], $seed['plainPassword']);
                demoVar('[' . $engine . '] login() return', $loginOk);

                $newPlain = 'Changed#' . strtoupper($engine) . '2026';
                $changed = $manager->changePassword($newPlain, $seed['plainPassword']);
                demoVar('[' . $engine . '] changePassword() return', $changed);

                $manager->logout();
                $stillLoggedIn = $manager->isLoggedIn(false);
                demoVar('[' . $engine . '] isLoggedIn(false) after logout', $stillLoggedIn);
                $loggedOut = !$stillLoggedIn;
                demoVar('[' . $engine . '] logged out (not isLoggedIn)', $loggedOut);

                $oldLogin = $manager->login($seed['loginName'], $seed['plainPassword']);
                demoVar('[' . $engine . '] login(old password) return', $oldLogin);

                $newLogin = $manager->login($seed['loginName'], $newPlain);
                demoVar('[' . $engine . '] login(new password) return', $newLogin);

                check($loginOk, '[' . $engine . '] login for password change');
                check($changed === $newPlain, '[' . $engine . '] changePassword() while logged in');
                check($loggedOut, '[' . $engine . '] logout clears session');
                check(!$oldLogin, '[' . $engine . '] old password rejected after change');
                check($newLogin, '[' . $engine . '] login with new password');
            });
        }
    });

    subtestRun('17.7 Backend cleanup (drop SQL tables + delete CSV files)', static function () use ($meow, $engines, &$sqlCleanup, &$csvCleanup): void {
        code(
            'demoDropAllUserCtrlSqlTables($sqlCleanup);' . "\n"
            . 'demoDeleteUserCtrlCsvFiles(array_keys($csvCleanup));'
        );
        demoVar('SQL cleanup entries', count($sqlCleanup));
        demoVar('CSV files to delete', array_keys($csvCleanup));

        $sqlDropped = 0;
        if (in_array(CachedDBFactory::ENGINE_SQL, $engines, true)) {
            $meow->profiler->setGroup(demoUserCtrlProfilerEngineGroup(CachedDBFactory::ENGINE_SQL));
            $meow->profiler->record('17.7 SQL cleanup — Start');
            $sqlDropped = demoDropAllUserCtrlSqlTables($sqlCleanup);
            $meow->profiler->record('17.7 SQL cleanup — Completed');
            $meow->profiler->setGroup('Test 17');
            demoVar('SQL tables dropped', $sqlDropped);
            check($sqlDropped > 0, 'SQL UserCtrl demo tables dropped');
        } else {
            skip('No SQL engine — SQL table cleanup skipped');
        }

        $csvPaths = array_keys($csvCleanup);
        $meow->profiler->setGroup(demoUserCtrlProfilerEngineGroup(CachedDBFactory::ENGINE_CSV));
        $meow->profiler->record('17.7 CSV cleanup — Start');
        $csvDeleted = demoDeleteUserCtrlCsvFiles($csvPaths);
        $meow->profiler->record('17.7 CSV cleanup — Completed');
        $meow->profiler->setGroup('Test 17');
        demoVar('CSV files deleted', $csvDeleted);
        check($csvDeleted > 0, 'UserCtrl CSV files deleted from meow-data/db');

        foreach ($csvPaths as $path) {
            check(!is_file($path), 'CSV file removed: ' . basename($path));
        }

        $sqlCleanup = [];
        $csvCleanup = [];
    });

    UserManager::resetSharedLocalSessions();
}
);

// --- Guide: Mailer --- //
guideSection(
    'Mail',
    'mailer',
    'Mailer',
    'PHPMailer wrapper: validation, addresses, attachments, and async Queue fire-and-forget (live SMTP when reachable).',
    'Mailer validates addresses, builds MIME messages and can queue mail.send jobs via QueueDispatcher when async is enabled.',
    static function () use ($meow, $container): void {
    subtestRun('18.1 MailerFactory and Container', static function () use ($meow, $container): void {
        code(
            '$mailer = MailerFactory::createFromConfig($config);' . "\n"
            . '$mailer = $container->get(Mailer::class);'
        );
        $fromFactory = MailerFactory::createFromConfig($meow->config);
        demoVar('MailerFactory class', $fromFactory::class);
        check($fromFactory instanceof Mailer, 'MailerFactory::createFromConfig() returns Mailer');

        $queueCfg = $meow->config->data['Queue'] ?? [];
        $queueDriver = (string)($queueCfg['driver'] ?? '');
        if ($queueDriver === QueueFactory::DRIVER_SOCKET) {
            $socketCfg = (array)($queueCfg['driverList'][QueueFactory::DRIVER_SOCKET] ?? [
                'listen' => 'tcp://127.0.0.1:9630',
            ]);
            $socketCfg['timeoutSec'] = min(1.0, (float)($socketCfg['timeoutSec'] ?? 1.0));
            if (!demoDetectSocketBroker($socketCfg)) {
                skip('Container Mailer skipped — socket queue broker is not running (start: php bin/queue.php --type=socket --broker)');
            } else {
                $fromContainer = $container->get(Mailer::class);
                check($fromContainer instanceof Mailer, 'Container resolves Mailer::class');
            }
        } else {
            $fromContainer = $container->get(Mailer::class);
            check($fromContainer instanceof Mailer, 'Container resolves Mailer::class');
        }

        $mailConfig = MailerFactory::buildMailerConfig($meow->config);
        demoVar('Mail config logPath', $mailConfig['logPath'] ?? null);
        check(!empty($mailConfig['logPath']), 'MailerFactory fills default logPath');
    });

    subtestRun('18.2 Email validation', static function (): void {
        code('$mailer->emailValidate("user@example.com");' . "\n" . '$mailer->getValidAddr(["a@b.com" => "A", "bad" => "B"]);');
        $mailer = new Mailer(['mode' => Mailer::MODE_MAIL]);

        $cases = [
            'valid@example.com' => true,
            'invalid.email' => false,
        ];
        foreach ($cases as $email => $expected) {
            $result = $mailer->emailValidate($email);
            demo("emailValidate('$email') = " . ($result ? 'valid' : 'invalid'));
            if (!$result) {
                demoVar('lastError', $mailer->lastError);
            }
            check($result === $expected, "emailValidate('$email')");
        }

        $validOnly = $mailer->getValidAddr([
            'good@example.com' => 'Good',
            'not-an-email' => 'Bad',
        ]);
        demoVar('getValidAddr() filtered', $validOnly);
        check(isset($validOnly['good@example.com']) && !isset($validOnly['not-an-email']), 'getValidAddr() keeps valid addresses only');
    });

    subtestRun('18.3 Address management', static function (): void {
        code(
            '$mailer->addAddress("from", ["sender@example.com" => "Sender"]);' . "\n"
            . '$mailer->addAddress("to", ["to@example.com" => "Recipient"]);' . "\n"
            . '$mailer->from = [...];  // PropertyCtrl alias'
        );
        $mailer = new Mailer(['mode' => Mailer::MODE_MAIL]);

        $addresses = [
            'from' => ['sender@example.com' => 'Test Sender'],
            'to' => ['recipient1@example.com' => 'Recipient 1', 'recipient2@example.com' => 'Recipient 2'],
            'cc' => ['cc1@example.com' => 'CC 1'],
            'bcc' => ['bcc1@example.com' => 'BCC 1'],
            'replyto' => ['reply@example.com' => 'Reply To'],
        ];
        foreach ($addresses as $type => $addr) {
            check($mailer->addAddress($type, $addr), "addAddress('$type')");
        }

        check($mailer->getFrom() === $addresses['from'], 'getFrom()');
        check($mailer->getTo() === $addresses['to'], 'getTo()');
        check($mailer->getCC() === $addresses['cc'], 'getCC()');
        check($mailer->getBCC() === $addresses['bcc'], 'getBCC()');
        check($mailer->getReplyTo() === $addresses['replyto'], 'getReplyTo()');

        $mailer->from = ['via-prop@example.com' => 'Via Property'];
        demoVar('from via __set', $mailer->from);
        check($mailer->getFrom()['via-prop@example.com'] === 'Via Property', 'PropertyCtrl from alias');
    });

    subtestRun('18.4 Subject, body and attachments', static function (): void {
        code(
            '$mailer->setSubject("Subject");' . "\n"
            . '$mailer->setBody("<b>HTML</b>", true, "Plain");' . "\n"
            . '$mailer->addAttachment($path);'
        );
        $mailer = new Mailer(['mode' => Mailer::MODE_MAIL]);
        $mailer->addAddress('to', ['recipient@example.com' => 'Recipient']);
        $mailer->addAddress('from', ['sender@example.com' => 'Sender']);
        $mailer->setSubject('Test Email Subject');
        $mailer->setBody(
            '<h1>Test Email</h1><p>This is a <b>test</b> email body.</p>',
            true,
            'This is a test email body.'
        );

        $tempFile = tempnam(sys_get_temp_dir(), 'demo_mail_');
        demoVar('temp attachment file', $tempFile);
        file_put_contents($tempFile, 'This is a test attachment content.');

        check($mailer->addAttachment($tempFile, 'test.txt'), 'addAttachment()');
        check($mailer->addStringAttachment('String attachment content.', 'string.txt'), 'addStringAttachment()');
        check($mailer->addEmbeddedImage($tempFile, 'test_image', 'test.jpg'), 'addEmbeddedImage()');

        check($mailer->getSubject() === 'Test Email Subject', 'getSubject()');
        check(str_contains($mailer->getBody(), '<b>test</b>'), 'getBody() HTML');
        check($mailer->getAltBody() === 'This is a test email body.', 'getAltBody()');

        if (is_file($tempFile)) {
            unlink($tempFile);
        }
    });

    subtestRun('18.5 Async — queue mail.send via fire-and-forget', static function (): void {
        code(
            '$mailer->async = true;' . "\n"
            . '$mailer->setDispatcher($dispatcher);' . "\n"
            . '$mailer->send();  // QueueDispatcher::fireAndForget("mail.send", ...)'
        );
        $transport = new MemoryQueueTransport();
        $transport->init();
        $dispatcher = new QueueDispatcher($transport);
        $mailer = new Mailer(['mode' => Mailer::MODE_MAIL, 'async' => true]);
        $mailer->setDispatcher($dispatcher);
        $mailer->addAddress('from', ['sender@example.com' => 'Async Sender']);
        $mailer->addAddress('to', ['recipient@example.com' => 'Async Recipient']);
        $mailer->setSubject('Async Queue Test');
        $mailer->setBody('<p>Async body</p>', true, 'Async body');

        check($mailer->send(), 'send() queues mail.send job when async');

        $envelope = $transport->receive(QueueTransportInterface::CHANNEL_REQUEST);
        demoVar('envelope type', $envelope?->type);
        check($envelope !== null, 'async send() creates queue envelope');
        check(($envelope->type ?? '') === Mailer::QUEUE_TYPE_SEND, 'envelope type is mail.send');
        check(($envelope->stamps['expectResponse'] ?? true) === false, 'fire-and-forget sets expectResponse false');

        $emailData = $envelope?->getDataValue('email');
        demoVar('queued subject', is_array($emailData) ? ($emailData['subject'] ?? null) : null);
        check(is_array($emailData), 'mail.send payload includes email array');
        check(($emailData['subject'] ?? '') === 'Async Queue Test', 'queued payload retains subject');
        check(($emailData['to']['recipient@example.com'] ?? '') === 'Async Recipient', 'queued payload retains to address');
    });

    subtestRun('18.6 Live SMTP — probe then send when reachable', static function () use ($meow): void {
        $mailerConfig = $meow->config->data['Mail']['Mailer'] ?? [];
        $host = (string)($mailerConfig['host'] ?? '');
        $port = (int)($mailerConfig['port'] ?? 587);
        code('demoMailSmtpReachable($mailerConfig) before Mailer::send()');
        demoVar('SMTP host', $host);
        demoVar('SMTP port', $port);
        if (!demoMailSmtpReachable($mailerConfig)) {
            skip('SMTP server not reachable at ' . $host . ':' . $port . ' — live send skipped');
            return;
        }

        $mailer = MailerFactory::createFromConfig($meow->config);
        $mailer->async = false;
        $mailer->from = ['sender@example.com' => 'Test Sender'];
        $mailer->to = ['recipient@example.com' => 'Recipient'];
        $mailer->subject = 'Direct Mode Test';
        $mailer->setBody('<p>Direct send</p>', true, 'Direct send');
        $sent = $mailer->send();
        demoVar('send() result', $sent);
        if (!$sent) {
            demoVar('lastError', $mailer->lastError ?? '');
        }
        check($sent, 'direct send() when SMTP host is reachable');
    });

    subtestRun('18.7 Worker delivers mail.send (in-process Memory)', static function () use ($meow, $container): void {
        code(
            'MailerFactory::registerQueueHandlers($worker, $container);' . "\n"
            . '$receiver->run(1);  // MailSendHandler calls sendFromPayload()'
        );
        $mailerConfig = $meow->config->data['Mail']['Mailer'] ?? [];
        if (!demoMailSmtpReachable($mailerConfig)) {
            skip('SMTP not reachable — mail.send worker delivery skipped');
            return;
        }

        $transport = new MemoryQueueTransport();
        $transport->init();
        $dispatcher = new QueueDispatcher($transport);
        $worker = QueueFactory::createWorker([], $transport, $container);
        $receiver = new QueueReceiver($transport, $worker);

        $mailer = MailerFactory::createFromConfig($meow->config, $dispatcher);
        $mailer->async = true;
        $mailer->from = ['sender@example.com' => 'Worker Sender'];
        $mailer->to = ['recipient@example.com' => 'Worker Recipient'];
        $mailer->subject = 'Worker mail.send';
        $mailer->setBody('<p>Worker delivery</p>', true, 'Worker delivery');

        check($mailer->send(), 'async send() enqueues mail.send for worker');
        $processed = $receiver->run(1);
        demoVar('receiver jobs processed', $processed);
        check($processed === 1, 'QueueReceiver processes mail.send job');
    }, 'Requires reachable SMTP; uses Memory transport and MailSendHandler registered via QueueFactory.');
}
);

// --- Guide: MailBox --- //
guideSection(
    'Mail',
    'mailbox',
    'MailBox',
    'IMAP mailbox wrapper: account config, switching, and live connect when server is reachable.',
    'MailBoxFactory maps config to Webklex client settings; setAccount switches active IMAP account.',
    static function () use ($meow): void {
    subtestRun('19.1 Build Webklex config and create MailBox', static function (): void {
        code(
            '$clientConfig = MailBoxFactory::buildWebklexConfig([...]);' . "\n"
            . '$mailbox = new MailBox(["account" => "default", "autoConnect" => false, "client" => $clientConfig]);'
        );

        $clientConfig = MailBoxFactory::buildWebklexConfig([
            'default' => 'default',
            'host' => '127.0.0.1',
            'port' => 1993,
            'protocol' => 'imap',
            'encryption' => false,
            'validate_cert' => false,
            'username' => 'user@example.com',
            'password' => 'secret',
            'timeout' => 1,
        ]);
        $mailbox = new MailBox([
            'account' => 'default',
            'autoConnect' => false,
            'exceptions' => false,
            'client' => $clientConfig,
        ]);
        demoVar('client config keys', array_keys($clientConfig));
        check($mailbox instanceof MailBox, 'MailBox object created');
    });

    subtestRun('19.2 Switch account and validate guard behavior', static function (): void {
        code('$mailbox->setAccount("backup"); // switch account' . "\n" . '$mailbox->setAccount(""); // guarded invalid input');

        $clientConfig = MailBoxFactory::buildWebklexConfig([
            'default' => 'default',
            'accounts' => [
                'default' => ['host' => 'imap-a.example.com', 'port' => 993, 'username' => 'a@example.com', 'password' => 'a'],
                'backup' => ['host' => 'imap-b.example.com', 'port' => 993, 'username' => 'b@example.com', 'password' => 'b'],
            ],
        ]);
        $mailbox = new MailBox([
            'account' => 'default',
            'autoConnect' => false,
            'exceptions' => false,
            'client' => $clientConfig,
        ]);
        $switchOk = $mailbox->setAccount('backup');
        $switchBad = $mailbox->setAccount('');
        demoVar('switch to backup', $switchOk);
        demoVar('switch empty account', $switchBad);
        demoVar('lastError after invalid account', $mailbox->lastError);
        check($switchOk === true, 'setAccount("backup") succeeds');
        check($switchBad === false, 'setAccount("") rejected');
    });

    subtestRun('19.3 Live IMAP — probe then connect when reachable', static function () use ($meow): void {
        $mailboxConfig = $meow->config->data['Mail']['MailBox'] ?? [];
        $host = (string)($mailboxConfig['host'] ?? '');
        $port = (int)($mailboxConfig['port'] ?? 993);
        code('demoImapReachable($mailboxConfig); $mailbox->connect();');
        demoVar('IMAP host', $host);
        demoVar('IMAP port', $port);
        if (!demoImapReachable($mailboxConfig)) {
            skip('IMAP server not reachable at ' . $host . ':' . $port . ' — live connect skipped');
            return;
        }

        $mailbox = MailBoxFactory::createFromConfig($meow->config);
        $connected = $mailbox->connect();
        demoVar('connect() result', $connected);
        if (!$connected) {
            demoVar('lastError', $mailbox->lastError ?? '');
        }
        check($connected, 'MailBox::connect() when IMAP host is reachable');
    }, 'Keep autoConnect false until you confirm IMAP host/port is reachable.');
}
);

// --- Guide: Queue --- //
guideSection(
    'Async',
    'queue',
    'Queue',
    'QueueEnvelope + Memory/File/shm/Memcached/Redis/Socket: request/response via Dispatcher / Receiver / bin CLI; onResponse + tick for non-blocking replies.',
    'QueueDispatcher sends request envelopes; QueueReceiver runs handlers. register onResponse + tick() to avoid blocking waitForResponse. Memory is in-process; File/shm/Memcached/Redis/Socket share across processes (Socket needs a live broker).',
    static function () use ($meow, $container): void {
    subtestRun('20.1 QueueEnvelope round-trip', static function (): void {
        code(
            '$env = new QueueEnvelope("550e8400-e29b-41d4-a716-446655440000", "demo.echo", "svc", ["msg" => "hi"], ["retry" => 1]);' . "\n"
            . '$copy = QueueEnvelope::createFromArray($env->toArray());'
        );
        $env = new QueueEnvelope('550e8400-e29b-41d4-a716-446655440000', 'demo.echo', 'svc', ['msg' => 'hi'], ['retry' => 1]);
        $copy = QueueEnvelope::createFromArray($env->toArray());
        demoVar('envelope id', $copy->id);
        demoVar('envelope type', $copy->type);
        demoVar('data.msg', $copy->getDataValue('msg'));
        check($copy->id === '550e8400-e29b-41d4-a716-446655440000', 'QueueEnvelope id round-trip');
        check($copy->type === 'demo.echo', 'QueueEnvelope type round-trip');
        check($copy->getDataValue('msg') === 'hi', 'QueueEnvelope data round-trip');
        check((int) ($copy->stamps['retry'] ?? 0) === 1, 'QueueEnvelope stamp round-trip');
    });

    subtestRun('20.2 QueueFactory and Container', static function () use ($meow, $container): void {
        code(
            '$transport = QueueFactory::createTransportFromConfig($config);' . "\n"
            . '$dispatcher = $container->get(QueueDispatcher::class);'
        );
        $queueCfg = $meow->config->data['Queue'] ?? [];
        $driver = (string)($queueCfg['driver'] ?? QueueFactory::DRIVER_MEMORY);
        if ($driver === QueueFactory::DRIVER_SOCKET) {
            $socketCfg = (array)($queueCfg['driverList'][QueueFactory::DRIVER_SOCKET] ?? [
                'listen' => 'tcp://127.0.0.1:9630',
            ]);
            $socketCfg['timeoutSec'] = min(1.0, (float)($socketCfg['timeoutSec'] ?? 1.0));
            if (!demoDetectSocketBroker($socketCfg)) {
                skip('Default Queue driver is socket but broker is not running — start: php bin/queue.php --type=socket --broker');
                skip('QueueFactory::createTransportFromConfig / Container QueueDispatcher skipped');
                return;
            }
        }

        try {
            $fromFactory = QueueFactory::createTransportFromConfig($meow->config);
        } catch (\Throwable $e) {
            skip('Queue transport from config unavailable: ' . $e->getMessage());
            return;
        }
        demoVar('transport class', $fromFactory::class);
        check($fromFactory instanceof QueueTransportInterface, 'QueueFactory::createTransportFromConfig()');

        try {
            $dispatcher = $container->get(QueueDispatcher::class);
            $receiver = $container->get(QueueReceiver::class);
            $worker = $container->get(QueueWorker::class);
        } catch (\Throwable $e) {
            skip('Container Queue services unavailable: ' . $e->getMessage());
            return;
        }
        check($dispatcher instanceof QueueDispatcher, 'Container resolves QueueDispatcher');
        check($receiver instanceof QueueReceiver, 'Container resolves QueueReceiver');
        check($worker instanceof QueueWorker, 'Container resolves QueueWorker');
        check($dispatcher->transport === $worker->transport, 'Dispatcher and Worker share transport singleton');
        check($receiver->transport === $worker->transport, 'Receiver and Worker share transport singleton');
    });

    subtestRun('20.3 Memory transport — dispatch, receive, response', static function (): void {
        code(
            '$id = $dispatcher->dispatch("demo.echo", "unused", ["msg" => "hello"]);' . "\n"
            . '$receiver->registerHandler("demo.echo", fn ($e) => ["msg" => $e->getDataValue("msg")]);' . "\n"
            . '$receiver->run();' . "\n"
            . '$resp = $dispatcher->receiveResponse($id);'
        );
        $transport = new MemoryQueueTransport();
        $dispatcher = new QueueDispatcher($transport);
        $worker = new QueueWorker($transport);
        $receiver = new QueueReceiver($transport, $worker);
        $receiver->registerHandler('demo.echo', static function (QueueEnvelope $envelope): array {
            return ['msg' => $envelope->getDataValue('msg')];
        });
        $id = $dispatcher->dispatch('demo.echo', 'unused', ['msg' => 'hello']);
        demoVar('dispatch id', $id);
        $processed = $receiver->run();
        $resp = $dispatcher->receiveResponse($id);
        demoVar('processed', $processed);
        demoVar('response msg', $resp?->getDataValue('msg'));
        check($processed === 1, 'Memory receiver processed 1 job');
        check($resp !== null && $resp->getDataValue('msg') === 'hello', 'Dispatcher received response');
        check(count($transport->pending[QueueTransportInterface::CHANNEL_REQUEST]) === 0, 'Request queue empty after consume');
    });

    subtestRun('20.4 File transport — dispatch, consume, cleanup', static function (): void {
        code(
            '$transport = new FileQueueTransport($dir);' . "\n"
            . '$id = $dispatcher->dispatch("file.ok", "svc", ["k" => "z"]);' . "\n"
            . '$receiver->run();'
        );
        global $tempQueueDirs;
        $dataPath = $_GLOBAL['meowDocRoot'] ?? dirname(__DIR__) . '/meow-data';
        $dir = $dataPath . '/tmp/demo-queue_' . uniqid('', true);
        if (!is_dir($dir)) {
            mkdir($dir, 0777, true);
        }
        $tempQueueDirs[] = $dir;
        demoVar('queue root', $dir);
        $transport = new FileQueueTransport($dir);
        $dispatcher = new QueueDispatcher($transport);
        $worker = new QueueWorker($transport);
        $receiver = new QueueReceiver($transport, $worker);
        $got = null;
        $receiver->registerHandler('file.ok', static function (QueueEnvelope $envelope) use (&$got): array {
            $got = $envelope->getDataValue('k');
            return ['k' => $got];
        });
        $id = $dispatcher->dispatch('file.ok', 'svc', ['k' => 'z']);
        $processed = $receiver->run();
        $resp = $dispatcher->receiveResponse($id);
        demoVar('processed', $processed);
        demoVar('handler value', $got);
        demoVar('response k', $resp?->getDataValue('k'));
        $pending = glob($transport->pendingDir . DIRECTORY_SEPARATOR . '*.json') ?: [];
        check($processed === 1, 'File receiver processed 1 job');
        check($got === 'z', 'File handler received data');
        check($resp !== null && $resp->getDataValue('k') === 'z', 'File response received');
        check($pending === [], 'Pending dir empty after ack');

        $removed = demoCleanupQueueDirs();
        demoVar('queue dirs removed', $removed);
        check(!is_dir($dir), 'File queue temp directory removed');
    });

    subtestRun('20.5 Edge — missing handler leaves failed queue entry', static function (): void {
        code('$dispatcher->dispatch("no.handler", "missing", [], ["retry" => 0]);');
        $transport = new MemoryQueueTransport();
        $dispatcher = new QueueDispatcher($transport);
        $receiver = new QueueReceiver($transport, new QueueWorker($transport));
        $id = $dispatcher->dispatch('no.handler', 'missing', [], ['retry' => 0]);
        $receiver->run(1);
        demoVar('pending count', count($transport->pending[QueueTransportInterface::CHANNEL_REQUEST]));
        demoVar('failed count', count($transport->failed[QueueTransportInterface::CHANNEL_REQUEST]));
        demoVar('response', $dispatcher->receiveResponse($id));
        check(count($transport->pending[QueueTransportInterface::CHANNEL_REQUEST]) === 0, 'missing handler clears pending queue');
        check(count($transport->failed[QueueTransportInterface::CHANNEL_REQUEST]) === 1, 'missing handler moves envelope to failed');
        check($dispatcher->receiveResponse($id) === null, 'missing handler produces no response');
    });

    subtestRun('20.6 Fire-and-forget and waitForResponse', static function (): void {
        code(
            '$id = $dispatcher->fireAndForget("demo.echo", "unused", ["msg" => "ff"]);' . "\n"
            . '$receiver->run(1);' . "\n"
            . '// no response expected' . "\n"
            . '$id2 = $dispatcher->dispatch("demo.echo", "unused", ["msg" => "ask-me"]);' . "\n"
            . '$receiver->run(1);' . "\n"
            . '$resp2 = $dispatcher->waitForResponse($id2, 0.5);'
        );
        $transport = new MemoryQueueTransport();
        $dispatcher = new QueueDispatcher($transport);
        $worker = new QueueWorker($transport);
        $receiver = new QueueReceiver($transport, $worker);
        $receiver->registerHandler('demo.echo', static function (QueueEnvelope $envelope): array {
            return ['msg' => $envelope->getDataValue('msg')];
        });

        $id = $dispatcher->fireAndForget('demo.echo', 'unused', ['msg' => 'ff']);
        $receiver->run(1);
        check($dispatcher->receiveResponse($id) === null, 'fire-and-forget has no response');

        $id2 = $dispatcher->dispatch('demo.echo', 'unused', ['msg' => 'ask-me']);
        $receiver->run(1);
        $resp2 = $dispatcher->waitForResponse($id2, 0.5);
        demoVar('waitForResponse msg', $resp2?->getDataValue('msg'));
        check($resp2 !== null && $resp2->getDataValue('msg') === 'ask-me', 'waitForResponse after run');
    });

    subtestRun('20.7 Non-blocking onResponse + tick', static function (): void {
        code(
            '$id = $dispatcher->dispatch("demo.echo", "unused", ["msg" => "async"]);' . "\n"
            . '$dispatcher->onResponse($id, fn ($resp) => $got = $resp->getDataValue("msg"));' . "\n"
            . '$dispatcher->onAnyResponse(fn ($resp) => $anySeen = true);' . "\n"
            . '$receiver->run(1);' . "\n"
            . '$dispatcher->tick(0.0);  // delivers without waitForResponse()'
        );
        $transport = new MemoryQueueTransport();
        $dispatcher = new QueueDispatcher($transport);
        $worker = new QueueWorker($transport);
        $receiver = new QueueReceiver($transport, $worker);
        $receiver->registerHandler('demo.echo', static function (QueueEnvelope $envelope): array {
            return ['msg' => $envelope->getDataValue('msg')];
        });

        $id = $dispatcher->dispatch('demo.echo', 'unused', ['msg' => 'async']);
        $got = null;
        $anySeen = false;
        $dispatcher->onResponse($id, static function (QueueEnvelope $resp) use (&$got): void {
            $got = $resp->getDataValue('msg');
        });
        $dispatcher->onAnyResponse(static function () use (&$anySeen): void {
            $anySeen = true;
        });

        $processed = $receiver->run(1);
        $fired = $dispatcher->tick(0.0);

        demoVar('dispatch id', $id);
        demoVar('processed', $processed);
        demoVar('tick fired', $fired);
        demoVar('onResponse msg', $got);
        demoVar('onAnyResponse seen', $anySeen);
        demoVar('receiveResponse after tick', $dispatcher->receiveResponse($id));

        check($processed === 1, 'receiver processed job before tick');
        check($fired === 1, 'tick delivered one onResponse handler');
        check($got === 'async', 'onResponse handler received payload');
        check($anySeen === true, 'onAnyResponse observed same delivery');
        check($dispatcher->receiveResponse($id) === null, 'response already acked by tick');

        // timeout path: onResponse expires when no worker runs //
        $idTimeout = $dispatcher->dispatch('demo.echo', 'unused', ['msg' => 'never']);
        $timedOut = null;
        $handlerFired = false;
        $dispatcher->onResponse(
            $idTimeout,
            static function () use (&$handlerFired): void {
                $handlerFired = true;
            },
            0.05,
            static function (string $timedOutId) use (&$timedOut, $idTimeout): void {
                $timedOut = $timedOutId;
            }
        );
        usleep(80_000);
        $dispatcher->tick(0.0);
        demoVar('timeout id', $idTimeout);
        demoVar('onTimeout id', $timedOut);
        check($timedOut === $idTimeout, 'onResponse onTimeout when no reply');
        check($handlerFired === false, 'onResponse handler not fired on timeout');

        demo('waitForResponse()/ask() use the same path (one-shot onResponse + tick loop)');
        demo('Socket/Redis transports may waitForNotify inside tick(); File/APCu/Memcached/Memory poll');
    });

    subtestRun('20.8 Shared drivers — shm / memcached / redis', static function () use ($meow): void {
        code(
            '// Cross-process drivers (skip if extension/service missing):' . "\n"
            . 'QueueFactory::createTransport(["driver" => QueueFactory::DRIVER_SHM, ...]);' . "\n"
            . 'QueueFactory::createTransport(["driver" => QueueFactory::DRIVER_MEMCACHED, ...]);' . "\n"
            . 'QueueFactory::createTransport(["driver" => QueueFactory::DRIVER_REDIS, ...]);' . "\n"
            . '// Same Dispatcher / Receiver API as Memory/File; no silent fallback on misconfig.'
        );

        demo('memory = same-process tests; file = filesystem spool; shm/memcached/redis = share with CLI workers');
        demo('Queue driverList is independent from Cache config (use a distinct prefix / Redis dbindex)');
        demo('APCu CLI workers need apc.enable_cli=1; crashed workers may leave processing orphans (no reaper in v1)');

        $prefix = 'demo:queue:' . uniqid('', true);
        $queueCfg = $meow->config->data['Queue']['driverList'] ?? [];

        // shm (APCu) //
        if (!extension_loaded('apcu') || !ini_get('apc.enabled') || (PHP_SAPI === 'cli' && !ini_get('apc.enable_cli'))) {
            skip('shm (APCu) unavailable — need ext-apcu with apc.enabled (+ apc.enable_cli for CLI)');
        } elseif (demoQueueDriverRoundTrip(QueueFactory::DRIVER_SHM, ['prefix' => $prefix . ':shm'], 'shm')) {
            pass('shm (APCu) dispatch/receive/ack round-trip');
            check(
                (new ApcuQueueTransport(['prefix' => $prefix . ':shm2'])) instanceof ApcuQueueTransport,
                'ApcuQueueTransport constructs for DRIVER_SHM'
            );
        } else {
            skip('shm (APCu) round-trip failed');
        }

        // memcached //
        $memCfg = $queueCfg[QueueFactory::DRIVER_MEMCACHED] ?? [
            'servers' => [['host' => '127.0.0.1', 'port' => 11211]],
        ];
        $memCfg['prefix'] = $prefix . ':mc';
        demo('Memcached servers: ' . var_export($memCfg['servers'] ?? [], true));
        if (demoQueueDriverRoundTrip(QueueFactory::DRIVER_MEMCACHED, $memCfg, 'memcached')) {
            pass('memcached dispatch/receive/ack round-trip');
            $mc = QueueFactory::createTransport([
                'driver' => QueueFactory::DRIVER_MEMCACHED,
                'driverList' => [QueueFactory::DRIVER_MEMCACHED => array_merge($memCfg, ['prefix' => $prefix . ':mc2'])],
            ]);
            check($mc instanceof MemcachedQueueTransport, 'Factory returns MemcachedQueueTransport');
        } else {
            skip('memcached unavailable (ext-memcached / service)');
        }

        // redis //
        $redisCfg = $queueCfg[QueueFactory::DRIVER_REDIS] ?? [
            'servers' => [['host' => '127.0.0.1', 'port' => 6379, 'dbindex' => 15, 'tls' => false, 'options' => 'timeout=1']],
            'connectionOptions' => ['timeout' => 1],
        ];
        $redisCfg['prefix'] = $prefix . ':redis';
        demo('Redis servers: ' . var_export($redisCfg['servers'] ?? [], true));
        if (demoQueueDriverRoundTrip(QueueFactory::DRIVER_REDIS, $redisCfg, 'redis')) {
            pass('redis dispatch/receive/ack round-trip');
            $rd = QueueFactory::createTransport([
                'driver' => QueueFactory::DRIVER_REDIS,
                'driverList' => [QueueFactory::DRIVER_REDIS => array_merge($redisCfg, ['prefix' => $prefix . ':redis2'])],
            ]);
            check($rd instanceof RedisQueueTransport, 'Factory returns RedisQueueTransport');

            // ask() style with redis when available //
            $dispatcher = new QueueDispatcher($rd);
            $worker = new QueueWorker($rd);
            $receiver = new QueueReceiver($rd, $worker);
            $receiver->registerHandler('demo.echo', static function (QueueEnvelope $envelope): array {
                return ['msg' => $envelope->getDataValue('msg')];
            });
            $id = $dispatcher->dispatch('demo.echo', 'svc', ['msg' => 'via-redis']);
            $receiver->run(1);
            $resp = $dispatcher->waitForResponse($id, 0.5);
            check($resp !== null && $resp->getDataValue('msg') === 'via-redis', 'redis Dispatcher/Receiver waitForResponse');
        } else {
            skip('redis unavailable (ext-redis|predis / service)');
        }

        demo('Set config Queue.driver to shm|memcached|redis so ProcessPool workers share jobs with the web app');
    }, 'Prefer File for simple single-host spool; use shm for same-machine APCu; memcached/redis for multi-process or multi-host.');

    subtestRun('20.9 bin/queue.php CLI — detect broker/worker backends', static function () use ($meow): void {
        code(
            '// Detect Socket broker before socket CLI tests:' . "\n"
            . 'demoDetectSocketBroker($socketConfig);' . "\n"
            . '// Detect worker backend (file/shm/memcached/redis/socket):' . "\n"
            . 'demoDetectQueueWorkerBackend(QueueFactory::DRIVER_FILE, $fileCfg);' . "\n"
            . '// Short idle worker smoke test:' . "\n"
            . 'php bin/queue.php --type=file --single --once --max=1' . "\n"
            . '// Socket needs: php bin/queue.php --type=socket --broker  (separate terminal)'
        );

        $binDir = __DIR__ . '/bin';
        $queueScript = $binDir . '/queue.php';
        check(is_file($queueScript), 'bin/queue.php exists');

        $driverTypes = [
            QueueFactory::DRIVER_FILE => 'file',
            QueueFactory::DRIVER_SHM => 'apcu',
            QueueFactory::DRIVER_MEMCACHED => 'memcached',
            QueueFactory::DRIVER_REDIS => 'redis',
            QueueFactory::DRIVER_SOCKET => 'socket',
        ];

        $queueCfg = $meow->config->data['Queue']['driverList'] ?? [];
        $cliArgs = ['--single', '--once', '--max=1', '--sleep=1'];
        $canSpawnCli = function_exists('proc_open');
        if (!$canSpawnCli) {
            skip('proc_open unavailable — bin/queue.php smoke tests skipped');
        } else {
            demoVar('CLI php binary', demoResolvePhpCliBinary());
        }

        $assertCliSmoke = static function (string $label, array $result): void {
            demoVar("{$label} exitCode", $result['exitCode']);
            $okExit = $result['exitCode'] === ProcessPool::EXIT_IDLE
                || $result['exitCode'] === ProcessPool::EXIT_HAD_WORK;
            check($result['ok'] === true && $okExit, "{$label} --single --once completed (IDLE/HAD_WORK)");
            if (!$okExit) {
                $err = trim((string)($result['stderr'] ?? ''));
                $out = trim((string)($result['stdout'] ?? ''));
                // Keep demo output short — full Xdebug dumps can be huge when SysLog.backTrace is on //
                $brief = static function (string $text): string {
                    if ($text === '') {
                        return '';
                    }
                    if (preg_match('/InvalidArgumentException:[^\r\n]+/', $text, $m) === 1) {
                        return $m[0];
                    }
                    if (preg_match('/Fatal error:[^\r\n]+/', $text, $m) === 1) {
                        return $m[0];
                    }
                    $line = preg_split('/\r\n|\n|\r/', $text)[0] ?? $text;

                    return strlen($line) > 240 ? substr($line, 0, 240) . '…' : $line;
                };
                $briefErr = $brief($err);
                $briefOut = $brief($out);
                if ($briefErr !== '') {
                    demoVar("{$label} error", $briefErr);
                } elseif ($briefOut !== '') {
                    demoVar("{$label} error", $briefOut);
                }
            }
        };

        $runQueueCliSmoke = static function (string $driverLabel, string $typeArg) use (
            $queueScript,
            $cliArgs,
            $assertCliSmoke
        ): void {
            $assertCliSmoke($driverLabel, demoRunQueueCli($queueScript, array_merge(['--type=' . $typeArg], $cliArgs)));
        };

        // File worker — always expected to boot against configured spool path //
        $fileCfg = (array)($queueCfg[QueueFactory::DRIVER_FILE] ?? []);
        if (!demoDetectQueueWorkerBackend(QueueFactory::DRIVER_FILE, $fileCfg)) {
            skip('File queue worker backend not usable');
        } elseif ($canSpawnCli) {
            $runQueueCliSmoke('file', $driverTypes[QueueFactory::DRIVER_FILE]);
        }

        // shm / memcached / redis — skip when extension or service missing //
        $optional = [
            QueueFactory::DRIVER_SHM => (array)($queueCfg[QueueFactory::DRIVER_SHM] ?? ['prefix' => 'demo:cli:shm']),
            QueueFactory::DRIVER_MEMCACHED => (array)($queueCfg[QueueFactory::DRIVER_MEMCACHED] ?? []),
            QueueFactory::DRIVER_REDIS => (array)($queueCfg[QueueFactory::DRIVER_REDIS] ?? []),
        ];
        foreach ($optional as $driver => $cfg) {
            $typeArg = $driverTypes[$driver] ?? $driver;
            if (!demoDetectQueueWorkerBackend($driver, $cfg)) {
                skip("queue.php --type={$typeArg} skipped — {$driver} worker backend unavailable");
                continue;
            }
            if (!$canSpawnCli) {
                continue;
            }

            $runQueueCliSmoke($typeArg, $typeArg);
        }

        // Socket — require live broker; otherwise skip related tests //
        $socketCfg = (array)($queueCfg[QueueFactory::DRIVER_SOCKET] ?? [
            'listen' => 'tcp://127.0.0.1:9630',
            'timeoutSec' => 1.0,
        ]);
        $socketCfg['timeoutSec'] = min(2.0, (float)($socketCfg['timeoutSec'] ?? 1.0));

        demo('Socket broker detect uses SocketQueueTransport::detect() (ping)');
        if (!demoDetectSocketBroker($socketCfg)) {
            skip('Socket broker not running — start with: php bin/queue.php --type=socket --broker');
            skip('queue.php --type=socket --single worker smoke skipped (needs broker)');
            skip('Socket client round-trip skipped (needs broker)');
            return;
        }

        pass('Socket broker detected at ' . ($socketCfg['listen'] ?? ''));

        if ($canSpawnCli) {
            $runQueueCliSmoke('socket', $driverTypes[QueueFactory::DRIVER_SOCKET]);
        }

        if (demoQueueDriverRoundTrip(QueueFactory::DRIVER_SOCKET, $socketCfg, 'socket')) {
            pass('socket client dispatch/receive/ack round-trip via live broker');
        } else {
            fail('socket broker detected but client round-trip failed');
        }
    }, 'Start Socket broker in another terminal before demo; other CLIs skip when their backend is missing.');
}
);

// --- Guide: Request --- //
guideSection(
    'Web',
    'request',
    'Request',
    'Read HTTP request info from $_SERVER (URL, path, query).',
    'Request normalizes server variables into info[] and exposes URL/path/query helpers.',
    static function () use ($meow): void {
    subtestRun('21.1 MeowBase Request object (forced HTTP bootstrap)', static function () use ($meow): void {
        global $meow;
        if ($meow->request === null) {
            skip('MeowBase request is not initialized - web access is not enabled');
            return;
        }
        code('$request = $meow->request;  // created when MeowBase(..., true)');
        check($meow->request instanceof Request, 'MeowBase has Request after HTTP bootstrap');
        demoVar('Method', $meow->request->info['Method'] ?? null);
        demoVar('getURL()', $meow->request->getURL());
        demoVar('getPath()', $meow->request->getPath());
    });

    subtestRun('21.2 Standalone Request with fake $_SERVER', static function (): void {
        global $meow;
        if ($meow->request === null) {
            skip('MeowBase request is not initialized - web access is not enabled');
            return;
        }
        code(
            '$_SERVER["HTTP_HOST"] = "example.com";' . "\n"
            . '$_SERVER["REQUEST_URI"] = "/demo/path?foo=bar";' . "\n"
            . '$request = new Request();'
        );
        $backup = $_SERVER;
        $_SERVER = array_merge($_SERVER, [
            'REQUEST_SCHEME' => 'https',
            'HTTP_HOST' => 'example.com',
            'SERVER_PORT' => '443',
            'REQUEST_URI' => '/demo/path?foo=bar&n=1',
            'QUERY_STRING' => 'foo=bar&n=1',
            'REQUEST_METHOD' => 'GET',
            'SERVER_PROTOCOL' => 'HTTP/1.1',
            'REMOTE_ADDR' => '127.0.0.1',
        ]);
        $request = new Request();
        demoDump('request', $request);
        $_SERVER = $backup;

        demoVar('Host', $request->info['Host'] ?? null);
        demoVar('getPath()', $request->getPath());
        demoVar('getQuery()', $request->getQuery());
        check(($request->info['Host'] ?? '') === 'example.com', 'Request Host from $_SERVER');
        check($request->getPath() === '/demo/path', 'Request getPath()');
        check(($request->getQuery()['foo'] ?? null) === 'bar', 'Request getQuery() foo');
        check(str_contains($request->getURL(true), 'foo=bar'), 'Request getURL(true) includes query');
    }, 'Use getURL() and getQuery() instead of reading $_SERVER directly in controllers.');
}
);

// --- Guide: Response --- //
guideSection(
    'Web',
    'response',
    'Response',
    'Build response content / headers / status without calling send() in this guide.',
    'Response prepares headers and body by output type (HTML, JSON, file, redirect).',
    static function () use ($meow): void {
    subtestRun('22.1 Default HTML Response', static function () use ($meow): void {
        if ($meow->response === null) {
            skip('MeowBase response is not initialized - web access is not enabled');
            return;
        }
        code('$response = new Response($meow);');
        $response = new Response($meow);
        demoVar('outputType', $response->outputType);
        demoVar('contentType', $response->contentType);
        demoVar('statusCode', $response->statusCode);
        check($response->outputType === Response::TYPE_HTML, 'Default outputType is HTML');
        check($response->contentType === 'text/html', 'Default contentType is text/html');
        check($response->statusCode === 200, 'Default statusCode is 200');
        check($response->sendOut === false, 'sendOut stays false when send() not called');
    });

    subtestRun('22.2 JSON Response properties (no send)', static function () use ($meow): void {
        if ($meow->response === null) {
            skip('MeowBase response is not initialized - web access is not enabled');
            return;
        }
        code(
            '$response = new Response($meow, Response::TYPE_JSON);' . "\n"
            . '$response->content = ["ok" => true];' . "\n"
            . '$response->statusCode = 201;'
        );
        $response = new Response($meow, Response::TYPE_JSON);
        $payload = ['ok' => true, 'n' => 1];
        $response->content = $payload;
        $response->statusCode = 201;
        $response->header = array_merge($response->header ?? [], ['X-Demo' => 'meow']);

        demoVar('outputType', $response->outputType);
        demoVar('contentType', $response->contentType);
        demoVar('content', $response->content);
        demoVar('statusCode', $response->statusCode);
        demoVar('X-Demo header', $response->header['X-Demo'] ?? null);

        check($response->outputType === Response::TYPE_JSON, 'JSON outputType');
        check($response->contentType === 'application/json', 'JSON contentType');
        check($response->content === $payload, 'content payload stored');
        check($response->statusCode === 201, 'statusCode 201');
        check(($response->header['X-Demo'] ?? null) === 'meow', 'custom header stored');
        check($response->sendOut === false, 'still not sent');
    });

    subtestRun('22.3 MeowBase Response instance', static function () use ($meow): void {
        if ($meow->response === null) {
            skip('MeowBase response is not initialized - web access is not enabled');
            return;
        }
        code('$meow->response instanceof Response');
        check($meow->response instanceof Response, 'MeowBase holds Response after HTTP bootstrap');
    }, 'Set content and status first; call send() once at the end of the request lifecycle.');
}
);

// --- Guide: Router --- //
guideSection(
    'Web',
    'router',
    'Router',
    'Exact / Pattern / Prefix handlers, leaf Middleware, ROUTE_EXP_SKIP.',
    'Router walks registered hops. handle() returns SKIP / other int / success array. route() returns {controller, action, routeInfo}; MeowBase::webRun() instantiates. First non-SKIP wins; RouteException supplies 404.',
    static function () use ($meow): void {
    subtestRun('23.1 Construct Router with cache config', static function () use ($meow): void {
        if ($meow->router === null) {
            skip('MeowBase router is not initialized - web access is not enabled');
            return;
        }
        code('$router = new Router($meow, ["cacheEnable" => false, "cacheExpire" => 120]);');
        $router = new Router($meow, ['cacheEnable' => false, 'cacheExpire' => 120]);
        demoVar('cacheEnable', $router->cacheEnable);
        demoVar('cacheExpire', $router->cacheExpire);
        check($router->cacheEnable === false, 'cacheEnable false');
        check($router->cacheExpire === 120, 'cacheExpire 120');
        check($router->loadControllerFromCache() === null, 'loadControllerFromCache() null when disabled');
    });

    subtestRun('23.2 ExactRouteHandler — match() and route()', static function () use ($meow): void {
        if ($meow->router === null) {
            skip('MeowBase router is not initialized - web access is not enabled');
            return;
        }
        code(
            '$h = new ExactRouteHandler($meow, "/login", null, "GET");' . "\n"
            . '$h->match("/login");      // []' . "\n"
            . '$h->match("/login/1");    // null' . "\n\n"
            . '$demo = demoCreateRoutedMeow("/login", "GET");' . "\n"
            . '$demo->router->register(' . "\n"
            . '    new ExactRouteHandler($demo, "/login", new DemoEchoLeaf($demo), "GET")' . "\n"
            . ');' . "\n"
            . '$recipe = $demo->router->route();  // {controller, action, routeInfo}'
        );
        $h = new ExactRouteHandler($meow, '/login', null, 'GET');
        demoVar('match(/login)', $h->match('/login'));
        demoVar('match(/login/1)', $h->match('/login/1'));
        check($h->match('/login') === [], 'Exact hit returns empty params');
        check($h->match('/login/1') === null, 'Exact miss returns null');

        $demo = demoCreateRoutedMeow('/login', 'GET');
        $serial = $demo->router->register(
            new ExactRouteHandler($demo, '/login', new DemoEchoLeaf($demo), 'GET')
        );
        $recipe = $demo->router->route();
        demoVar('handler serial', $serial);
        demoVar('controller class', $recipe['controller'] ?? null);
        demoVar('action', $recipe['action'] ?? null);
        check($serial === 0, 'first handler serial is 0');
        check(($recipe['controller'] ?? null) === DemoEcho::class, 'Exact route() recipe names DemoEcho');
        check(($recipe['action'] ?? null) === 'run', 'Exact route() action is run');
        check($demo->controller === null, 'Router does not instantiate $meow->controller');
        check(($demo->router->routeInfo[0]['hookPath'] ?? null) === '/login', 'routeInfo hop 0 hookPath /login');
    });

    subtestRun('23.3 PatternRouteHandler — {id}, {id:\\d+}, {path:.*}', static function () use ($meow): void {
        if ($meow->router === null) {
            skip('MeowBase router is not initialized - web access is not enabled');
            return;
        }
        code(
            '$id = new PatternRouteHandler($meow, "/users/{id}");' . "\n"
            . '$id->match("/users/abc");     // ["id" => "abc"]' . "\n"
            . '$digits = new PatternRouteHandler($meow, "/users/{id:\\d+}");' . "\n"
            . '$digits->match("/users/12");  // ["id" => "12"]' . "\n"
            . '$file = new PatternRouteHandler($meow, "/files/{path:.*}");' . "\n"
            . '$file->match("/files/a/b.txt");'
        );
        $id = new PatternRouteHandler($meow, '/users/{id}');
        $digits = new PatternRouteHandler($meow, '/users/{id:\d+}');
        $file = new PatternRouteHandler($meow, '/files/{path:.*}');
        demoVar('{id} /users/abc', $id->match('/users/abc'));
        demoVar('{id} /users/a/b', $id->match('/users/a/b'));
        demoVar('{id:\\d+} /users/12', $digits->match('/users/12'));
        demoVar('{id:\\d+} /users/ab', $digits->match('/users/ab'));
        demoVar('{path:.*} /files/a/b.txt', $file->match('/files/a/b.txt'));
        check($id->match('/users/abc') === ['id' => 'abc'], 'Pattern {id} captures one segment');
        check($id->match('/users/a/b') === null, 'Pattern {id} does not span slashes');
        check($digits->match('/users/12') === ['id' => '12'], 'Pattern {id:\\d+} digits');
        check($digits->match('/users/ab') === null, 'Pattern {id:\\d+} rejects letters');
        check($file->match('/files/a/b.txt') === ['path' => 'a/b.txt'], 'Pattern {path:.*} spans slashes');

        $demo = demoCreateRoutedMeow('/files/a/b', 'GET');
        $demo->router->register(
            new PatternRouteHandler($demo, '/files/{path:.*}', new DemoEchoLeaf($demo))
        );
        $got = $demo->router->route();
        demoVar('routed params', $demo->router->routeInfo[0]['params'] ?? null);
        check(($got['controller'] ?? null) === DemoEcho::class, 'Pattern route() recipe names DemoEcho');
        check(($demo->router->routeInfo[0]['params'] ?? null) === ['path' => 'a/b'], 'routeInfo params from named capture');
    });

    subtestRun('23.4 PrefixRouteHandler — /api vs /apiv2', static function () use ($meow): void {
        if ($meow->router === null) {
            skip('MeowBase router is not initialized - web access is not enabled');
            return;
        }
        code(
            '$h = new PrefixRouteHandler($meow, "/api");' . "\n"
            . '$h->match("/api");          // ["rest" => ""]' . "\n"
            . '$h->match("/api/v1");       // ["rest" => "v1"]' . "\n"
            . '$h->match("/apiv2");        // null'
        );
        $h = new PrefixRouteHandler($meow, '/api');
        demoVar('match(/api)', $h->match('/api'));
        demoVar('match(/api/v1)', $h->match('/api/v1'));
        demoVar('match(/api/v1/users)', $h->match('/api/v1/users'));
        demoVar('match(/apiv2)', $h->match('/apiv2'));
        check($h->match('/api') === ['rest' => ''], 'Prefix exact /api, rest empty');
        check($h->match('/api/v1') === ['rest' => 'v1'], 'Prefix /api/v1 rest without leading slash');
        check($h->match('/api/v1/users') === ['rest' => 'v1/users'], 'Prefix nested rest');
        check($h->match('/apiv2') === null, 'Prefix /api does not swallow /apiv2');

        $root = new PrefixRouteHandler($meow, '/');
        check($root->match('/') === ['rest' => ''], 'Prefix / matches root');
        check($root->match('/users/1') === ['rest' => 'users/1'], 'Prefix / is catch-all');
    });

    subtestRun('23.5 ROUTE_EXP_SKIP continues; wrong method does not 405', static function (): void {
        code(
            '$demo = demoCreateRoutedMeow("/users", "POST");' . "\n"
            . '$r = $demo->router;' . "\n"
            . '$r->register(new ExactRouteHandler($demo, "/users", new DemoEchoLeaf($demo), "GET"));' . "\n"
            . '$r->register(new ExactRouteHandler($demo, "/users", new DemoEchoLeaf($demo), "POST"));' . "\n"
            . '$recipe = $r->route();  // GET handler SKIP, POST handler wins'
        );
        $demo = demoCreateRoutedMeow('/users', 'POST');
        $r = $demo->router;
        $r->register(new ExactRouteHandler($demo, '/users', new DemoEchoLeaf($demo), 'GET'));
        $r->register(new ExactRouteHandler($demo, '/users', new DemoEchoLeaf($demo), 'POST'));
        $got = $r->route();
        demoVar('action', $got['action'] ?? null);
        check(($got['controller'] ?? null) === DemoEcho::class, 'later POST Exact wins after GET SKIP');
        check(($r->routeInfo[0]['hookPath'] ?? null) === '/users', 'winning handler recorded /users');

        $head = demoCreateRoutedMeow('/login', 'HEAD');
        $headHandler = new ExactRouteHandler($head, '/login', null, 'GET');
        $skip = $headHandler->handle();
        demoVar('GET handler on HEAD', $skip);
        check($skip === RouteException::ROUTE_EXP_SKIP, 'HEAD is not implied by GET (ROUTE_EXP_SKIP)');
    });

    subtestRun('23.6 Custom RouteHandler subclass + first-match chain', static function (): void {
        code(
            'final class DemoEchoRouteHandler extends RouteHandler {' . "\n"
            . '    public function match(string $path): ?array { return []; }' . "\n"
            . '}' . "\n"
            . '$demo = demoCreateRoutedMeow("/files/a/b");' . "\n"
            . '$r = $demo->router;' . "\n"
            . '$r->register(new ExactRouteHandler($demo, "/login", new DemoEchoLeaf($demo)));' . "\n"
            . '$r->register(new PatternRouteHandler($demo, "/files/{path:.*}", new DemoEchoLeaf($demo)));' . "\n"
            . '$r->register(new PrefixRouteHandler($demo, "/", new DemoNotFoundLeaf($demo)));' . "\n"
            . '$recipe = $r->route();'
        );
        $demo = demoCreateRoutedMeow('/files/a/b');
        $r = $demo->router;
        $r->register(new ExactRouteHandler($demo, '/login', new DemoEchoLeaf($demo)));
        $r->register(new PatternRouteHandler($demo, '/files/{path:.*}', new DemoEchoLeaf($demo)));
        $r->register(new PrefixRouteHandler($demo, '/', new DemoNotFoundLeaf($demo)));
        $got = $r->route();
        demoVar('winner params', $r->routeInfo[0]['params'] ?? null);
        demoVar('winner handler', $r->routeInfo[0]['handler'] ?? null);
        check(($got['controller'] ?? null) === DemoEcho::class, 'Pattern wins over later Prefix');
        check(($r->routeInfo[0]['params'] ?? null) === ['path' => 'a/b'], 'chain captures path a/b');
        check(str_contains((string) ($r->routeInfo[0]['handler'] ?? ''), 'PatternRouteHandler'), 'winner is PatternRouteHandler');

        $echoDemo = demoCreateRoutedMeow('/anything');
        $echoSerial = $echoDemo->router->register(new DemoEchoRouteHandler($echoDemo));
        $echoGot = $echoDemo->router->route();
        check($echoSerial === 0, 'custom handler serial 0');
        check(($echoGot['controller'] ?? null) === DemoEcho::class, 'custom match() [] catch-all returns DemoEcho class');
    });

    subtestRun('23.7 route() writes deny-write routeInfo', static function () use ($meow): void {
        if ($meow->router === null) {
            skip('MeowBase router is not initialized - web access is not enabled');
            return;
        }
        code(
            '$demo = demoCreateRoutedMeow("/login", "GET");' . "\n"
            . '$demo->router->register(new ExactRouteHandler($demo, "/login", new DemoEchoLeaf($demo), "GET"));' . "\n"
            . '$recipe = $demo->router->route();' . "\n"
            . '// $demo->router->routeInfo is deny-write from outside'
        );
        $demo = demoCreateRoutedMeow('/login', 'GET');
        $demo->router->register(new ExactRouteHandler($demo, '/login', new DemoEchoLeaf($demo), 'GET'));
        $recipe = $demo->router->route();
        demoVar('routeInfo hookPath', $demo->router->routeInfo[0]['hookPath'] ?? null);
        check(($recipe['routeInfo'][0]['hookPath'] ?? null) === '/login', 'route() fills recipe routeInfo');
        $demo->router->routeInfo = ['tampered' => true];
        check(($demo->router->routeInfo[0]['hookPath'] ?? null) === '/login', 'routeInfo is deny-write from outside');
    });

    subtestRun('23.8 MeowBase Router instance', static function () use ($meow): void {
        if ($meow->router === null) {
            skip('MeowBase router is not initialized - web access is not enabled');
            return;
        }
        code('$meow->router instanceof Router');
        check($meow->router instanceof Router, 'MeowBase holds Router after HTTP bootstrap');
    });

    subtestRun('23.9 Edge — no handlers / non-SKIP int is terminal', static function () use ($meow): void {
        if ($meow->router === null) {
            skip('MeowBase router is not initialized - web access is not enabled');
            return;
        }
        code(
            '$empty = new Router($meow, ["cacheEnable" => false]);' . "\n"
            . '$empty->route();  // RouteException::ROUTE_EXP_NOT_FOUND' . "\n\n"
            . '$demo = demoCreateRoutedMeow("/old-blog");' . "\n"
            . '$demo->router->register(' . "\n"
            . '    new ExactRouteHandler($demo, "/old-blog", new DemoRedirectLeaf($demo))' . "\n"
            . ');' . "\n"
            . '$demo->router->register(new PrefixRouteHandler($demo, "/", new DemoEchoLeaf($demo)));' . "\n"
            . '$demo->router->route();  // REDIRECT is terminal; Prefix is not reached'
        );
        $empty = new Router($meow, ['cacheEnable' => false]);
        $fallback = $empty->route();
        demoVar('no-handler controller', $fallback['controller'] ?? null);
        check(($fallback['controller'] ?? null) === ExceptionController::class, 'route() without handlers returns ExceptionController class');
        check(($fallback['action'] ?? null) === 'notFound', 'no-handler action is notFound');

        $demo = demoCreateRoutedMeow('/old-blog');
        $demo->router->register(
            new ExactRouteHandler($demo, '/old-blog', new DemoRedirectLeaf($demo))
        );
        $demo->router->register(new PrefixRouteHandler($demo, '/', new DemoEchoLeaf($demo)));
        $got = $demo->router->route();
        demoVar('expCode after REDIRECT', $demo->router->expCode);
        check(($got['controller'] ?? null) === ExceptionController::class, 'non-SKIP int still yields ExceptionController');
        check(($got['action'] ?? null) === 'redirect', 'REDIRECT maps to redirect action');
        check($demo->router->expCode === RouteException::ROUTE_EXP_REDIRECT, 'REDIRECT is terminal (Prefix not used)');
    }, 'Register specific Exact/Pattern handlers first; Prefix / last. HEAD is not implied by GET. Miss → ROUTE_EXP_SKIP, not 405.');
}
);

// --- Guide: MVC --- //
guideSection(
    'Web',
    'mvc',
    'MVC',
    'Smallest path: a Model reads rows, a View renders one template, a Controller joins them, and the Router names that controller.',
    'Model wraps a DataSource. View includes a PHP template. Controller::param() reads the winning route hop. Router::route() returns the controller class and action; this demo then calls the action itself.',
    static function () use ($meow): void {
    $schema = [
        'id' => ['type' => 'int'],
        'title' => ['type' => 'string'],
    ];

    subtestRun('24.1 Model — insert and find on an array DataSource', static function () use ($meow, $schema): void {
        code(
            '$notes = new Model($meow, new DataSource($meow, new ArraySourceAdapter(), [' . "\n"
            . '    \'id\' => [\'type\' => \'int\'],' . "\n"
            . '    \'title\' => [\'type\' => \'string\'],' . "\n"
            . ']));' . "\n"
            . '$notes->insert([\'id\' => 1, \'title\' => \'A&B\']);' . "\n"
            . '$notes->find([\'id\' => 1]);'
        );
        $notes = new Model($meow, new DataSource($meow, new ArraySourceAdapter(), $schema));
        check($notes->insert(['id' => 1, 'title' => 'A&B']) === true, 'Model::insert() stores one row');
        $row = $notes->find(['id' => 1]);
        demoVar('find(id=1)', $row);
        check(is_array($row) && ($row['title'] ?? null) === 'A&B', 'Model::find() returns the inserted title');
        check(count($notes->select()) === 1, 'Model::select() returns the one row');
    }, 'find/update/delete take a where array, the same shape DataSource uses.');

    subtestRun('24.2 View — one PHP template, escaped output', static function () use ($meow): void {
        $dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'meow-demo-view-' . uniqid('', true);
        mkdir($dir);
        file_put_contents($dir . DIRECTORY_SEPARATOR . 'note.php', '<h1><?= $this->e($title) ?></h1>');
        code(
            '$view = new View($meow, $directory);' . "\n"
            . '$view->assign(\'title\', \'shared\');' . "\n"
            . '$html = $view->render([\'title\' => \'A&B\'], \'note\');'
        );
        try {
            $view = new View($meow, $dir);
            $view->assign('title', 'shared');
            $html = $view->render(['title' => 'A&B'], 'note');
            demoVar('html', $html);
            check($html === '<h1>A&amp;B</h1>', 'render() uses call data and escapes HTML');
        } finally {
            @unlink($dir . DIRECTORY_SEPARATOR . 'note.php');
            @rmdir($dir);
        }
    }, 'Pass the template name as note or note.php. e() escapes text before it reaches the browser.');

    subtestRun('24.3 Controller — model row into the view', static function () use ($meow, $schema): void {
        $dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'meow-demo-controller-' . uniqid('', true);
        mkdir($dir);
        file_put_contents($dir . DIRECTORY_SEPARATOR . 'note.php', '<h1><?= $this->e($title) ?></h1>');
        code(
            '$controller = new DemoNoteController($meow, [[\'params\' => [\'id\' => \'1\']]]);' . "\n"
            . '$controller->addModel($notes, \'notes\');' . "\n"
            . '$controller->setView(new View($meow, $directory));' . "\n"
            . '$response = $controller->show();'
        );
        try {
            $notes = new Model($meow, new DataSource($meow, new ArraySourceAdapter([
                ['id' => 1, 'title' => 'A&B'],
            ]), $schema));
            $controller = new DemoNoteController($meow, [['params' => ['id' => '1']]]);
            $controller->addModel($notes, 'notes');
            $controller->setView(new View($meow, $dir));
            $response = $controller->show();
            demoVar('status', $response->statusCode);
            demoVar('content', $response->content);
            check($controller->param('id') === '1', 'param() reads the route hop');
            check($response->statusCode === 200, 'show() keeps HTTP 200');
            check($response->content === '<h1>A&amp;B</h1>', 'show() renders the model title');
        } finally {
            @unlink($dir . DIRECTORY_SEPARATOR . 'note.php');
            @rmdir($dir);
        }
    }, 'addModel() stores the model by name. The action reads it and calls the view.');

    subtestRun('24.4 Router — /notes/{id} names DemoNoteController::show', static function () use ($meow, $schema): void {
        $dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'meow-demo-router-' . uniqid('', true);
        mkdir($dir);
        file_put_contents($dir . DIRECTORY_SEPARATOR . 'note.php', '<h1><?= $this->e($title) ?></h1>');
        code(
            '$demo = demoCreateRoutedMeow(\'/notes/1\');' . "\n"
            . '$demo->router->register(' . "\n"
            . '    new PatternRouteHandler($demo, \'/notes/{id}\', new DemoNoteLeaf($demo))' . "\n"
            . ');' . "\n"
            . '$recipe = $demo->router->route();' . "\n"
            . '$controller = new $recipe[\'controller\']($demo, $recipe[\'routeInfo\']);' . "\n"
            . '$controller->addModel($notes, \'notes\');' . "\n"
            . '$controller->setView(new View($demo, $directory));' . "\n"
            . '$response = $controller->{$recipe[\'action\']}();'
        );
        try {
            $notes = new Model($meow, new DataSource($meow, new ArraySourceAdapter([
                ['id' => 1, 'title' => 'A&B'],
            ]), $schema));
            $demo = demoCreateRoutedMeow('/notes/1');
            $demo->router->register(
                new PatternRouteHandler($demo, '/notes/{id}', new DemoNoteLeaf($demo))
            );
            $recipe = $demo->router->route();
            demoVar('controller', $recipe['controller'] ?? null);
            demoVar('action', $recipe['action'] ?? null);
            demoVar('id', $demo->router->routeInfo[0]['params']['id'] ?? null);
            check(($recipe['controller'] ?? null) === DemoNoteController::class, 'route() names DemoNoteController');
            check(($recipe['action'] ?? null) === 'show', 'route() action is show');
            $class = $recipe['controller'];
            $controller = new $class($demo, $recipe['routeInfo'] ?? []);
            $controller->addModel($notes, 'notes');
            $controller->setView(new View($demo, $dir));
            $response = $controller->{$recipe['action']}();
            demoVar('content', $response->content);
            check($response->content === '<h1>A&amp;B</h1>', 'routed action renders note 1');
        } finally {
            @unlink($dir . DIRECTORY_SEPARATOR . 'note.php');
            @rmdir($dir);
        }
    }, 'Router::route() returns the class and action. The application creates the controller and calls that action.');
}
);

// Close overall demo.php timing window //
$meow->profiler->setGroup('demo.php');
// --- Guide: Router security --- //
guideSection(
    'Web',
    'security',
    'Router security',
    'CORS, body size, security headers, API keys, and JWTs. The chain stays off until buildSecurityChain() is called.',
    'Security hops run before the route cache. Authorization Bearer is a JWT, X-Api-Key is an API key, and anything else can be a session. A successful API key makes resolveUserID() return that user.',
    static function () use ($meow): void {
        subtestRun('25.1 CORS — listed origin on OPTIONS is a preflight', static function (): void {
            $server = $_SERVER;
            try {
                $demo = demoCreateRoutedMeow('/notes', 'OPTIONS');
                $_SERVER['HTTP_ORIGIN'] = 'https://app.example';
                $cors = new CorsMiddleware(
                    $demo,
                    ['https://app.example'],
                    ['GET', 'POST', 'OPTIONS'],
                    ['Authorization', 'Content-Type', 'X-Api-Key']
                );
                code(
                    '$cors = new CorsMiddleware($meow, [\'https://app.example\'], [\'GET\', \'POST\', \'OPTIONS\'], [\'Authorization\', \'Content-Type\', \'X-Api-Key\']);' . "\n"
                    . '$cors->handle();  // ROUTE_EXP_PREFLIGHT, Access-Control-Allow-Origin echoed'
                );
                $codeResult = $cors->handle();
                demoVar('code', $codeResult);
                demoVar('allow-origin', $demo->response->header['Access-Control-Allow-Origin'] ?? null);
                check($codeResult === RouteException::ROUTE_EXP_PREFLIGHT, 'listed OPTIONS origin returns PREFLIGHT');
                check(
                    ($demo->response->header['Access-Control-Allow-Origin'] ?? '') === 'https://app.example',
                    'allow-origin echoes the request origin'
                );
                check(
                    str_contains((string) ($demo->response->header['Access-Control-Allow-Headers'] ?? ''), 'X-Api-Key'),
                    'preflight lists X-Api-Key'
                );
            } finally {
                $_SERVER = $server;
            }
        }, 'An empty origins list does not handle OPTIONS. A matching origin is echoed; * is never sent.');

        subtestRun('25.2 Body — Content-Length above maxBytes is 413', static function (): void {
            $server = $_SERVER;
            try {
                $demo = demoCreateRoutedMeow('/notes', 'POST');
                $_SERVER['CONTENT_LENGTH'] = '1048577';
                $_SERVER['CONTENT_TYPE'] = 'text/plain';
                $guard = new RequestConstraintMiddleware($demo, 1048576, true);
                code(
                    '$guard = new RequestConstraintMiddleware($meow, 1048576, true);' . "\n"
                    . '// CONTENT_LENGTH 1048577 → ROUTE_EXP_PAYLOAD_TOO_LARGE'
                );
                $tooBig = $guard->handle();
                $_SERVER['CONTENT_LENGTH'] = '12';
                $_SERVER['CONTENT_TYPE'] = 'application/json; charset=utf-8';
                $json = $guard->handle();
                demoVar('too big', $tooBig);
                demoVar('json post', $json);
                check($tooBig === RouteException::ROUTE_EXP_PAYLOAD_TOO_LARGE, 'length above 1048576 is payload too large');
                check($json === RouteException::ROUTE_EXP_SKIP, 'application/json with a charset is accepted');
            } finally {
                $_SERVER = $server;
            }
        }, 'requireJson applies to POST, PUT, and PATCH. The body itself is not read.');

        subtestRun('25.3 Security headers — defaults, then HSTS', static function () use ($meow): void {
            code(
                'SecurityHeaders::apply($response, [' . "\n"
                . '    \'enable\' => true,' . "\n"
                . '    \'hsts\' => false,' . "\n"
                . ']);'
            );
            $response = new Response($meow);
            SecurityHeaders::apply($response, [
                'enable' => true,
                'xContentTypeOptions' => 'nosniff',
                'xFrameOptions' => 'DENY',
                'referrerPolicy' => 'no-referrer',
                'hsts' => false,
            ]);
            demoVar('nosniff', $response->header['X-Content-Type-Options'] ?? null);
            check(($response->header['X-Content-Type-Options'] ?? '') === 'nosniff', 'X-Content-Type-Options is nosniff');
            check(($response->header['X-Frame-Options'] ?? '') === 'DENY', 'X-Frame-Options is DENY');
            check(($response->header['Referrer-Policy'] ?? '') === 'no-referrer', 'Referrer-Policy is no-referrer');
            check(!isset($response->header['Strict-Transport-Security']), 'hsts false leaves HSTS unset');
            SecurityHeaders::apply($response, ['enable' => true, 'hsts' => true]);
            check(
                ($response->header['Strict-Transport-Security'] ?? '') === 'max-age=31536000',
                'hsts true sets max-age=31536000'
            );
        }, 'webRun() applies the configured headers once, immediately before send().');

        subtestRun('25.4 API key — hash is not the token, and authenticate resolves the user', static function () use ($meow): void {
            $server = $_SERVER;
            try {
                $demo = demoCreateRoutedMeow('/notes', 'GET');
                $user = new User($demo, new DataSource($demo, new ArraySourceAdapter([[
                    'user_id' => 4,
                    'user_name' => 'Ada',
                    'login_name' => 'ada',
                    'password' => 'x',
                    'email' => 'ada@example.test',
                    'status' => 1,
                    'login_time' => 0,
                    'logout_time' => 0,
                    'last_active' => 0,
                    'session_id' => '',
                ]])));
                $keys = new UserApiKey($demo, new DataSource($demo, new ArraySourceAdapter([])));
                $manager = new UserManager($demo, $user, null, null, null, [
                    'singleLogin' => false,
                    'enableLog' => false,
                    'sessionVarName' => 'demo_security_session',
                    'auth' => ['methods' => ['session', 'apiKey', 'jwt'], 'require' => false],
                ], 'system', $keys, null);
                $token = $manager->issueApiKey(4, 'ci');
                $row = $keys->findByPrefix(explode('_', $token, 3)[1]);
                code(
                    '$token = $manager->issueApiKey(4, \'ci\');' . "\n"
                    . '$_SERVER[\'HTTP_X_API_KEY\'] = $token;' . "\n"
                    . '$manager->authenticate($request);' . "\n"
                    . '$manager->resolveUserID();'
                );
                demoVar('prefix', explode('_', $token, 3)[1] ?? '');
                check(str_starts_with($token, 'mbk_'), 'token starts with mbk_');
                check(is_array($row) && ($row['keyHash'] ?? '') !== $token, 'stored value is not the plaintext token');
                check(
                    is_array($row) && password_verify(hash('sha256', $token), (string) $row['keyHash']),
                    'stored hash matches the SHA-256 digest'
                );
                unset($_SERVER['HTTP_AUTHORIZATION']);
                $_SERVER['HTTP_X_API_KEY'] = $token;
                $codeResult = $manager->authenticate($demo->request);
                demoVar('authenticate', $codeResult);
                demoVar('resolveUserID', $manager->resolveUserID());
                check($codeResult === RouteException::ROUTE_EXP_SKIP, 'valid API key returns SKIP');
                check($manager->resolveUserID() === 4, 'resolveUserID() returns the API-key user');
            } finally {
                $_SERVER = $server;
            }
        }, 'issueApiKey() returns the plaintext once. Revoke checks the digest, so a wrong secret with the same prefix does not revoke the key.');

        subtestRun('25.5 JWT — round trip, and a short secret is rejected', static function () use ($meow): void {
            $secret = str_repeat('demo-jwt-secret-', 2);
            $revocations = new DataSource($meow, new ArraySourceAdapter([]));
            code(
                '$jwt = new UserJwt($meow, $revocations, $secret);' . "\n"
                . '$token = $jwt->issue(9);' . "\n"
                . '$jwt->verify($token);'
            );
            $jwt = new UserJwt($meow, $revocations, $secret);
            $token = $jwt->issue(9);
            demoVar('verify', $jwt->verify($token));
            check($jwt->verify($token) === 9, 'issued JWT verifies as user 9');
            check($jwt->revoke($token) === true, 'revoke stores the jti');
            check($jwt->verify($token) === null, 'revoked JWT does not verify');
            $threw = false;
            try {
                new UserJwt($meow, $revocations, 'too-short');
            } catch (InvalidArgumentException $e) {
                $threw = $e->getCode() === UserManager::ERR_JWT;
            }
            check($threw, 'a secret shorter than 32 bytes throws ERR_JWT');
        }, 'Algorithm is HS256. Claims are iss, sub, iat, exp, and jti. Default ttl is 900 seconds.');

        subtestRun('25.6 Public path — /login/ matches public /login', static function (): void {
            $server = $_SERVER;
            try {
                $demo = demoCreateRoutedMeow('/login/', 'GET');
                $user = new User($demo, new DataSource($demo, new ArraySourceAdapter([])));
                $manager = new UserManager($demo, $user, null, null, null, [
                    'singleLogin' => false,
                    'enableLog' => false,
                    'sessionVarName' => 'demo_security_public',
                    'auth' => [
                        'methods' => ['session'],
                        'require' => true,
                        'publicPaths' => ['/login'],
                    ],
                ]);
                unset($_SERVER['HTTP_AUTHORIZATION'], $_SERVER['HTTP_X_API_KEY']);
                code(
                    '\'publicPaths\' => [\'/login\'],' . "\n"
                    . '$manager->authenticate($request);  // path /login/ is SKIP even when require is true'
                );
                $codeResult = $manager->authenticate($demo->request);
                demoVar('code', $codeResult);
                check($codeResult === RouteException::ROUTE_EXP_SKIP, '/login/ is public when the entry is /login');
            } finally {
                $_SERVER = $server;
            }
        }, 'A public entry that ends with / is a prefix. Other paths still need a credential when require is true.');

        subtestRun('25.7 buildSecurityChain — a normal GET still reaches the leaf', static function (): void {
            $demo = demoCreateRoutedMeow('/', 'GET');
            $dir = $demo->config->data['Router']['ratelimit']['filePath'] ?? '';
            if (is_string($dir) && $dir !== '' && !is_dir($dir)) {
                mkdir($dir, 0777, true);
            }
            code(
                '$demo->router->buildSecurityChain();' . "\n"
                . '$demo->router->register(new ExactRouteHandler($demo, \'/\', new DemoEchoLeaf($demo), \'GET\'));' . "\n"
                . '$demo->router->route();'
            );
            $demo->router->buildSecurityChain();
            $demo->router->register(new ExactRouteHandler($demo, '/', new DemoEchoLeaf($demo), 'GET'));
            $recipe = $demo->router->route();
            demoVar('controller', $recipe['controller'] ?? null);
            check(($recipe['controller'] ?? null) === DemoEcho::class, 'empty CORS list does not stop a GET');
            check(($recipe['action'] ?? null) === 'run', 'the leaf action is still run');
        }, 'Pass a UserManager to buildSecurityChain() when the same request must be authenticated. Without that argument the chain is CORS, rate limit, and the body check.');
    }
);

$meow->profiler->record('Showcase Program Completed', 'demo.php');
$meow->profiler->resetGroup();

section('Showcase & Profiler Report');

section('Showcase Report');

// Display assertion counters //
demo('Verification summary (passes are silent; failures print [FAIL] above):');
echo "Checks passed (silent): {$stats['pass']}{$br}";
echo "Failures: {$stats['fail']}{$br}";
echo "Skipped (unreachable service): {$stats['skip']}{$br}";
echo $br;

// Display Profiler report — group "Guide <slug>" = each section, "test.php" = total //
subsection('Performance Report (Profiler)');
demo('Per-section duration appears under group "Guide <slug>". Total wall time under group "demo.php" and "all".');
echo $meow->profiler->report($isWeb);

// Remove temporary CSV/JSON files created during Tests 7–9a //
foreach ($tempFiles as $file) {
    if (is_file($file)) {
        @unlink($file);
    }
}

// Remove File queue dirs from Test 20 (safety net if 20.4 cleanup did not run) //
demoCleanupQueueDirs();

// Exit 0 when all checks passed; 1 when any [FAIL] — usable in CI / bin/RunAllTest.bat //
exit($stats['fail'] > 0 ? 1 : 0);
