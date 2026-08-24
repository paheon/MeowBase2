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
use Paheon\MeowBase2\SysLog\SysLog;
return [
    "path" => MEOWBASE_DATA_PATH."/log/".MEOWBASE_CONFIG_NAME.".log",
    "level" => SysLog::DEBUG,
    "enable" => true,
    "lineBreak" => false,
    "fullStack" => false,
    "backTrace" => true,
    "option" => [],
];
