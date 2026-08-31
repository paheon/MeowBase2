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

    public static function createFromConfig(Config $config, ?QueueDispatcher $dispatcher = null): Mailer {
        $mailer = new Mailer(self::buildMailerConfig($config));
        if ($dispatcher !== null) {
            $mailer->setDispatcher($dispatcher);
        }

        return $mailer;
    }

    /**
     * @deprecated Register `mail.send` in Config Queue.handler instead.
     */
    public static function registerQueueHandlers(QueueWorker $worker, ContainerInterface $container): void {
        $worker->registerHandler(
            Mailer::QUEUE_TYPE_SEND,
            new MailSendHandler($container->get(MeowBase::class))
        );
    }

    public static function registerContainerBindings(Container $container): void {
        $container->bind(
            Mailer::class,
            static function (ContainerInterface $c): Mailer {
                $dispatcher = $c->has(QueueDispatcher::class) ? $c->get(QueueDispatcher::class) : null;

                return self::createFromConfig($c->get(Config::class), $dispatcher);
            }
        );
    }

    /**
     * @return array<string, mixed>
     */
    public static function getDefinitionsFromContainer(): array {
        return [
            Mailer::class => factory(
                function (ContainerInterface $c): Mailer {
                    $dispatcher = $c->has(QueueDispatcher::class) ? $c->get(QueueDispatcher::class) : null;

                    return self::createFromConfig($c->get(Config::class), $dispatcher);
                }
            ),
        ];
    }
}
