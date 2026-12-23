<?php
/**
 * CachedDBFactory.php - Create CachedDBCSV or CachedDBSQL from config
 *
 * Picks csv vs mysql/pgsql from a named Config CachedDB connection, injects
 * Cache and SysLog, and registers container bindings. Application code should
 * resolve CachedDBInterface from the container rather than new-ing engines.
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2\CachedDB
 */
namespace Paheon\MeowBase2\CachedDB;

use InvalidArgumentException;
use Medoo\Medoo;
use Paheon\MeowBase2\Cache\Cache;
use Paheon\MeowBase2\Config;
use Paheon\MeowBase2\Container;
use Paheon\MeowBase2\SysLog\SysLog;
use Psr\Container\ContainerInterface;
use function DI\factory;

class CachedDBFactory {

    public const ENGINE_SQL = 'sql';
    public const ENGINE_CSV = 'csv';

    private const DEFAULT_DATA_PATH = './meow-data';

    /**
     * Reads CachedDB (or legacy db) settings from Config and builds the engine via create().
     */
    public static function createFromConfig(Config $config, Cache $cache, SysLog $log): CachedDBInterface {
        return self::create(self::getSettings($config), $cache, $log);
    }

    /**
     * Builds CachedDBCSV or CachedDBSQL from $settings['engine'] (default sql),
     * then applies enableCache/enableLog/enableTrace flags. Unknown engines throw.
     *
     * @param array<string, mixed> $settings
     */
    public static function create(array $settings, Cache $cache, SysLog $log): CachedDBInterface {
        $engine = strtolower((string)($settings['engine'] ?? self::ENGINE_SQL));

        $db = match ($engine) {
            self::ENGINE_CSV => self::createCsv($settings, $cache, $log),
            self::ENGINE_SQL => self::createSql($settings, $cache, $log),
            default => throw new InvalidArgumentException("Unsupported CachedDB engine: $engine"),
        };

        self::applyFlags($db, $settings);

        return $db;
    }

    /**
     * Registers CachedDBInterface as a container singleton that calls createFromConfig().
     */
    public static function registerContainerBindings(Container $container): void {
        $container->singleton(
            CachedDBInterface::class,
            static fn (ContainerInterface $c): CachedDBInterface => self::createFromConfig(
                $c->get(Config::class),
                $c->get(Cache::class),
                $c->get(SysLog::class),
            )
        );
    }

    /**
     * Returns PHP-DI definitions that resolve CachedDBInterface from Config, Cache, and SysLog.
     *
     * @return array<string, mixed>
     */
    public static function getDefinitionsFromContainer(): array {
        return [
            CachedDBInterface::class => factory(
                static fn (ContainerInterface $c): CachedDBInterface => self::createFromConfig(
                    $c->get(Config::class),
                    $c->get(Cache::class),
                    $c->get(SysLog::class),
                )
            ),
        ];
    }

    /**
     * Returns the CachedDB config section, or the legacy "db" section when CachedDB is empty.
     *
     * @return array<string, mixed>
     */
    private static function getSettings(Config $config): array {
        $settings = $config->getConfigByName('CachedDB');
        if ($settings !== []) {
            return $settings;
        }

        return $config->getConfigByName('db');
    }

    /**
     * Builds CachedDBCSV from csv.path/file (or a default under MEOWBASE_DATA_PATH)
     * and an optional header list.
     *
     * @param array<string, mixed> $settings
     */
    private static function createCsv(array $settings, Cache $cache, SysLog $log): CachedDBCSV {
        $csvConfig = is_array($settings['csv'] ?? null) ? $settings['csv'] : $settings;
        $dataPath = defined('MEOWBASE_DATA_PATH') ? MEOWBASE_DATA_PATH : self::DEFAULT_DATA_PATH;
        $path = (string)($csvConfig['path'] ?? $csvConfig['file'] ?? $dataPath . '/db/default.csv');
        $header = isset($csvConfig['header']) && is_array($csvConfig['header']) ? $csvConfig['header'] : null;

        return new CachedDBCSV($cache, $log, $path, $header);
    }

    /**
     * Builds CachedDBSQL from settings['sql'] or settings['medoo'] passed to Medoo.
     * Throws InvalidArgumentException when that config array is missing or empty.
     *
     * @param array<string, mixed> $settings
     */
    private static function createSql(array $settings, Cache $cache, SysLog $log): CachedDBSQL {
        $sqlConfig = $settings['sql'] ?? $settings['medoo'] ?? null;
        if (!is_array($sqlConfig) || $sqlConfig === []) {
            throw new InvalidArgumentException('CachedDB sql configuration is required for sql engine');
        }

        return new CachedDBSQL(new Medoo($sqlConfig), $cache, $log);
    }

    /**
     * Copies enableCache, enableLog, and enableTrace from $settings onto CSV or SQL engines.
     * Other implementations are left unchanged.
     *
     * @param array<string, mixed> $settings
     */
    private static function applyFlags(CachedDBInterface $db, array $settings): void {
        if (!$db instanceof CachedDBCSV && !$db instanceof CachedDBSQL) {
            return;
        }

        if (array_key_exists('enableCache', $settings)) {
            $db->enableCache = (bool)$settings['enableCache'];
        }
        if (array_key_exists('enableLog', $settings)) {
            $db->enableLog = (bool)$settings['enableLog'];
        }
        if (array_key_exists('enableTrace', $settings)) {
            $db->enableTrace = (bool)$settings['enableTrace'];
        }
    }
}
