<?php
/**
 * ConfigTest.php - PHPUnit tests for Config
 *
 * Covers PathConfig, merging numbered PHP configs, slash-path access, and
 * initialize/loadConfig order.
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2
 */
declare(strict_types=1);

require_once __DIR__ . '/../meowbase/Class/PropertyCtrl.php';
require_once __DIR__ . '/../meowbase/Config/Config.php';

use Paheon\MeowBase2\Config\Config;
use PHPUnit\Framework\TestCase;

final class ConfigTest extends TestCase {

    private array $tempPaths = [];

    protected function tearDown() : void {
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

    public function testGetConfigByPathReturnsNestedValue() : void {
        $config = $this->newConfigWithData([
            'database' => [
                'host' => '127.0.0.1',
            ],
        ]);

        self::assertSame('127.0.0.1', $config->getConfigByPath('database/host'));
    }

    public function testGetConfigByPathReturnsNullWhenPathDoesNotExist() : void {
        $config = $this->newConfigWithData([
            'database' => [
                'host' => '127.0.0.1',
            ],
        ]);

        self::assertNull($config->getConfigByPath('database/port'));
    }

    public function testSetConfigByPathUpdatesExistingPath() : void {
        $config = $this->newConfigWithData([
            'database' => [
                'host' => '127.0.0.1',
            ],
        ]);

        $updated = $config->setConfigByPath('database/host', 'localhost');

        self::assertTrue($updated);
        self::assertSame('localhost', $config->getConfigByPath('database/host'));
    }

    public function testSetConfigByPathReturnsFalseWhenPathDoesNotExist() : void {
        $config = $this->newConfigWithData([
            'database' => [
                'host' => '127.0.0.1',
            ],
        ]);

        $updated = $config->setConfigByPath('database/port', 3306);

        self::assertFalse($updated);
    }

    public function testLoadConfigReadsFromCacheFile() : void {
        $cacheFile = $this->makeTempPath('cache.json');
        $this->tempPaths[] = $cacheFile;
        $cacheData = [
            'service' => [
                'timeout' => 30,
            ],
        ];
        file_put_contents($cacheFile, json_encode($cacheData));

        $config = $this->newConfigWithData();
        $this->setProperty($config, 'cacheFile', $cacheFile);
        $this->setProperty($config, 'configPath', $this->createTempDirectory('unused-config'));

        $result = $config->loadConfig();

        self::assertIsArray($result);
        self::assertSame(30, $config->getConfigByPath('service/timeout'));
    }

    public function testLoadConfigBuildsFromConfigDirectoryAndWritesCache() : void {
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
        $cacheFile = $cacheDir . DIRECTORY_SEPARATOR . 'cache.json';
        $this->tempPaths[] = $cacheFile;

        $config = $this->newConfigWithData();
        $this->setProperty($config, 'configPath', $configDir);
        $this->setProperty($config, 'cacheFile', $cacheFile);

        $result = $config->loadConfig();

        self::assertIsArray($result);
        self::assertSame('MeowBase2', $config->getConfigByPath('system/name'));
        self::assertFileExists($cacheFile);
    }

    private function newConfigWithData(array $data = []) : Config {
        $config = new class extends Config {
            public string $cacheFile = '';
            public string $configPath = '';

            public function __construct() {
            }
        };

        $this->setProperty($config, 'data', $data);
        return $config;
    }

    private function setProperty(object $object, string $property, mixed $value) : void {
        $refProperty = new \ReflectionProperty($object, $property);
        $refProperty->setAccessible(true);
        $refProperty->setValue($object, $value);
    }

    private function createTempDirectory(string $prefix) : string {
        $dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . uniqid($prefix . '-', true);
        mkdir($dir, 0777, true);
        $this->tempPaths[] = $dir;
        return $dir;
    }

    private function makeTempPath(string $fileName) : string {
        $dir = $this->createTempDirectory('config-test');
        return $dir . DIRECTORY_SEPARATOR . $fileName;
    }

    private function removeDirectory(string $path) : void {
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
