<?php
/**
 * ConfigTest.php - PHPUnit tests for Config
 *
 * Covers slash-path access, merging PHP configs, compiled cache, and optional
 * rebuild when loadConfig(true) sees a source file newer than MeowBase.conf.
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2
 */
declare(strict_types=1);

use Paheon\MeowBase2\Config;
use PHPUnit\Framework\TestCase;

final class ConfigTest extends TestCase {

    /** @var list<string> */
    private array $tempPaths = [];

    protected function tearDown(): void {
        foreach (array_reverse($this->tempPaths) as $path) {
            if (is_file($path)) {
                @unlink($path);
                continue;
            }
            if (is_dir($path)) {
                $this->removeDirectory($path);
            }
        }
        $this->tempPaths = [];
        parent::tearDown();
    }

    public function testGetConfigByPathReturnsNestedValue(): void {
        $config = $this->newConfigWithData([
            'database' => [
                'host' => '127.0.0.1',
            ],
        ]);

        self::assertSame('127.0.0.1', $config->getConfigByPath('database/host'));
    }

    public function testGetConfigByPathReturnsNullWhenPathDoesNotExist(): void {
        $config = $this->newConfigWithData([
            'database' => [
                'host' => '127.0.0.1',
            ],
        ]);

        self::assertNull($config->getConfigByPath('database/port'));
    }

    public function testSetConfigByPathUpdatesExistingPath(): void {
        $config = $this->newConfigWithData([
            'database' => [
                'host' => '127.0.0.1',
            ],
        ]);

        $updated = $config->setConfigByPath('database/host', 'localhost');

        self::assertTrue($updated);
        self::assertSame('localhost', $config->getConfigByPath('database/host'));
    }

    public function testSetConfigByPathReturnsFalseWhenPathDoesNotExist(): void {
        $config = $this->newConfigWithData([
            'database' => [
                'host' => '127.0.0.1',
            ],
        ]);

        $updated = $config->setConfigByPath('database/port', 3306);

        self::assertFalse($updated);
    }

    public function testLoadConfigReadsFromCacheFile(): void {
        $cacheFile = $this->makeTempPath('MeowBase.conf');
        $cacheData = [
            'service' => [
                'timeout' => 30,
            ],
        ];
        file_put_contents($cacheFile, serialize($cacheData));

        $config = $this->newLoadableConfig($this->createTempDirectory('unused-config'), $cacheFile);
        $result = $config->loadConfig();

        self::assertIsArray($result);
        self::assertSame(30, $config->getConfigByPath('service/timeout'));
    }

    public function testLoadConfigBuildsFromConfigDirectoryAndWritesCache(): void {
        $configDir = $this->createTempDirectory('config-root');
        $moduleDir = $configDir . DIRECTORY_SEPARATOR . 'system';
        mkdir($moduleDir, 0777, true);
        $this->tempPaths[] = $moduleDir;

        $configPhp = $moduleDir . DIRECTORY_SEPARATOR . 'app.php';
        file_put_contents(
            $configPhp,
            "<?php\nreturn ['name' => 'MeowBase2', 'enabled' => true];\n"
        );
        $this->tempPaths[] = $configPhp;

        $cacheDir = $this->createTempDirectory('cache-root');
        $cacheFile = $cacheDir . DIRECTORY_SEPARATOR . 'MeowBase.conf';
        $this->tempPaths[] = $cacheFile;

        $config = $this->newLoadableConfig($configDir, $cacheFile);
        $result = $config->loadConfig();

        self::assertIsArray($result);
        self::assertSame('MeowBase2', $config->getConfigByPath('system/name'));
        self::assertFileExists($cacheFile);
    }

