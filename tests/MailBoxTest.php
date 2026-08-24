<?php
/**
 * MailBoxTest.php - PHPUnit tests for MailBox
 *
 * Covers account/folder switching and IMAP helpers with test doubles or skipped live
 * servers.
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
use Webklex\PHPIMAP\Client;
use Webklex\PHPIMAP\ClientManager;

final class MailBoxTest extends TestCase {

    /**
     * @return array<string, mixed>
     */
    private function sampleConfig(array $extra = []): array {
        return array_merge([
            'account' => 'default',
            'autoConnect' => false,
            'exceptions' => false,
            'client' => MailBoxFactory::buildWebklexConfig([
                'default' => 'default',
                'host' => '127.0.0.1',
                'port' => 1993,
                'protocol' => 'imap',
                'encryption' => false,
                'validate_cert' => false,
                'username' => 'user@example.com',
                'password' => 'secret',
                'timeout' => 1,
            ]),
        ], $extra);
    }

    public function testSetAccountRejectsEmptyName(): void {
        $MailBox = new MailBox($this->sampleConfig());

        self::assertFalse($MailBox->setAccount(''));
        self::assertStringContainsString('empty', $MailBox->lastError);
    }

    public function testSetAccountSwitchesActiveAccount(): void {
        $MailBox = new MailBox($this->sampleConfig([
            'client' => MailBoxFactory::buildWebklexConfig([
                'default' => 'default',
                'accounts' => [
                    'default' => [
                        'host' => 'imap-a.example.com',
                        'port' => 993,
                        'username' => 'a@example.com',
                        'password' => 'a',
                    ],
                    'backup' => [
                        'host' => 'imap-b.example.com',
                        'port' => 993,
                        'username' => 'b@example.com',
                        'password' => 'b',
                    ],
                ],
            ]),
        ]));

        self::assertTrue($MailBox->setAccount('backup'));
        self::assertSame('backup', $MailBox->getAccount());
        self::assertSame('imap-b.example.com', $MailBox->getAccountConfig()['host']);
    }

    public function testGetManagerAndClientConfig(): void {
        $MailBox = new MailBox($this->sampleConfig());

        self::assertInstanceOf(ClientManager::class, $MailBox->getManager());
        self::assertSame('127.0.0.1', $MailBox->getClientConfig()['accounts']['default']['host']);
    }

    public function testMakeClientReturnsWebklexClient(): void {
        $MailBox = new MailBox($this->sampleConfig());

        $client = $MailBox->makeClient([
            'host' => 'adhoc.example.com',
            'port' => 993,
            'protocol' => 'imap',
            'encryption' => 'ssl',
            'validate_cert' => true,
            'username' => 'adhoc@example.com',
            'password' => 'pw',
        ]);

        self::assertInstanceOf(Client::class, $client);
        self::assertSame('adhoc.example.com', $client->host);
        self::assertSame('adhoc@example.com', $client->username);
    }

    public function testConnectFailsGracefullyWithInvalidHost(): void {
        $MailBox = new MailBox($this->sampleConfig());

        set_error_handler(static fn (): bool => true, E_WARNING);
        try {
            self::assertFalse($MailBox->connect());
        } finally {
            restore_error_handler();
        }
        self::assertFalse($MailBox->isConnected());
        self::assertNotSame('', $MailBox->lastError);
    }

    public function testDisconnectWhenNotConnected(): void {
        $MailBox = new MailBox($this->sampleConfig());

        self::assertTrue($MailBox->disconnect());
        self::assertFalse($MailBox->isConnected());
    }

    public function testSetConfigRebuildsManager(): void {
        $MailBox = new MailBox($this->sampleConfig());

        $MailBox->setConfig([
            'account' => 'default',
            'client' => MailBoxFactory::buildWebklexConfig([
                'host' => 'updated.example.com',
                'port' => 993,
                'username' => 'new@example.com',
                'password' => 'pw',
            ]),
        ]);

        self::assertSame('updated.example.com', $MailBox->getAccountConfig()['host']);
        self::assertNull($MailBox->getClient());
    }

    public function testPropertyCtrlAccountAlias(): void {
        $MailBox = new MailBox($this->sampleConfig([
            'client' => MailBoxFactory::buildWebklexConfig([
                'default' => 'default',
                'accounts' => [
                    'default' => [
                        'host' => 'imap-a.example.com',
                        'port' => 993,
                        'username' => 'a@example.com',
                        'password' => 'a',
                    ],
                    'secondary' => [
                        'host' => 'imap-b.example.com',
                        'port' => 993,
                        'username' => 'b@example.com',
                        'password' => 'b',
                    ],
                ],
            ]),
        ]));

        $MailBox->account = 'secondary';
        self::assertSame('secondary', $MailBox->getAccount());
    }
}
