<?php
/**
 * JsonAPITest.php - PHPUnit tests for JsonAPI
 *
 * Covers request building, JSON encode/decode, headers, and optional API-key helpers.
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2
 */
declare(strict_types=1);

use Paheon\MeowBase2\SysLog\SysLog;
use Paheon\MeowBase2\API\JsonAPI;
use Paheon\MeowBase2\Tools\Url;
use PHPUnit\Framework\TestCase;

final class JsonAPITest extends TestCase {

    private string $logDir;

    protected function setUp() : void {
        $this->logDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'meowbase-jsonapi-test-' . uniqid('', true);
        mkdir($this->logDir, 0777, true);
    }

    protected function tearDown() : void {
        if (is_dir($this->logDir)) {
            array_map('unlink', glob($this->logDir . DIRECTORY_SEPARATOR . '*') ?: []);
            @rmdir($this->logDir);
        }
        parent::tearDown();
    }

    public function testHeaderToArrayParsesStatusAndHeaders() : void {
        $rawHeader = "HTTP/1.1 200 OK\n"
            . "Content-Type: application/json\n"
            . "X-Rate-Limit: 60\n";

        $parsed = JsonAPI::headerToArray($rawHeader);

        self::assertSame('200', $parsed['http-respond-code'] ?? null);
        self::assertSame('application/json', $parsed['Content-Type'] ?? null);
        self::assertSame('60', $parsed['X-Rate-Limit'] ?? null);
    }

    public function testHeaderToArrayCanReturnRawLines() : void {
        $rawHeader = "HTTP/1.1 200 OK\nContent-Type: application/json\n";
        $lines = JsonAPI::headerToArray($rawHeader, false);

        self::assertSame(
            ['HTTP/1.1 200 OK', 'Content-Type: application/json', ''],
            $lines,
        );
    }

    public function testSetApiHostRebuildsUrlHelper() : void {
        $api = $this->newApi(['apiHost' => 'https://api.example.com']);

        $api->setApiHost('https://jsonplaceholder.typicode.com');

        $ref = new \ReflectionProperty(JsonAPI::class, 'apiURL');
        $ref->setAccessible(true);
        $apiUrl = $ref->getValue($api);

        self::assertInstanceOf(Url::class, $apiUrl);
        self::assertSame('https://jsonplaceholder.typicode.com', (string) $apiUrl);
    }

    public function testSetApiKeyStoresSha256Hash() : void {
        $api = $this->newApi();

        $api->setApiKey('demo-secret');

        $ref = new \ReflectionProperty(JsonAPI::class, 'apiKey');
        $ref->setAccessible(true);

        self::assertSame(hash('sha256', 'demo-secret'), $ref->getValue($api));
    }

    public function testSetApiKeyAllowsNull() : void {
        $api = $this->newApi(['apiKey' => 'temp']);

        $api->setApiKey(null);

        $ref = new \ReflectionProperty(JsonAPI::class, 'apiKey');
        $ref->setAccessible(true);

        self::assertNull($ref->getValue($api));
    }

    public function testRequestReturnsNullWhenCurlFails() : void {
        if (!function_exists('curl_init')) {
            self::markTestSkipped('curl extension is not available');
        }

        $api = $this->newApi([
            'apiHost' => 'https://invalid.invalid.example',
            'timeout' => 1,
            'maxRetry' => 1,
        ]);

        $response = $api->request('/missing', JsonAPI::METHOD_GET);

        self::assertNull($response);
        self::assertNotSame('', $api->lastError);
    }

    /**
     * @param array<string, mixed> $config
     */
    private function newApi(array $config = []) : JsonAPI {
        $log = new SysLog($this->logDir, SysLog::ERROR);
        $log->enable = false;

        return new JsonAPI(new Url(), $log, $config);
    }
}