    public function testLoadConfigRebuildsWhenSourceFileIsNewerThanCache(): void {
        $configDir = $this->createTempDirectory('config-stale');
        $mailDir = $configDir . DIRECTORY_SEPARATOR . 'Mail';
        mkdir($mailDir, 0777, true);
        $this->tempPaths[] = $mailDir;

        $defaults = $mailDir . DIRECTORY_SEPARATOR . '000-Mail.php';
        file_put_contents(
            $defaults,
            "<?php\nreturn ['Mailer' => ['host' => 'smtp.example.com', 'username' => 'user']];\n"
        );
        $this->tempPaths[] = $defaults;

        $cacheDir = $this->createTempDirectory('cache-stale');
        $cacheFile = $cacheDir . DIRECTORY_SEPARATOR . 'MeowBase.conf';
        $this->tempPaths[] = $cacheFile;

        $config = $this->newLoadableConfig($configDir, $cacheFile);
        $config->loadConfig();
        self::assertSame('user', $config->getConfigByPath('Mail/Mailer/username'));

        $override = $mailDir . DIRECTORY_SEPARATOR . 'smtpconfig.php';
        file_put_contents(
            $override,
            "<?php\nreturn ['Mailer' => ['host' => 'smtp.mailgun.org', 'username' => 'mailer@example.com']];\n"
        );
        $this->tempPaths[] = $override;

        $now = time();
        touch($cacheFile, $now - 10);
        touch($defaults, $now - 10);
        touch($override, $now);

        $reloaded = $this->newLoadableConfig($configDir, $cacheFile);
        $reloaded->loadConfig(true);

        self::assertSame('smtp.mailgun.org', $reloaded->getConfigByPath('Mail/Mailer/host'));
        self::assertSame('mailer@example.com', $reloaded->getConfigByPath('Mail/Mailer/username'));
    }

    public function testLoadConfigSkipsMtimeCheckWhenCheckUpdateIsFalse(): void {
        $configDir = $this->createTempDirectory('config-no-check');
        $mailDir = $configDir . DIRECTORY_SEPARATOR . 'Mail';
        mkdir($mailDir, 0777, true);
        $this->tempPaths[] = $mailDir;

        $defaults = $mailDir . DIRECTORY_SEPARATOR . '000-Mail.php';
        file_put_contents(
            $defaults,
            "<?php\nreturn ['Mailer' => ['host' => 'smtp.example.com', 'username' => 'user']];\n"
        );
        $this->tempPaths[] = $defaults;

        $cacheDir = $this->createTempDirectory('cache-no-check');
        $cacheFile = $cacheDir . DIRECTORY_SEPARATOR . 'MeowBase.conf';
        $this->tempPaths[] = $cacheFile;

        $config = $this->newLoadableConfig($configDir, $cacheFile);
        $config->loadConfig();
        self::assertSame('user', $config->getConfigByPath('Mail/Mailer/username'));

        $override = $mailDir . DIRECTORY_SEPARATOR . 'smtpconfig.php';
        file_put_contents(
            $override,
            "<?php\nreturn ['Mailer' => ['host' => 'smtp.mailgun.org', 'username' => 'mailer@example.com']];\n"
        );
        $this->tempPaths[] = $override;

        $now = time();
        touch($cacheFile, $now - 10);
        touch($override, $now);

        $reloaded = $this->newLoadableConfig($configDir, $cacheFile);
        $reloaded->loadConfig(false);

        self::assertSame('smtp.example.com', $reloaded->getConfigByPath('Mail/Mailer/host'));
        self::assertSame('user', $reloaded->getConfigByPath('Mail/Mailer/username'));
    }

    /**
     * @param array<string, mixed> $data
     */
    private function newConfigWithData(array $data = []): Config {
        $config = new Config();
        $this->setProperty($config, 'initialized', true);
        $this->setProperty($config, 'data', $data);

        return $config;
    }

    private function newLoadableConfig(string $configPath, string $cacheFile): Config {
        $config = new Config();
        $this->setProperty($config, 'initialized', true);
        $this->setProperty($config, 'configPath', $configPath);
        $this->setProperty($config, 'configFileName', $cacheFile);
        $this->setProperty($config, 'data', []);

        return $config;
    }

    private function setProperty(object $object, string $property, mixed $value): void {
        $refProperty = new \ReflectionProperty($object, $property);
        $refProperty->setAccessible(true);
        $refProperty->setValue($object, $value);
    }

    private function createTempDirectory(string $prefix): string {
        $dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . uniqid($prefix . '-', true);
        mkdir($dir, 0777, true);
        $this->tempPaths[] = $dir;

        return $dir;
    }

    private function makeTempPath(string $fileName): string {
        $dir = $this->createTempDirectory('config-test');

        return $dir . DIRECTORY_SEPARATOR . $fileName;
    }

    private function removeDirectory(string $path): void {
        if (!is_dir($path)) {
            return;
        }

        $items = scandir($path);
        if (!is_array($items)) {
            return;
        }

        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $itemPath = $path . DIRECTORY_SEPARATOR . $item;
            if (is_dir($itemPath)) {
                $this->removeDirectory($itemPath);
            } else {
                @unlink($itemPath);
            }
        }

        @rmdir($path);
    }
}
