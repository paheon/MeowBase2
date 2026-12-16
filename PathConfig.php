<?php
/**
 * PathConfig.php - MeowBase2 data- and app-directory paths
 *
 * Returns the application PathConfig array consumed by Config::initialize().
 * meowDataPath is the meow-data tree (config, cache, db, log, spool, tmp).
 * meowAppPath is the meow-app tree (application assets, exception pages).
 * Config looks for this file as PATH_CONFIG_FILE before scanning numbered PHP
 * configs under meow-data/config/.
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2
 */
// Config directories and files //
$rootPath = __DIR__;
if (file_exists($rootPath."/../PathConfig.php")) {
    $pathConfig = require $rootPath."/../PathConfig.php";
    $rootPath = $pathConfig["meowDocRoot"]."/..";
}
return [
    "meowDocRoot"  => $rootPath,                        // Full path to the meowbase document root directory (default: ./)
    "meowDataPath" => $rootPath."/meow-data",           // Full path to the data directory (default: ./meow-data)
    "meowAppPath"  => $rootPath."/meow-app",            // Full path to the app directory (default: ./meow-app)
];
