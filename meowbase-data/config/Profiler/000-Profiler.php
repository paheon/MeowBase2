<?php
/**
 * 000-Profiler.php - Profiler configuration (merged into Config::$data['Profiler'])
 *
 * ProfilerFactory driver selection: memory (in-process records) or file
 * (append to recordFile / write reportFile under meowbase-data/cache/profiler).
 * enable turns recording on or off. File driver is for long or memory-heavy runs
 * where an in-memory log would grow too large.
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2
 */
return [
    "driver" => "memory",                                   // "memory" or "file"
    "enable" => true,                                       // enable or disable profiler
    "recordFile" => MEOWBASE_DATA_PATH."/cache/profiler/".MEOWBASE_CONFIG_NAME."-record.log",          // record file for file driver only
    "reportFile" => MEOWBASE_DATA_PATH."/cache/profiler/".MEOWBASE_CONFIG_NAME."-report.log",          // report file for file driver only
];
