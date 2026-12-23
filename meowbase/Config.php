<?php
/**
 * Config.php - Scan, merge, and expose meow-data configuration
 *
 * Reads PathConfig.php, defines MEOWBASE_DATA_PATH / MEOWBASE_APP_PATH /
 * MEOWBASE_CONFIG_PATH, and merges numbered PHP files from meow-data/config/*
 * into $data (slash-path
 * access via PropertyCtrl). Optional compiled cache under cache/config.
 * loadConfig($checkUpdate) rebuilds that cache when $checkUpdate is true and a
 * source PHP file is newer than MeowBase.conf; otherwise an existing cache is
 * used as-is. initialize()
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
    const DEF_DOC_ROOT     = "./";
    const DEF_DATA_PATH    = "./meow-data";
    const DEF_APP_PATH     = "./meow-app";
    const PATH_CONFIG_FILE = "./PathConfig.php";
    const CONFIG_DIR       = "/config";
    const CACHE_DIR        = "/cache/config";
    const DEF_CONFIG_NAME  = "MeowBase";
    const CONFIG_FILE_EXT  = ".conf";

    // Properties //
	protected string  $meowDocRoot;
	protected string  $meowDataPath;
    protected string  $meowAppPath;
    protected string  $configPath;
    protected string  $configName;
    protected string  $configFileName;
    protected bool    $initialized = false;
    public    array   $data = [];

    // Constructor //
    /**
     * Marks path and identity properties as write-protected after construction.
     * Does not load configuration; call initialize() and loadConfig() for that.
     */
	public function __construct() {
        // Set deny write //
        $this->denyWrite = array_merge($this->denyWrite, [ 'meowDataPath', 'meowAppPath', 'configPath', 'configName', 'configFileName', 'initialized' ]);
    }


    // Initialize config //
    /**
     * Resolves document, data, and app paths, then records config file locations and defines MEOWBASE_* constants.
     * Missing paths are read from PathConfig.php, then from class defaults. Clears $data.
     * Writes to stderr and exits with status 1 if the document root or data directory does not exist.
     *
     * @param string|null $configName Compiled cache basename; defaults to MeowBase.
     * @param string|null $meowDocRoot Document root directory.
     * @param string|null $meowDataPath Data directory that holds config/ and cache/.
     * @param string|null $meowAppPath Application directory.
     */
    public function initialize(?string $configName = null, ?string $meowDocRoot = null, ?string $meowDataPath = null, ?string $meowAppPath = null):void {
        // Clear previous data //
        $this->data = [];
 
        // Load PathConfig.php for doc/data/app paths if not provided //
        if (file_exists(self::PATH_CONFIG_FILE)) {
            if (is_null($meowDocRoot) || is_null($meowDataPath) || is_null($meowAppPath)) {
                $dirConfig = @include(self::PATH_CONFIG_FILE);
                if (is_array($dirConfig)) {
                    if (is_null($meowDocRoot) && isset($dirConfig["meowDocRoot"])) {
                        $meowDocRoot = $dirConfig["meowDocRoot"];
                    }
                    if (is_null($meowDataPath) && isset($dirConfig["meowDataPath"])) {
                        $meowDataPath = $dirConfig["meowDataPath"];
                    }
                    if (is_null($meowAppPath) && isset($dirConfig["meowAppPath"])) {
                        $meowAppPath = $dirConfig["meowAppPath"];
                    }
                }
            }
        }

        if (is_null($meowDataPath)) $meowDataPath = self::DEF_DATA_PATH;
        if (is_null($meowDocRoot)) $meowDocRoot = self::DEF_DOC_ROOT;
        if (is_null($meowAppPath)) $meowAppPath = self::DEF_APP_PATH;

        // Exit if data directory not found //
        if (!is_dir($meowDocRoot)) {
            file_put_contents("php://stderr", "MeowBase document root directory '" . $meowDocRoot . "' not found!\n");
            exit(1);
        }

        // Exit if data directory not found //
        if (!is_dir($meowDataPath)) {
            file_put_contents("php://stderr", "MeowBase data directory '" . $meowDataPath . "' not found!\n");
            exit(1);
        }

        // Set properties //
        $this->meowDataPath = $meowDataPath;
        $this->meowDocRoot = $meowDocRoot;
        $this->meowAppPath = rtrim($meowAppPath, "/\\");
        $this->configPath = $meowDataPath.self::CONFIG_DIR;
        $this->configName = $configName ?? self::DEF_CONFIG_NAME;
        $this->configFileName = $meowDataPath.self::CACHE_DIR."/".$this->configName.self::CONFIG_FILE_EXT;
        if (!defined('MEOWBASE_DATA_PATH')) {
            define('MEOWBASE_DATA_PATH', $this->meowDataPath);
        }
        if (!defined('MEOWBASE_APP_PATH')) {
            define('MEOWBASE_APP_PATH', $this->meowAppPath);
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

    // Load config. $checkUpdate true: rebuild cache if any source PHP file is newer. //
    /**
     * Loads merged configuration into $data and returns it.
     * Uses the compiled cache file when it exists and is allowed; otherwise reads PHP files under config/ and rewrites the cache.
     * Returns null when initialize() has not run. When $checkUpdate is true, rebuilds if any source PHP file is newer than the cache.
     *
     * @param bool $checkUpdate True to rebuild the cache when a source PHP file is newer.
     * @return array<string, mixed>|null Merged config, or null if not initialized.
     */
    public function loadConfig(bool $checkUpdate = false):array|null {
        if (!$this->initialized) {
            return null;
        }

        $useCache = is_file($this->configFileName)
            && (!$checkUpdate || $this->isConfigCacheFresh());
        if ($useCache) {
            $cache = @file_get_contents($this->configFileName);
            $config = is_string($cache) ? @unserialize($cache, ['allowed_classes' => false]) : false;
            if (is_array($config)) {
                $this->data = $config;
                return $config;
            }
        }

        $config = $this->loadConfigFromPhpFiles();
        $this->data = $config;
        $this->writeConfigCache($config);

        return $config;
    }

    /**
     * True when MeowBase.conf exists and is at least as new as every PHP file under config/.
     */
    protected function isConfigCacheFresh(): bool {
        if (!is_file($this->configFileName)) {
            return false;
        }
        $cacheMtime = @filemtime($this->configFileName);
        if ($cacheMtime === false) {
            return false;
        }
        if (!is_dir($this->configPath)) {
            return true;
        }
        $phpFiles = glob($this->configPath . '/*/*.php') ?: [];
        foreach ($phpFiles as $phpFile) {
            $mtime = @filemtime($phpFile);
            if ($mtime !== false && $mtime > $cacheMtime) {
                return false;
            }
        }

        return true;
    }

    /**
     * Merges numbered PHP files from each subdirectory of the config path into a nested array keyed by folder name.
     * Files in a folder are applied in string-sorted order with array_replace_recursive. Missing config directory yields [].
     *
     * @return array<string, mixed>
     */
    protected function loadConfigFromPhpFiles(): array {
        $config = [];
        if (!is_dir($this->configPath)) {
            return $config;
        }
        $subfolders = array_filter(glob($this->configPath . '/*') ?: [], 'is_dir');
        foreach ($subfolders as $folderPath) {
            $folderName = basename($folderPath);
            $config[$folderName] = [];
            $phpFiles = glob($folderPath . '/*.php') ?: [];
            sort($phpFiles, SORT_STRING);
            foreach ($phpFiles as $phpFile) {
                $fileConfig = @include $phpFile;
                if (is_array($fileConfig)) {
                    $config[$folderName] = array_replace_recursive($config[$folderName], $fileConfig);
                }
            }
        }

        return $config;
    }

    /**
     * Serializes $config to the compiled cache file, creating the cache directory if needed.
     * Failures from mkdir or file_put_contents are ignored.
     *
     * @param array<string, mixed> $config
     */
    protected function writeConfigCache(array $config): void {
        $cacheDir = dirname($this->configFileName);
        if (!is_dir($cacheDir)) {
            @mkdir($cacheDir, 0777, true);
        }
        @file_put_contents($this->configFileName, serialize($config));
    }

    /**
     * Returns the top-level config section named $name, or an empty array when that key is missing.
     *
     * @param string $name Top-level section key, usually a config folder name.
     * @return array Section data, or [] when absent.
     */
    public function getConfigByName(string $name): array {
        return $this->data[$name] ?? [];
    }

    // Get config //
    /**
     * Walks $data using a slash-separated path and returns the value at that key.
     * Returns null when Config is not initialized or any path segment is missing.
     *
     * @param string $path Slash-separated keys, for example "Router/cacheEnable".
     * @return mixed The nested value, or null when not found or not initialized.
     */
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
    /**
     * Replaces an existing nested value in $data at a slash-separated path.
     * Does not create missing keys. Returns false when not initialized or any segment is missing; otherwise true.
     * Mutates in-memory config only; the compiled cache file is not rewritten.
     *
     * @param string $path Slash-separated keys that must already exist.
     * @param mixed $value New value for the last path segment.
     * @return bool True when the value was written.
     */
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
