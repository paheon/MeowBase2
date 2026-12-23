<?php
/**
 * QueueFactory.php - Build transport, dispatcher, receiver, and worker
 *
 * resolveDriverType() maps aliases (apcu -> shm). createTransport() instantiates
 * Memory, File, APCu, Memcached, Redis, or Socket transports from Config
 * Queue.driverList. createWorker() builds QueueWorker and registers handlers
 * from Queue.handler config. Container bindings expose dispatcher/receiver/worker.
 * Missing extension or invalid DSN throws - no silent fallback.
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2\Queue
 */
declare(strict_types=1);

namespace Paheon\MeowBase2\Queue;

use Paheon\MeowBase2\Config;
use Paheon\MeowBase2\Container;
use Paheon\MeowBase2\ProcessPool\ProcessPool;
use Paheon\MeowBase2\Queue\Transport\ApcuQueueTransport;
use Paheon\MeowBase2\Queue\Transport\FileQueueTransport;
use Paheon\MeowBase2\Queue\Transport\MemoryQueueTransport;
use Paheon\MeowBase2\Queue\Transport\MemcachedQueueTransport;
use Paheon\MeowBase2\Queue\Transport\QueueTransportInterface;
use Paheon\MeowBase2\Queue\Transport\RedisQueueTransport;
use Paheon\MeowBase2\Queue\Transport\SocketQueueTransport;
use Paheon\MeowBase2\SysLog\SysLog;
use Paheon\MeowBase2\Trait\ErrorCtrl;
use InvalidArgumentException;
use Psr\Container\ContainerInterface;
use function DI\factory;

class QueueFactory {

    use ErrorCtrl;

    public const ERR_UNSUPPORTED_TYPE = 1;
    public const ERR_SYSLOG = 2;
    public const ERR_CONTAINER = 3;
    public const ERR_HANDLER_CLASS = 4;
    public const ERR_NOT_SERVICE = 5;
    public const ERR_HANDLER_INTERFACE = 6;

    public const DRIVER_MEMORY = 'memory';
    public const DRIVER_FILE = 'file';
    public const DRIVER_SHM = 'shm';
    public const DRIVER_MEMCACHED = 'memcached';
    public const DRIVER_REDIS = 'redis';
    public const DRIVER_SOCKET = 'socket';

    /**
     * Normalize a queue driver name to a known type. Maps the `apcu` alias to
     * `shm`. Throws InvalidArgumentException when the type is not supported.
     */
    public static function resolveDriverType(string $type): string {
        $helper = new self();
        $helper->exceptionClass = InvalidArgumentException::class;
        $helper->useException = true;

        $normalized = strtolower(trim($type));
        if ($normalized === 'apcu') {
            $normalized = self::DRIVER_SHM;
        }

        $known = [
            self::DRIVER_MEMORY,
            self::DRIVER_FILE,
            self::DRIVER_SHM,
            self::DRIVER_MEMCACHED,
            self::DRIVER_REDIS,
            self::DRIVER_SOCKET,
        ];
        if (!in_array($normalized, $known, true)) {
            $helper->lastError = "Unsupported queue type \"{$type}\". Use: " . implode('|', $known) . '|apcu';
            $helper->throwException($helper->lastError, self::ERR_UNSUPPORTED_TYPE);
            return self::DRIVER_MEMORY;
        }

        return $normalized;
    }

