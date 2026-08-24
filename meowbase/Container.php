<?php
/**
 * Container.php - PHP-DI container with MeowBase2 service definitions
 *
 * Extends DI\Container. Registers factories for Cache, CachedDB, Profiler,
 * SysLog, Mailer, MailBox, Queue, and MeowBase. Supports extra constructor
 * definitions and transient (non-shared) bindings so tests can bind() a fresh
 * instance per get(). invalidateServiceEntries() is called when Config is reloaded
 * during MeowBase construction so stale cached entries are not reused.
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2
 */
namespace Paheon\MeowBase2;

use Closure;
use InvalidArgumentException;
use Psr\Container\ContainerInterface;
use DI\Container as DiContainer;
use function DI\create;
use function DI\factory;

use Paheon\MeowBase2\Config;
use Paheon\MeowBase2\Cache\Cache;
use Paheon\MeowBase2\Cache\CacheFactory;
use Paheon\MeowBase2\CachedDB\CachedDBFactory;
use Paheon\MeowBase2\CachedDB\CachedDBInterface;
use Paheon\MeowBase2\Profiler\ProfilerFile;
use Paheon\MeowBase2\Profiler\Profiler;
use Paheon\MeowBase2\Profiler\ProfilerFactory;
use Paheon\MeowBase2\Profiler\ProfilerInterface;
use Paheon\MeowBase2\SysLog\SysLogFactory;
use Paheon\MeowBase2\Mail\MailerFactory;
use Paheon\MeowBase2\Mail\MailBoxFactory;
use Paheon\MeowBase2\Queue\QueueFactory;

class Container extends DiContainer {

    /** @var array<string, true> Entry IDs resolved fresh on each {@see get()} (bind). */
    private array $transientBindings = [];

    /**
     * @param array<string, mixed> $extraDefinitions Additional or overriding definitions (merged after defaults).
     */
    public function __construct(array $extraDefinitions = []) {
        parent::__construct([]);
        $this->registerDefaults();

        foreach ($extraDefinitions as $id => $definition) {
            $this->set((string)$id, $definition);
        }
    }

    /**
     * Register a shared instance: first {@see get()} builds and caches; later calls return the same object.
     *
     * @param class-string $abstract
     * @param class-string|callable|mixed|null $concrete Class name, factory, or PHP-DI definition helper; null = autowire $abstract.
     */
    public function singleton(string $abstract, mixed $concrete = null): void {
        unset($this->transientBindings[$abstract]);
        $this->applyDefinition($abstract, $concrete, transient: false);
    }

    /**
     * Register a transient binding: each {@see get()} resolves a new instance (via {@see make()}).
     *
     * @param class-string $abstract
     * @param class-string|callable|mixed|null $concrete Class name, factory, or PHP-DI definition helper; null = new $abstract each time.
     */
    public function bind(string $abstract, mixed $concrete = null): void {
        $this->transientBindings[$abstract] = true;
        $this->applyDefinition($abstract, $concrete, transient: true);
    }

    public function get(string $id): mixed {
        if (isset($this->transientBindings[$id])) {
            return $this->make($id);
        }

        return parent::get($id);
    }

    /**
     * @return array<string, mixed>
     */
    public static function getDefinitions(): array {
        return [
            Config::class => create(Config::class),
            MeowBase::class => factory(
                static function (ContainerInterface $c): MeowBase {
                    if (!$c instanceof self) {
                        throw new InvalidArgumentException(
                            'MeowBase must be created from ' . self::class . ' (PHP-DI injects the active container).'
                        );
                    }

                    return new MeowBase($c, $c->get(Config::class));
                }
            ),
            ...ProfilerFactory::getDefinitionsFromContainer(),
            ...SysLogFactory::getDefinitionsFromContainer(),
            ...CacheFactory::getDefinitionsFromContainer(),
            ...CachedDBFactory::getDefinitionsFromContainer(),
            ...MailerFactory::getDefinitionsFromContainer(),
            ...MailBoxFactory::getDefinitionsFromContainer(),
            ...QueueFactory::getDefinitionsFromContainer(),
        ];
    }

    /**
     * Clear cached Cache / CachedDB singletons so the next {@see get()} uses current Config::$data.
     */
    public function invalidateCacheEntries(): void {
        foreach (
            [
                Cache::class,
                CachedDBInterface::class,
            ] as $id
        ) {
            unset($this->resolvedEntries[$id]);
        }
    }

    /**
     * Clear profiler and cache singleton caches after config reload.
     */
    public function invalidateServiceEntries(): void {
        $this->invalidateProfilerEntries();
        $this->invalidateCacheEntries();
    }

    /**
     * Clear cached profiler singletons so the next {@see get()} uses current Config::$data.
     * Call after {@see Config::loadConfig()} if those services may have been resolved earlier.
     * SysLog is not cleared (bound/transient; each {@see get()} already builds from config).
     */
    public function invalidateProfilerEntries(): void {
        foreach (
            [
                ProfilerInterface::class,
                Profiler::class,
                ProfilerFile::class,
            ] as $id
        ) {
            unset($this->resolvedEntries[$id]);
        }
    }

    public function getContainer(): self {
        return $this;
    }

    private function registerDefaults(): void {
        $this->singleton(Config::class);
        $this->singleton(
            MeowBase::class,
            static function (ContainerInterface $c): MeowBase {
                if (!$c instanceof self) {
                    throw new InvalidArgumentException(
                        'MeowBase must be created from ' . self::class . ' (PHP-DI injects the active container).'
                    );
                }

                return new MeowBase($c, $c->get(Config::class));
            }
        );
        ProfilerFactory::registerContainerBindings($this);
        SysLogFactory::registerContainerBindings($this);
        CacheFactory::registerContainerBindings($this);
        CachedDBFactory::registerContainerBindings($this);
        MailerFactory::registerContainerBindings($this);
        MailBoxFactory::registerContainerBindings($this);
        QueueFactory::registerContainerBindings($this);
    }

    private function applyDefinition(string $abstract, mixed $concrete, bool $transient): void {
        if ($transient) {
            unset($this->resolvedEntries[$abstract]);
        }

        if ($concrete === null) {
            $this->set($abstract, create($abstract));
            return;
        }

        if (is_string($concrete) && class_exists($concrete)) {
            $this->set($abstract, create($concrete));
            return;
        }

        if ($concrete instanceof Closure || is_callable($concrete)) {
            $this->set($abstract, factory($concrete));
            return;
        }

        $this->set($abstract, $concrete);
    }
}
