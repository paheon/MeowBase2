<?php
/**
 * Container.php - PHP-DI container with MeowBase2 service definitions
 *
 * Extends DI\Container. Registers Config, MeowBase, Profiler, and SysLog at
 * construction. Cache, CachedDB, Mailer, MailBox, and Queue factories load on
 * the first get() or make(). Supports extra constructor definitions and
 * transient (non-shared) bindings so tests can bind() a fresh instance per
 * get(). invalidateServiceEntries() is called when Config is reloaded during
 * MeowBase construction so stale cached entries are not reused.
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
use Paheon\MeowBase2\Mail\MailBox;
use Paheon\MeowBase2\Mail\MailBoxFactory;
use Paheon\MeowBase2\Mail\Mailer;
use Paheon\MeowBase2\Mail\MailerFactory;
use Paheon\MeowBase2\Queue\QueueDispatcher;
use Paheon\MeowBase2\Queue\QueueFactory;
use Paheon\MeowBase2\Queue\QueueReceiver;
use Paheon\MeowBase2\Queue\QueueWorker;
use Paheon\MeowBase2\Queue\Transport\QueueTransportInterface;

class Container extends DiContainer {

    /** @var array<string, true> Entry IDs resolved fresh on each {@see get()} (bind). */
    private array $transientBindings = [];

    /**
     * Service id => factory group. The group file loads on the first get() or make()
     * of an id that the caller did not already define.
     *
     * @var array<string, string>
     */
    private array $lazyGroups = [
        Cache::class => 'cache',
        CachedDBInterface::class => 'cachedDb',
        Mailer::class => 'mailer',
        MailBox::class => 'mailbox',
        QueueTransportInterface::class => 'queue',
        QueueDispatcher::class => 'queue',
        QueueWorker::class => 'queue',
        QueueReceiver::class => 'queue',
    ];

    /** @var array<string, true> Factory groups whose registerContainerBindings() has run. */
    private array $lazyReady = [];

    /** @var array<string, true> Ids supplied by the caller. Lazy registration must not replace them. */
    private array $userDefined = [];

    private bool $registeringDefaults = false;

    private bool $applyingLazyDefaults = false;

    /**
     * Builds an empty PHP-DI container, registers Config, MeowBase, Profiler, and SysLog, then applies $extraDefinitions.
     * Extra entries are stored with set() and marked as caller-supplied so lazy factories will not replace them.
     *
     * @param array<string, mixed> $extraDefinitions Additional or overriding definitions (merged after defaults).
     */
    public function __construct(array $extraDefinitions = []) {
        parent::__construct([]);
        $this->registeringDefaults = true;
        try {
            $this->registerDefaults();
        } finally {
            $this->registeringDefaults = false;
        }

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
        if ($this->applyingLazyDefaults && isset($this->userDefined[$abstract])) {
            return;
        }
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
        if ($this->applyingLazyDefaults && isset($this->userDefined[$abstract])) {
            return;
        }
        $this->transientBindings[$abstract] = true;
        $this->applyDefinition($abstract, $concrete, transient: true);
    }

    /**
     * Resolves a service by id, loading its lazy factory group on first use.
     * Transient bindings always go through make() and return a new instance; other ids use the shared PHP-DI cache.
     *
     * @param string $id Service id, usually a class name.
     * @return mixed The resolved service.
     */
    public function get(string $id): mixed {
        $this->registerLazy($id);
        if (isset($this->transientBindings[$id])) {
            return $this->make($id);
        }

        return parent::get($id);
    }

    /**
     * Builds a new instance of $name without using the shared cache, after loading any lazy factory group.
     *
     * @param string $name Service or class name.
     * @param array<string, mixed> $parameters Constructor arguments forwarded to PHP-DI.
     * @return mixed The newly created instance.
     */
    public function make(string $name, array $parameters = []): mixed {
        $this->registerLazy($name);
        return parent::make($name, $parameters);
    }

    /**
     * Reports whether $id can be resolved.
     * Returns true for a deferred factory id that has not been loaded yet and was not supplied by the caller,
     * even before that factory is registered.
     *
     * @param string $id Service id.
     * @return bool True when get() can resolve the id.
     */
    public function has(string $id): bool {
        $group = $this->lazyGroups[$id] ?? null;
        if (
            $group !== null
            && !isset($this->userDefined[$id])
            && !isset($this->lazyReady[$group])
        ) {
            return true;
        }

        return parent::has($id);
    }

    /**
     * Stores a PHP-DI definition or value under $name.
     * When this is not default or lazy registration, marks the id as caller-supplied so later lazy factories leave it alone.
     *
     * @param string $name Service id.
     * @param mixed $value Definition, factory, or instance.
     */
    public function set(string $name, mixed $value): void {
        parent::set($name, $value);
        if (!$this->registeringDefaults && !$this->applyingLazyDefaults) {
            $this->userDefined[$name] = true;
        }
    }

    /**
     * Returns the full default PHP-DI definition map, including Cache, CachedDB, Mail, and Queue factories.
     * MeowBase is built from this Container plus Config; a foreign container throws InvalidArgumentException.
     *
     * @return array<string, mixed>
     */
    public static function getDefinitions(): array {
        return [
            Config::class => create(Config::class),
            MeowBase::class => factory(
                /**
                 * Builds MeowBase from this Container and Config. Throws InvalidArgumentException if PHP-DI injects a different container.
                 *
                 * @param ContainerInterface $c Active container.
                 * @return MeowBase New framework hub.
                 */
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

    /**
     * Returns this container instance.
     *
     * @return self This Container.
     */
    public function getContainer(): self {
        return $this;
    }

    /**
     * Registers the services needed at construction: Config, MeowBase, Profiler, and SysLog.
     * Cache, CachedDB, Mail, and Queue stay deferred until the first get() or make().
     */
    private function registerDefaults(): void {
        $this->singleton(Config::class);
        $this->singleton(
            MeowBase::class,
            /**
             * Builds MeowBase from this Container and Config. Throws InvalidArgumentException if PHP-DI injects a different container.
             *
             * @param ContainerInterface $c Active container.
             * @return MeowBase New framework hub.
             */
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
    }

    /**
     * Load one deferred factory group. A caller-supplied id in that group is left in place.
     */
    private function registerLazy(string $id): void {
        $group = $this->lazyGroups[$id] ?? null;
        if ($group === null || isset($this->lazyReady[$group]) || isset($this->userDefined[$id])) {
            return;
        }

        $this->lazyReady[$group] = true;
        $this->applyingLazyDefaults = true;
        try {
            $this->registerLazyGroup($group);
        } finally {
            $this->applyingLazyDefaults = false;
        }
    }

    /**
     * Calls the factory that binds one deferred service group onto this container.
     * Throws InvalidArgumentException when $group is not a known lazy group name.
     *
     * @param string $group One of cache, cachedDb, mailer, mailbox, or queue.
     */
    private function registerLazyGroup(string $group): void {
        match ($group) {
            'cache' => CacheFactory::registerContainerBindings($this),
            'cachedDb' => CachedDBFactory::registerContainerBindings($this),
            'mailer' => MailerFactory::registerContainerBindings($this),
            'mailbox' => MailBoxFactory::registerContainerBindings($this),
            'queue' => QueueFactory::registerContainerBindings($this),
            default => throw new InvalidArgumentException('Unknown lazy service group: ' . $group),
        };
    }

    /**
     * Writes a singleton or transient definition for $abstract.
     * Null $concrete autowires the abstract class; a class name autowires that class; a callable becomes a factory.
     * Transient bindings also drop any previously resolved shared instance.
     *
     * @param string $abstract Service id.
     * @param mixed $concrete Class name, factory, PHP-DI helper, or raw definition.
     * @param bool $transient True to resolve a new instance on each get().
     */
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
