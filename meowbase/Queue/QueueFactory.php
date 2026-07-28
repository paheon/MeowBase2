<?php
/**
 * QueueFactory - Build queue transport / dispatcher / receiver / worker from config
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
use Paheon\MeowBase2\SysLog\SysLog;
use InvalidArgumentException;
use Psr\Container\ContainerInterface;
use function DI\factory;

class QueueFactory {

    public const DRIVER_MEMORY = 'memory';
    public const DRIVER_FILE = 'file';
    // Reserved for future transports:
    public const DRIVER_REDIS = 'redis';

    /**
     * @param array<string, mixed> $queueConfig
     */
    public static function createTransport(array $queueConfig): QueueTransportInterface {
        $driver = (string)($queueConfig['driver'] ?? self::DRIVER_MEMORY);
        $driverList = $queueConfig['driverList'] ?? [];

        $transport = match ($driver) {
            self::DRIVER_MEMORY => new MemoryQueueTransport(),
            self::DRIVER_FILE => new FileQueueTransport(
                (string)(($driverList[self::DRIVER_FILE]['path'] ?? '') ?: (defined('MEOWBASE_DATA_PATH')
                    ? MEOWBASE_DATA_PATH . '/queue'
                    : sys_get_temp_dir() . '/meowbase-queue'))
            ),
            default => throw new InvalidArgumentException(
                "Unsupported queue driver \"{$driver}\". Implement QueueTransportInterface and extend QueueFactory."
            ),
        };
        $transport->init();

        return $transport;
    }

    /**
     * @param array<string, mixed> $queueConfig
     */
    public static function createDispatcher(array $queueConfig, ?QueueTransportInterface $transport = null): QueueDispatcher {
        $transport ??= self::createTransport($queueConfig);
        $defaultRetry = (int)($queueConfig['defaultRetry'] ?? 0);

        return new QueueDispatcher($transport, $defaultRetry);
    }

    /**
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

        return new QueueWorker($transport, $container, $logger, $handlers);
    }

    /**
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

    public static function createTransportFromConfig(Config $config): QueueTransportInterface {
        return self::createTransport($config->data['Queue'] ?? []);
    }

    public static function createDispatcherFromConfig(
        Config $config,
        QueueTransportInterface $transport,
    ): QueueDispatcher {
        return self::createDispatcher($config->data['Queue'] ?? [], $transport);
    }

    public static function createWorkerFromConfig(
        Config $config,
        QueueTransportInterface $transport,
        ContainerInterface $container,
        ?SysLog $logger = null,
    ): QueueWorker {
        return self::createWorker($config->data['Queue'] ?? [], $transport, $container, $logger);
    }

    public static function createReceiverFromConfig(
        Config $config,
        QueueTransportInterface $transport,
        QueueWorker $worker,
    ): QueueReceiver {
        return self::createReceiver($config->data['Queue'] ?? [], $transport, $worker);
    }

    /**
     * @param array<string, mixed> $queueConfig
     */
    public static function createProcessPool(
        array $queueConfig,
        string $scriptPath,
        ?string $phpBinary = null,
    ): QueueProcessPool {
        $workers = (int)($queueConfig['workers'] ?? 1);
        $idleSleep = (int)($queueConfig['idleSleep'] ?? 1);
        $args = [];
        if ($idleSleep > 0) {
            $args[] = '--sleep=' . $idleSleep;
        }
        return new QueueProcessPool(
            $phpBinary ?? PHP_BINARY,
            $scriptPath,
            $workers,
            $args
        );
    }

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