    /**
     * Instantiate the transport named by `$queueConfig['driver']` (default memory).
     * Applies a non-memory driver apiKey when the transport supports it, then
     * calls init(). Missing extensions or invalid DSN throw; there is no fallback.
     *
     * @param array<string, mixed> $queueConfig
     */
    public static function createTransport(array $queueConfig): QueueTransportInterface {
        $driver = self::resolveDriverType((string)($queueConfig['driver'] ?? self::DRIVER_MEMORY));
        $driverList = $queueConfig['driverList'] ?? [];

        $transport = match ($driver) {
            self::DRIVER_MEMORY => new MemoryQueueTransport(),
            self::DRIVER_FILE => new FileQueueTransport(
                (string)(($driverList[self::DRIVER_FILE]['path'] ?? '') ?: (defined('MEOWBASE_DATA_PATH')
                    ? MEOWBASE_DATA_PATH . '/queue'
                    : sys_get_temp_dir() . '/meowbase-queue'))
            ),
            self::DRIVER_SHM => new ApcuQueueTransport(
                (array)($driverList[self::DRIVER_SHM] ?? [])
            ),
            self::DRIVER_REDIS => new RedisQueueTransport(
                (array)($driverList[self::DRIVER_REDIS] ?? [])
            ),
            self::DRIVER_MEMCACHED => new MemcachedQueueTransport(
                (array)($driverList[self::DRIVER_MEMCACHED] ?? [])
            ),
            self::DRIVER_SOCKET => new SocketQueueTransport(
                (array)($driverList[self::DRIVER_SOCKET] ?? [])
            ),
        };
        if ($driver !== self::DRIVER_MEMORY) {
            $apiKey = (string)(($driverList[$driver]['apiKey'] ?? ''));
            if (method_exists($transport, 'setApiKey')) {
                $transport->setApiKey($apiKey);
            }
        }
        $transport->init();

        return $transport;
    }

    /**
     * Build a QueueDispatcher, creating a transport from config when none is given.
     * Uses `defaultRetry` from config (0 when omitted).
     *
     * @param array<string, mixed> $queueConfig
     */
    public static function createDispatcher(array $queueConfig, ?QueueTransportInterface $transport = null): QueueDispatcher {
        $transport ??= self::createTransport($queueConfig);
        $defaultRetry = (int)($queueConfig['defaultRetry'] ?? 0);

        return new QueueDispatcher($transport, $defaultRetry);
    }

    /**
     * Build a QueueWorker and register handlers declared in Queue config.
     * Creates a transport from config when none is given.
     *
     * @param array<string, mixed> $queueConfig
     */
    public static function createWorker(
        array $queueConfig,
        ?QueueTransportInterface $transport = null,
        ?ContainerInterface $container = null,
        ?SysLog $logger = null,
        array $handlers = [],
    ): QueueWorker {
        $transport ??= self::createTransport($queueConfig);

        $worker = new QueueWorker($transport, $container, $logger, $handlers);
        self::registerHandlersFromConfig($worker, $queueConfig, $container);

        return $worker;
    }

    /**
     * Register worker handlers declared in Queue config (`handler` key).
     *
     * Each entry maps job type => handler class or Container service id.
     * Optional array form: ['class' => FQCN] or ['service' => 'bindingId'].
     *
     * @param array<string, mixed> $queueConfig
     */
    public static function registerHandlersFromConfig(
        QueueWorker $worker,
        array $queueConfig,
        ?ContainerInterface $container = null,
    ): void {
        $handlers = $queueConfig['handler'] ?? [];
        if (!is_array($handlers) || $handlers === []) {
            return;
        }

        if ($container === null) {
            $helper = new self();
            $helper->exceptionClass = InvalidArgumentException::class;
            $helper->useException = true;
            $helper->lastError = 'Queue handler config requires a Container to resolve handlers';
            $helper->throwException($helper->lastError, self::ERR_CONTAINER);
            return;
        }

        foreach ($handlers as $type => $spec) {
            $type = trim((string)$type);
            if ($type === '') {
                continue;
            }

            $worker->registerHandler($type, self::resolveConfiguredHandler($spec, $container));
        }
    }

