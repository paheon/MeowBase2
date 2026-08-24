<?php
/**
 * CachedDB facade
 *
 * Static entry point matching application bootstrap usage.
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2
 */
namespace Paheon\MeowBase2\CachedDB;

use Paheon\MeowBase2\Cache\Cache;
use Paheon\MeowBase2\Config;
use Paheon\MeowBase2\SysLog\SysLog;

class CachedDB {

    public static function createFromConfig(Config $config, Cache $cache, SysLog $log): CachedDBInterface {
        return CachedDBFactory::createFromConfig($config, $cache, $log);
    }

    /**
     * @param array<string, mixed> $settings
     */
    public static function create(array $settings, Cache $cache, SysLog $log): CachedDBInterface {
        return CachedDBFactory::create($settings, $cache, $log);
    }
}
