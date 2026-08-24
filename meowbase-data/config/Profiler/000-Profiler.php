<?php
/**
 * Profiler Default Configuration
 * 
 * This file is used to configure the profiler for the application.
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
