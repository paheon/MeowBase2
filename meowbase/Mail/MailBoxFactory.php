<?php
/**
 * MailBoxFactory.php - Build MailBox from Config
 *
 * Maps Config Mail.MailBox into Webklex PHPIMAP options (host, port, encryption,
 * credentials, fetch flags) and registers container bindings. createFromConfig()
 * is the usual entry for application and tests.
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2\Mail
 */
namespace Paheon\MeowBase2\Mail;

use Paheon\MeowBase2\Config;
use Paheon\MeowBase2\Container;
use Psr\Container\ContainerInterface;
use function DI\factory;

class MailBoxFactory {

    /** @var list<string> Account-level keys for flat MeowBase MailBox config. */
    private const ACCOUNT_KEYS = [
        'host',
        'port',
        'protocol',
        'encryption',
        'validate_cert',
        'username',
        'password',
        'authentication',
        'timeout',
        'rfc',
        'proxy',
        'extensions',
        'ssl_options',
    ];

    /**
     * Build the settings array passed to {@see MailBox} from MeowBase config.
     *
     * @return array<string, mixed>
     */
    public static function buildMailBoxConfig(Config $config): array {
        $settings = $config->getConfigByPath('Mail/MailBox') ?? [];
        $logSettings = $config->getConfigByName('Log');
        $dataPath = $config->data !== [] && defined('MEOWBASE_DATA_PATH')
            ? MEOWBASE_DATA_PATH
            : Config::DEF_DATA_PATH;

        $defaultAccount = (string)($settings['account'] ?? $settings['default'] ?? 'default');

        return [
            'account' => $defaultAccount,
            'autoConnect' => (bool)($settings['autoConnect'] ?? false),
            'exceptions' => (bool)($settings['exceptions'] ?? false),
            'logPath' => (string)($settings['logPath'] ?? ($logSettings['path'] ?? $dataPath . '/log')),
            'logPrefix' => (string)($settings['logPrefix'] ?? 'mailbox_'),
            'client' => self::buildWebklexConfig($settings),
        ];
    }

    /**
     * Convert MeowBase MailBox settings to a Webklex ClientManager config array.
     *
     * @param array<string, mixed> $settings
     * @return array<string, mixed>
     */
    public static function buildWebklexConfig(array $settings): array {
        if (isset($settings['client']) && is_array($settings['client'])) {
            return $settings['client'];
        }

        $webklex = [];
        foreach (['default', 'date_format', 'security', 'options', 'decoding', 'flags', 'events', 'masks'] as $key) {
            if (array_key_exists($key, $settings)) {
                $webklex[$key] = $settings[$key];
            }
        }

        if (!empty($settings['accounts']) && is_array($settings['accounts'])) {
            $webklex['accounts'] = $settings['accounts'];
        } else {
            $account = [];
            foreach (self::ACCOUNT_KEYS as $key) {
                if (array_key_exists($key, $settings)) {
                    $account[$key] = $settings[$key];
                }
            }

            $accountName = (string)($settings['default'] ?? $settings['account'] ?? 'default');
            $webklex['default'] = $accountName;
            $webklex['accounts'] = [
                $accountName => $account,
            ];
        }

        if (!isset($webklex['default'])) {
            $webklex['default'] = (string)($settings['account'] ?? 'default');
        }

        return $webklex;
    }

    /**
     * Constructs a MailBox from Config Mail/MailBox settings.
     */
    public static function createFromConfig(Config $config): MailBox {
        return new MailBox(self::buildMailBoxConfig($config));
    }

    /**
     * Binds MailBox in $container so it is built from Config.
     */
    public static function registerContainerBindings(Container $container): void {
        $container->bind(
            MailBox::class,
            /**
             * Resolves MailBox from the container Config.
             */
            static fn (ContainerInterface $c): MailBox => self::createFromConfig($c->get(Config::class))
        );
    }

    /**
     * Returns PHP-DI definitions that construct MailBox from Config.
     *
     * @return array<string, mixed>
     */
    public static function getDefinitionsFromContainer(): array {
        return [
            MailBox::class => factory(
                /**
                 * Resolves MailBox from the container Config.
                 */
                function (ContainerInterface $c): MailBox {
                    return self::createFromConfig($c->get(Config::class));
                }
            ),
        ];
    }
}
