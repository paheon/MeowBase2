<?php
/**
 * MailerFactoryTest.php - PHPUnit tests for MailerFactory
 *
 * Covers Config Mail.Mailer mapping, async QueueDispatcher injection, and container
 * bindings.
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2
 */
declare(strict_types=1);

use Paheon\MeowBase2\Config;
use Paheon\MeowBase2\Container;
use Paheon\MeowBase2\Mail\Mailer;
use Paheon\MeowBase2\Mail\MailerFactory;
use Paheon\MeowBase2\Queue\QueueFactory;
use PHPUnit\Framework\TestCase;

final class MailerFactoryTest extends TestCase {

    /**
     * @param array<string, mixed> $data
     */
    private function configWith(array $data): Config {
        $config = new Config();
        $config->data = $data;

        $initialized = new \ReflectionProperty(Config::class, 'initialized');
        $initialized->setAccessible(true);
        $initialized->setValue($config, true);

        return $config;
    }

    public function testBuildMailerConfigFillsDefaults(): void {
        $settings = MailerFactory::buildMailerConfig($this->configWith([
            'Log' => [
                'path' => '/tmp/meow-log',
            ],
        ]));

        $this->assertTrue(str_contains((string) ($settings['spoolPath'] ?? ''), '/spool'));
        $this->assertSame('/tmp/meow-log', $settings['logPath'] ?? null);
    }

    public function testBuildMailerConfigPreservesExplicitPaths(): void {
        $settings = MailerFactory::buildMailerConfig($this->configWith([
            'Mail' => [
                'Mailer' => [
                    'mode' => Mailer::MODE_SMTP,
                    'host' => 'mail.example.com',
                    'spoolPath' => '/custom/spool',
                    'logPath' => '/custom/log',
                ],
            ],
        ]));

        $this->assertSame('/custom/spool', $settings['spoolPath']);
        $this->assertSame('/custom/log', $settings['logPath']);
        $this->assertSame('mail.example.com', $settings['host']);
        $this->assertSame(Mailer::MODE_SMTP, $settings['mode']);
    }

    public function testCreateFromConfigReturnsConfiguredMailer(): void {
        $mailer = MailerFactory::createFromConfig($this->configWith([
            'Mail' => [
                'Mailer' => [
                    'mode' => Mailer::MODE_MAIL,
                    'async' => true,
                    'spoolPath' => sys_get_temp_dir(),
                ],
            ],
        ]));

        $this->assertInstanceOf(Mailer::class, $mailer);
        $this->assertSame(Mailer::MODE_MAIL, $mailer->getSMTP()['mode']);
        $this->assertTrue($mailer->async);
    }

    public function testContainerBindReturnsNewInstanceEachGet(): void {
        $container = new Container();
        $config = $container->get(Config::class);
        $config->data = [
            'Mail' => [
                'Mailer' => [
                    'mode' => Mailer::MODE_MAIL,
                    'spoolPath' => sys_get_temp_dir(),
                ],
            ],
        ];

        $initialized = new \ReflectionProperty(Config::class, 'initialized');
        $initialized->setAccessible(true);
        $initialized->setValue($config, true);

        $this->assertNotSame($container->get(Mailer::class), $container->get(Mailer::class));
    }

    public function testContainerGetMailerWhenSocketBrokerUnavailable(): void {
        $container = new Container();
        $config = $container->get(Config::class);
        $config->data['Queue'] = [
            'driver' => QueueFactory::DRIVER_SOCKET,
            'driverList' => [
                QueueFactory::DRIVER_SOCKET => [
                    'listen' => 'tcp://127.0.0.1:1',
                    'timeoutSec' => 0.2,
                ],
            ],
        ];
        $config->data['Mail']['Mailer'] = [
            'mode' => Mailer::MODE_MAIL,
            'spoolPath' => sys_get_temp_dir(),
        ];

        $initialized = new \ReflectionProperty(Config::class, 'initialized');
        $initialized->setAccessible(true);
        $initialized->setValue($config, true);

        $mailer = $container->get(Mailer::class);
        $this->assertInstanceOf(Mailer::class, $mailer);
    }
}
