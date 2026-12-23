<?php
/**
 * SysLogFactory.php - Build SysLog from Config
 *
 * Reads the Log/SysLog section (path, level, enable, trace flags) and registers
 * SysLog in the container. Application code should not construct SysLog by hand
 * in normal use.
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2\SysLog
 */
namespace Paheon\MeowBase2\SysLog;

use Paheon\MeowBase2\Config;
use Paheon\MeowBase2\Container;
use Paheon\MeowBase2\SysLog\SysLog;
use Psr\Container\ContainerInterface;
use function DI\factory;

class SysLogFactory {

    private const DEFAULT_LOG_DIR = MEOWBASE_DATA_PATH.'/log';

    /**
     * Builds a SysLog from Config Log settings: path, level, options, enable, and trace flags.
     * Accepts either options or option as the KLogger options array.
     */
    public static function createFromConfig(Config $config): SysLog {
        $settings = $config->getConfigByName("Log");

        $path = (string)($settings['path'] ?? self::DEFAULT_LOG_DIR);
        $level = (string)($settings['level'] ?? SysLog::DEBUG);

        $options = [];
        if (isset($settings['options']) && is_array($settings['options'])) {
            $options = $settings['options'];
        } elseif (isset($settings['option']) && is_array($settings['option'])) {
            $options = $settings['option'];
        }

        $log = new SysLog($path, $level, $options);

        $log->enable = (bool)($settings['enable'] ?? $log->enable);
        $log->fullStack = (bool)($settings['fullStack'] ?? $log->fullStack);
        $log->depth = (int)($settings['depth'] ?? $log->depth);
        $log->lineBreak = (bool)($settings['lineBreak'] ?? $log->lineBreak);
        $log->backTrace = (bool)($settings['backTrace'] ?? $log->backTrace);
        return $log;
    }

    /**
     * Binds SysLog in $container so it is built from Config.
     */
    public static function registerContainerBindings(Container $container): void {
        $container->bind(
            SysLog::class,
            /**
             * Resolves SysLog from the container Config.
             */
            static fn (ContainerInterface $c): SysLog => self::createFromConfig($c->get(Config::class))
        );
    }

    /**
     * Definitions that read log settings from Config::$data when resolved
     * (after Config::initialize() and Config::loadConfig()).
     *
     * @return array<string, mixed>
     */
    public static function getDefinitionsFromContainer(): array {
        return [
            SysLog::class => factory(
                /**
                 * Resolves SysLog from the container Config.
                 */
                function (ContainerInterface $c): SysLog {
                    return self::createFromConfig($c->get(Config::class));
                }
            ),
        ];
    }
}
