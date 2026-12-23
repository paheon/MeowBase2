<?php
/**
 * MailerFactory.php - Build Mailer from Config and inject QueueDispatcher
 *
 * Reads Config Mail.Mailer, constructs Mailer, attaches QueueDispatcher when
 * async is enabled, and registers container bindings. Mail queue handlers are
 * registered via Config Queue.handler (see QueueFactory::registerHandlersFromConfig).
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2\Mail
 */
namespace Paheon\MeowBase2\Mail;

use Paheon\MeowBase2\Config;
use Paheon\MeowBase2\Container;
use Paheon\MeowBase2\MeowBase;
use Paheon\MeowBase2\Queue\QueueDispatcher;
use Paheon\MeowBase2\Queue\QueueWorker;
use Psr\Container\ContainerInterface;
use function DI\factory;

class MailerFactory {

    /**
     * Reads Config Mail/Mailer and fills default spoolPath and logPath when those keys are empty.
     *
     * @return array<string, mixed>
     */
    public static function buildMailerConfig(Config $config): array {
        $settings = $config->getConfigByPath('Mail/Mailer') ?? [];
        $logSettings = $config->getConfigByName('Log');
        $dataPath = $config->data !== [] && defined('MEOWBASE_DATA_PATH')
            ? MEOWBASE_DATA_PATH
            : Config::DEF_DATA_PATH;

        if (empty($settings['spoolPath'])) {
            $settings['spoolPath'] = $dataPath . '/spool';
        }
        if (empty($settings['logPath'])) {
            $settings['logPath'] = (string)($logSettings['path'] ?? $dataPath . '/log');
        }

        return $settings;
    }

    /**
     * Constructs a Mailer from Config and attaches $dispatcher when one is provided.
     */
    public static function createFromConfig(Config $config, ?QueueDispatcher $dispatcher = null): Mailer {
        $mailer = new Mailer(self::buildMailerConfig($config));
        if ($dispatcher !== null) {
            $mailer->setDispatcher($dispatcher);
        }

        return $mailer;
    }

    /**
     * QueueDispatcher is optional: Mailer still constructs when the configured
     * transport cannot connect (e.g. socket broker not running).
     */
    private static function dispatcherFromContainer(ContainerInterface $c): ?QueueDispatcher {
        if (!$c->has(QueueDispatcher::class)) {
            return null;
        }
        try {
            $dispatcher = $c->get(QueueDispatcher::class);

            return $dispatcher instanceof QueueDispatcher ? $dispatcher : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Registers a MailSendHandler on $worker for mail.send jobs, resolving MeowBase from $container.
     *
     * @deprecated Register `mail.send` in Config Queue.handler instead.
     */
    public static function registerQueueHandlers(QueueWorker $worker, ContainerInterface $container): void {
        $worker->registerHandler(
            Mailer::QUEUE_TYPE_SEND,
            new MailSendHandler($container->get(MeowBase::class))
        );
    }

    /**
     * Binds Mailer in $container so it is built from Config and an optional QueueDispatcher.
     */
    public static function registerContainerBindings(Container $container): void {
        $container->bind(
            Mailer::class,
            /**
             * Resolves Mailer from the container Config and optional QueueDispatcher.
             */
            static function (ContainerInterface $c): Mailer {
                return self::createFromConfig(
                    $c->get(Config::class),
                    self::dispatcherFromContainer($c)
                );
            }
        );
    }

    /**
     * Returns PHP-DI definitions that construct Mailer from Config and an optional QueueDispatcher.
     *
     * @return array<string, mixed>
     */
    public static function getDefinitionsFromContainer(): array {
        return [
            Mailer::class => factory(
                /**
                 * Resolves Mailer from the container Config and optional QueueDispatcher.
                 */
                function (ContainerInterface $c): Mailer {
                    return self::createFromConfig(
                        $c->get(Config::class),
                        self::dispatcherFromContainer($c)
                    );
                }
            ),
        ];
    }
}
