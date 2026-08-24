<?php
/**
 * PathConfig.php - MeowBase2 data-directory path
 *
 * Returns the application PathConfig array consumed by Config::initialize().
 * The meowDataPath value is the full or relative path to the meowbase-data tree
 * (config, cache, db, log, spool, tmp). Config looks for this file as PATH_CONFIG_FILE
 * before scanning numbered PHP configs under meowbase-data/config/.
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2
 */
// Config directories and files //
return [
    "meowDataPath" => "./meowbase-data",    // Full / Relative path to the meowbase data directory (default: ./meowbase-data)
];