    /**
     * Resolve a config handler spec to a container service or class instance.
     * The result must implement QueueEnvelopeHandlerInterface or be callable.
     *
     * @return QueueEnvelopeHandlerInterface|callable(QueueEnvelope):(?array)
     */
    protected static function resolveConfiguredHandler(mixed $spec, ContainerInterface $container): QueueEnvelopeHandlerInterface|callable {
        $helper = new self();
        $helper->exceptionClass = InvalidArgumentException::class;
        $helper->useException = true;

        $serviceId = self::normalizeHandlerSpec($spec);
        if ($serviceId === '') {
            $helper->lastError = 'Queue handler entry must specify a class or Container service id';
            $helper->throwException($helper->lastError, self::ERR_HANDLER_CLASS);
            return static fn (): array => [];
        }

        if ($container->has($serviceId)) {
            $handler = $container->get($serviceId);
        } elseif (class_exists($serviceId) && method_exists($container, 'make')) {
            /** @var callable $make */
            $make = [$container, 'make'];
            $handler = $make($serviceId);
        } else {
            $helper->lastError = "Queue handler \"{$serviceId}\" is not a Container service or class";
            $helper->throwException($helper->lastError, self::ERR_NOT_SERVICE);
            return static fn (): array => [];
        }

        if (!$handler instanceof QueueEnvelopeHandlerInterface && !is_callable($handler)) {
            $helper->lastError = "Queue handler \"{$serviceId}\" must implement "
                . QueueEnvelopeHandlerInterface::class . ' or be callable';
            $helper->throwException($helper->lastError, self::ERR_HANDLER_INTERFACE);
            return static fn (): array => [];
        }

        return $handler;
    }

    /**
     * Extract a class name or Container service id from a handler config entry.
     * Accepts a string, or an array with `class` or `service`. Returns empty when
     * the spec cannot be interpreted.
     */
    protected static function normalizeHandlerSpec(mixed $spec): string {
        if (is_string($spec)) {
            return trim($spec);
        }

        if (is_array($spec)) {
            return trim((string)($spec['class'] ?? $spec['service'] ?? ''));
        }

        return '';
    }

    /**
     * Build a QueueReceiver, creating transport and worker from config when omitted.
     *
     * @param array<string, mixed> $queueConfig
     */
    public static function createReceiver(
        array $queueConfig,
        ?QueueTransportInterface $transport = null,
        ?QueueWorker $worker = null,
        ?ContainerInterface $container = null,
        ?SysLog $logger = null,
    ): QueueReceiver {
        $transport ??= self::createTransport($queueConfig);
        $worker ??= self::createWorker($queueConfig, $transport, $container, $logger);

        return new QueueReceiver($transport, $worker);
    }

    /**
     * Create a transport from the Config `Queue` section (empty array if missing).
     */
    public static function createTransportFromConfig(Config $config): QueueTransportInterface {
        return self::createTransport($config->data['Queue'] ?? []);
    }

    /**
     * Create a dispatcher from Config `Queue` using the given transport.
     */
    public static function createDispatcherFromConfig(
        Config $config,
        QueueTransportInterface $transport,
    ): QueueDispatcher {
        return self::createDispatcher($config->data['Queue'] ?? [], $transport);
    }

    /**
     * Create a worker from Config `Queue`, registering configured handlers via the container.
     */
    public static function createWorkerFromConfig(
        Config $config,
        QueueTransportInterface $transport,
        ContainerInterface $container,
        ?SysLog $logger = null,
    ): QueueWorker {
        return self::createWorker($config->data['Queue'] ?? [], $transport, $container, $logger);
    }

    /**
     * Create a receiver from Config `Queue` using the given transport and worker.
     */
    public static function createReceiverFromConfig(
        Config $config,
        QueueTransportInterface $transport,
        QueueWorker $worker,
    ): QueueReceiver {
        return self::createReceiver($config->data['Queue'] ?? [], $transport, $worker);
    }

