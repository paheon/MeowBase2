<?php
/**
 * ProfilerFactory.php - Build Profiler or ProfilerFile from Config
 *
 * Reads Config Profiler.driver (memory|file), enable, and file paths; registers
 * ProfilerInterface in the container. Application code should resolve the
 * interface, not a concrete class.
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2\Profiler
 */
namespace Paheon\MeowBase2\Profiler;

use Paheon\MeowBase2\Config;
use Paheon\MeowBase2\Container;
use Psr\Container\ContainerInterface;
use function DI\factory;

class ProfilerFactory {

    protected array $setting;

    /**
     * Stores profiler settings used by the create methods (enable, recSysTime, driver, and file paths).
     */
    public function __construct(array $setting = []) {
        $this->setting = $setting;
    }

    /**
     * Builds an in-memory Profiler from the stored enable and recSysTime flags.
     */
    public function createProfiler() : Profiler {
        $enable = (bool)($this->setting["enable"] ?? false);
        $recSysTime = (bool)($this->setting["recSysTime"] ?? true);

        return new Profiler($enable, $recSysTime);
    }

    /**
     * Builds a file-backed ProfilerFile using stored recordFile, reportFile, enable, and recSysTime, with default log paths when omitted.
     */
    public function createProfilerFile() : ProfilerFile {
        $recordFile = (string)($this->setting["recordFile"] ?? "./meow-data/log/profiler.record.log");
        $reportFile = (string)($this->setting["reportFile"] ?? "./meow-data/log/profiler.report.log");
        $enable = (bool)($this->setting["enable"] ?? false);
        $recSysTime = (bool)($this->setting["recSysTime"] ?? true);

        return new ProfilerFile($recordFile, $reportFile, $enable, $recSysTime);
    }

    /**
     * Returns ProfilerFile when driver is file; otherwise returns the in-memory Profiler.
     */
    public function createDefaultProfiler() : ProfilerInterface {
        $driver = strtolower((string)($this->setting["driver"] ?? "memory"));
        if ($driver === "file") {
            return $this->createProfilerFile();
        }
        return $this->createProfiler();
    }

    /**
     * Returns PHP-DI factories for Profiler, ProfilerFile, and ProfilerInterface using $setting.
     */
    public static function getDefinitions(array $setting = []) : array {
        $factory = new self($setting);

        return [
            Profiler::class => factory([$factory, "createProfiler"]),
            ProfilerFile::class => factory([$factory, "createProfilerFile"]),
            ProfilerInterface::class => factory([$factory, "createDefaultProfiler"]),
        ];
    }

    /**
     * Registers Profiler, ProfilerFile, and ProfilerInterface as singletons that read settings from Config.
     */
    public static function registerContainerBindings(Container $container): void {
        $container->singleton(
            Profiler::class,
            /**
             * Resolves the in-memory Profiler from Config.
             */
            static fn (ContainerInterface $c): Profiler => (new self(self::profilerSettingsFromContainer($c)))->createProfiler()
        );
        $container->singleton(
            ProfilerFile::class,
            /**
             * Resolves the file-backed ProfilerFile from Config.
             */
            static fn (ContainerInterface $c): ProfilerFile => (new self(self::profilerSettingsFromContainer($c)))->createProfilerFile()
        );
        $container->singleton(
            ProfilerInterface::class,
            /**
             * Resolves the default ProfilerInterface implementation from Config.
             */
            static fn (ContainerInterface $c): ProfilerInterface => (new self(self::profilerSettingsFromContainer($c)))->createDefaultProfiler()
        );
    }

    /**
     * PHP-DI definitions that read profiler settings from Config::$data at resolve time
     * (valid after Config::initialize() and Config::loadConfig()).
     */
    public static function getDefinitionsFromContainer(): array {
        return [
            Profiler::class => factory(
                /**
                 * Resolves the in-memory Profiler from Config at container resolve time.
                 */
                function (ContainerInterface $c): Profiler {
                    $settings = self::profilerSettingsFromContainer($c);

                    return (new self($settings))->createProfiler();
                }
            ),
            ProfilerFile::class => factory(
                /**
                 * Resolves the file-backed ProfilerFile from Config at container resolve time.
                 */
                function (ContainerInterface $c): ProfilerFile {
                    $settings = self::profilerSettingsFromContainer($c);

                    return (new self($settings))->createProfilerFile();
                }
            ),
            ProfilerInterface::class => factory(
                /**
                 * Resolves the default ProfilerInterface implementation from Config at container resolve time.
                 */
                function (ContainerInterface $c): ProfilerInterface {
                    $settings = self::profilerSettingsFromContainer($c);

                    return (new self($settings))->createDefaultProfiler();
                }
            ),
        ];
    }

    /**
     * Reads the Profiler config section from the container's Config instance.
     *
     * @return array<string, mixed>
     */
    private static function profilerSettingsFromContainer(ContainerInterface $c): array {
        $config = $c->get(Config::class);

        return $config->getConfigByName('Profiler');
    }
}
