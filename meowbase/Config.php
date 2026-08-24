<?php
/**
 * Config.php - Scan, merge, and expose meowbase-data configuration
 *
 * Reads PathConfig.php, defines MEOWBASE_DATA_PATH / MEOWBASE_CONFIG_PATH, and
 * merges numbered PHP files from meowbase-data/config/* into $data (slash-path
 * access via PropertyCtrl). Optional compiled cache under cache/config. initialize()
 * must run before loadConfig(). This is the single source of settings for factories
 * (Cache, Queue, Mail, Profiler, SysLog, Router, CachedDB).
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2
 */
namespace Paheon\MeowBase2;

use \Paheon\MeowBase2\Trait\PropertyCtrl;

class Config {

    use PropertyCtrl;

    // Constants //
    const DEF_DATA_PATH    = "./meowbase-data";
    const PATH_CONFIG_FILE = "./PathConfig.php";
    const CONFIG_DIR       = "/config";
    const CACHE_DIR        = "/cache/config";
    const DEF_CONFIG_NAME  = "MeowBase";
    const CONFIG_FILE_EXT  = ".conf";

    // Properties //
	protected string  $meowDataPath;
    protected string  $configPath;
    protected string  $configName;
    protected string  $configFileName;
    protected bool    $initialized = false;
    public    array   $data = [];

    // Constructor //
	public function __construct() {
        // Set deny write //
        $this->denyWrite = array_merge($this->denyWrite, [ 'meowDataPath', 'configPath', 'configName', 'configFileName', 'initialized' ]);
    }


    // Initialize config //
    public function initialize(?string $configName = null, ?string $meowDataPath = null):void {
        // Clear previous data //
        $this->data = [];
 
        // Load configdir.php for meowbase data path if not provided //
        if (is_null($meowDataPath)) {
            if (file_exists(self::PATH_CONFIG_FILE)) {
                $dirConfig = @include(self::PATH_CONFIG_FILE);
                if (is_array($dirConfig) && isset($dirConfig["meowDataPath"])) {
                    $meowDataPath = $dirConfig["meowDataPath"];
                }
            }
        }

        if (is_null($meowDataPath)) $meowDataPath = self::DEF_DATA_PATH;

        // Exit if data directory not found //
        if (!is_dir($meowDataPath)) {
            file_put_contents("php://stderr", "MeowBase data directory '" . $meowDataPath . "' not found!\n");
            exit(1);
        }

        // Set properties //
        $this->meowDataPath = $meowDataPath;
        $this->configPath = $meowDataPath.self::CONFIG_DIR;
        $this->configName = $configName ?? self::DEF_CONFIG_NAME;
        $this->configFileName = $meowDataPath.self::CACHE_DIR."/".$this->configName.self::CONFIG_FILE_EXT;
        if (!defined('MEOWBASE_DATA_PATH')) {
            define('MEOWBASE_DATA_PATH', $this->meowDataPath);
        }
        if (!defined('MEOWBASE_CONFIG_PATH')) {
            define('MEOWBASE_CONFIG_PATH', $this->configPath);
        }
        if (!defined('MEOWBASE_CONFIG_NAME')) {
            define('MEOWBASE_CONFIG_NAME', $this->configName);
        }

        // Set initialized //
        $this->initialized = true;
    }

    // Load config //
    public function loadConfig():array|null {
        if (!$this->initialized) {
            return null;
        }

        // Build config //
        if (file_exists($this->configFileName)) {
            // Load config from cache file //
            $cache = @file_get_contents($this->configFileName);
            $config = @unserialize($cache, ['allowed_classes' => false]);
            if (is_array($config)) {
                $this->data= $config;
            } else {
                return null;
            }
        } else {
            // Load config from all config files //
            $config = [];
            // Scan all subfolders under $this->configPath
            if (is_dir($this->configPath)) {
                $subfolders = array_filter(glob($this->configPath . '/*'), 'is_dir');
                foreach ($subfolders as $folderPath) {
                    $folderName = basename($folderPath);
                    $config[$folderName] = [];
                    // Find all PHP files under subfolder
                    $phpFiles = glob($folderPath . '/*.php') ?: [];
                    sort($phpFiles, SORT_STRING);
                    foreach ($phpFiles as $phpFile) {
                        // Include and merge configs; skip files that do not return an array
                        $fileConfig = @include $phpFile;
                        if (is_array($fileConfig)) {
                            $config[$folderName] = array_replace_recursive($config[$folderName], $fileConfig);                            
                        }
                    }
                }
                $this->data = $config;
            }
            // Save to cache file //
            if (file_put_contents($this->configFileName, serialize($config)) === false && !$this->config) {
                return null;
            }
        }
        return $config;
    }

    public function getConfigByName(string $name): array {
        return $this->data[$name] ?? [];
    }

    // Get config //
    public function getConfigByPath(string $path):mixed {
        if (!$this->initialized) {
            return null;
        }
        $keyList = explode("/", $path);
        $config = &$this->data;
        foreach ($keyList as $key) {
            $config = &$config[$key] ?? null;
            if (is_null($config)) {
                $config = null;
                break;
            }
        }
        return $config;
    }

    // Set config
    public function setConfigByPath(string $path, mixed $value): bool {
        if (!$this->initialized) {
            return false;
        }
        $keyList = explode("/", $path);
        $config = &$this->data;
        $cnt = count($keyList);
        $i = 1;
        $success = true;
        foreach ($keyList as $key) {
            $prevArray = &$config;
            $config = &$config[$key] ?? null;
            if (is_null($config)) {
                return false;
            } else {
                if ($i == $cnt) {
                    $prevArray[$key] = $value;
                }
            }
            $i++;
        }
        return $success;
    }
}	
