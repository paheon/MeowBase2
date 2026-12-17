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

    public function get(string $id): mixed {
        $this->registerLazy($id);
        if (isset($this->transientBindings[$id])) {
            return $this->make($id);
        }

        return parent::get($id);
    }

    public function make(string $name, array $parameters = []): mixed {
        $this->registerLazy($name);
        return parent::make($name, $parameters);
    }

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

    public function set(string $name, mixed $value): void {
        parent::set($name, $value);
        if (!$this->registeringDefaults && !$this->applyingLazyDefaults) {
            $this->userDefined[$name] = true;
        }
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
