<?php
/**
 * MailBoxFactoryTest.php - PHPUnit tests for MailBoxFactory
 *
 * Covers Config -> Webklex option mapping and container definitions.
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2
 */
declare(strict_types=1);

use Paheon\MeowBase2\Mail\MailBox;
use Paheon\MeowBase2\Mail\MailBoxFactory;
use PHPUnit\Framework\TestCase;

final class MailBoxFactoryTest extends TestCase {

    public function testBuildWebklexConfigFromFlatSettings(): void {
        $webklex = MailBoxFactory::buildWebklexConfig([
            'default' => 'main',
            'host' => 'imap.example.com',
            'port' => 993,
            'protocol' => 'imap',
            'encryption' => 'ssl',
            'username' => 'user@example.com',
            'password' => 'secret',
            'options' => [
                'debug' => false,
            ],
        ]);

        self::assertSame('main', $webklex['default']);
        self::assertSame('imap.example.com', $webklex['accounts']['main']['host']);
        self::assertSame(993, $webklex['accounts']['main']['port']);
        self::assertSame('user@example.com', $webklex['accounts']['main']['username']);
        self::assertFalse($webklex['options']['debug']);
    }

    public function testBuildWebklexConfigPreservesAccountsSection(): void {
        $webklex = MailBoxFactory::buildWebklexConfig([
            'default' => 'work',
            'accounts' => [
                'work' => [
                    'host' => 'mail.work.example',
                    'port' => 993,
                    'username' => 'me@work.example',
                    'password' => 'pw',
                ],
                'personal' => [
                    'host' => 'imap.gmail.com',
                    'port' => 993,
                    'username' => 'me@gmail.com',
                    'password' => 'pw2',
                ],
            ],
        ]);

        self::assertSame('work', $webklex['default']);
        self::assertSame('mail.work.example', $webklex['accounts']['work']['host']);
        self::assertSame('imap.gmail.com', $webklex['accounts']['personal']['host']);
    }

    public function testBuildWebklexConfigUsesClientSectionWhenProvided(): void {
        $client = [
            'default' => 'custom',
            'accounts' => [
                'custom' => ['host' => 'imap.custom.test'],
            ],
        ];

        $webklex = MailBoxFactory::buildWebklexConfig([
            'client' => $client,
            'host' => 'ignored.example.com',
        ]);

        self::assertSame($client, $webklex);
    }

    public function testBuildMailBoxConfigFillsWrapperDefaults(): void {
        $config = new \Paheon\MeowBase2\Config();
        $config->data = [
            'Log' => ['path' => '/tmp/meow-log'],
            'Mail' => [
                'MailBox' => [
                    'host' => 'imap.example.com',
                    'username' => 'user@example.com',
                ],
            ],
        ];

        $settings = MailBoxFactory::buildMailBoxConfig($config);

        self::assertSame('default', $settings['account']);
        self::assertFalse($settings['autoConnect']);
        self::assertSame('/tmp/meow-log', $settings['logPath']);
        self::assertSame('mailbox_', $settings['logPrefix']);
        self::assertSame('imap.example.com', $settings['client']['accounts']['default']['host']);
    }

    public function testCreateFromConfigReturnsMailBoxInstance(): void {
        $config = new \Paheon\MeowBase2\Config();
        $config->data = [
            'Mail' => [
                'MailBox' => [
                    'host' => 'imap.example.com',
                    'username' => 'user@example.com',
                    'password' => 'secret',
                ],
            ],
        ];

        $MailBox = MailBoxFactory::createFromConfig($config);

        self::assertInstanceOf(MailBox::class, $MailBox);
        self::assertSame('default', $MailBox->getAccount());
        self::assertSame('imap.example.com', $MailBox->getAccountConfig()['host']);
    }

    public function testContainerBindReturnsNewInstanceEachGet(): void {
        $container = new \Paheon\MeowBase2\Container();
        $config = $container->get(\Paheon\MeowBase2\Config::class);
        $config->data = [
            'Mail' => [
                'MailBox' => [
                    'host' => 'imap.example.com',
                    'username' => 'user@example.com',
                ],
            ],
        ];

        self::assertNotSame($container->get(MailBox::class), $container->get(MailBox::class));
    }
}
