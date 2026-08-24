<?php
/**
 * 000-SysLog.php - SysLog configuration (merged into Config::$data['Log'] / SysLog)
 *
 * SysLogFactory settings: log path under meowbase-data/log, PSR-3 threshold
 * (level), enable, lineBreak, fullStack, backTrace, and extra KLogger option.
 * Standard log methods omit traces; sysLog / sysLogContext / log may prepend or
 * append backtrace data according to these flags.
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