    /**
     * Build a ProcessPool of queue workers from config workerMin/workerMax/idleSleep.
     * Passes `--type` and optional `--sleep` to child scripts. Requires SysLog;
     * throws when it is missing (a temp logger is assigned only if throw is disabled).
     *
     * @param array<string, mixed> $queueConfig
     */
    public static function createProcessPool(
        array $queueConfig,
        string $scriptPath,
        ?string $phpBinary = null,
        ?SysLog $log = null,
        bool $logChildOutput = false,
    ): ProcessPool {
        $workerMin = (int)($queueConfig['workerMin'] ?? ($queueConfig['workers'] ?? 1));
        $workerMax = (int)($queueConfig['workerMax'] ?? 10);
        $workerMin = max(1, $workerMin);
        $workerMax = max($workerMin, $workerMax);
        $idleSleep = (int)($queueConfig['idleSleep'] ?? 1);
        $driver = self::resolveDriverType((string)($queueConfig['driver'] ?? self::DRIVER_MEMORY));
        $args = ['--type=' . $driver];
        if ($idleSleep > 0) {
            $args[] = '--sleep=' . $idleSleep;
        }
        if ($log === null) {
            $helper = new self();
            $helper->exceptionClass = InvalidArgumentException::class;
            $helper->useException = true;
            $helper->lastError = 'SysLog is required to create ProcessPool';
            $helper->throwException($helper->lastError, self::ERR_SYSLOG);
            $log = new SysLog(sys_get_temp_dir(), SysLog::ERROR);
        }
        return new ProcessPool(
            $log,
            $phpBinary ?? PHP_BINARY,
            $scriptPath,
            $workerMin,
            $workerMax,
            $args,
            ProcessPool::DEFAULT_WORKER_FLAG,
            1,
            $logChildOutput,
        );
    }

    /**
     * Register singleton container bindings for transport, dispatcher, worker, and receiver.
     * Each binding is created from Config `Queue` when first resolved.
     */
    public static function registerContainerBindings(Container $container): void {
        $container->singleton(
            QueueTransportInterface::class,
            static fn (ContainerInterface $c): QueueTransportInterface => self::createTransportFromConfig(
                $c->get(Config::class)
            )
        );

        $container->singleton(
            QueueDispatcher::class,
            static function (ContainerInterface $c): QueueDispatcher {
                return self::createDispatcherFromConfig(
                    $c->get(Config::class),
                    $c->get(QueueTransportInterface::class)
                );
            }
        );

        $container->singleton(
            QueueWorker::class,
            static function (ContainerInterface $c): QueueWorker {
                $logger = $c->has(SysLog::class) ? $c->get(SysLog::class) : null;

                return self::createWorkerFromConfig(
                    $c->get(Config::class),
                    $c->get(QueueTransportInterface::class),
                    $c,
                    $logger instanceof SysLog ? $logger : null,
                );
            }
        );

        $container->singleton(
            QueueReceiver::class,
            static function (ContainerInterface $c): QueueReceiver {
                return self::createReceiverFromConfig(
                    $c->get(Config::class),
                    $c->get(QueueTransportInterface::class),
                    $c->get(QueueWorker::class)
                );
            }
        );
    }

    /**
     * Return PHP-DI factory definitions for transport, dispatcher, worker, and receiver.
     *
     * @return array<string, mixed>
     */
    public static function getDefinitionsFromContainer(): array {
        return [
            QueueTransportInterface::class => factory(
                static fn (ContainerInterface $c): QueueTransportInterface => self::createTransportFromConfig(
                    $c->get(Config::class)
                )
            ),
            QueueDispatcher::class => factory(
                static function (ContainerInterface $c): QueueDispatcher {
                    return self::createDispatcherFromConfig(
                        $c->get(Config::class),
                        $c->get(QueueTransportInterface::class)
                    );
                }
            ),
            QueueWorker::class => factory(
                static function (ContainerInterface $c): QueueWorker {
                    $logger = $c->has(SysLog::class) ? $c->get(SysLog::class) : null;

                    return self::createWorkerFromConfig(
                        $c->get(Config::class),
                        $c->get(QueueTransportInterface::class),
                        $c,
                        $logger instanceof SysLog ? $logger : null,
                    );
                }
            ),
            QueueReceiver::class => factory(
                static function (ContainerInterface $c): QueueReceiver {
                    return self::createReceiverFromConfig(
                        $c->get(Config::class),
                        $c->get(QueueTransportInterface::class),
                        $c->get(QueueWorker::class)
                    );
                }
            ),
        ];
    }
}
