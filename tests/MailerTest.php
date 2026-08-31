<?php
/**
 * MailerTest.php - PHPUnit tests for Mailer
 *
 * Covers address helpers, payload round-trip, sync send stubs, and async fireAndForget of
 * mail.send.
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2
 */
declare(strict_types=1);

use Paheon\MeowBase2\Mail\Mailer;
use Paheon\MeowBase2\Queue\QueueDispatcher;
use Paheon\MeowBase2\Queue\Transport\MemoryQueueTransport;
use Paheon\MeowBase2\Queue\Transport\QueueTransportInterface;
use PHPUnit\Framework\TestCase;

final class MailerTest extends TestCase {

    private string $spoolDir;

    protected function setUp(): void {
        $this->spoolDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'meowbase-mailer-' . uniqid('', true);
        mkdir($this->spoolDir, 0777, true);
    }

    protected function tearDown(): void {
        if (is_dir($this->spoolDir)) {
            $files = glob($this->spoolDir . DIRECTORY_SEPARATOR . '*') ?: [];
            foreach ($files as $file) {
                if (is_file($file)) {
                    @unlink($file);
                }
            }
            @rmdir($this->spoolDir);
        }
        parent::tearDown();
    }

    private function createMailer(array $extra = []): Mailer {
        return new Mailer(array_merge([
            'mode' => Mailer::MODE_MAIL,
            'spoolPath' => $this->spoolDir,
        ], $extra));
    }

    public function testSetModeAcceptsKnownModes(): void {
        $mailer = $this->createMailer();

        self::assertTrue($mailer->setMode(Mailer::MODE_SMTP));
        self::assertTrue($mailer->setMode(Mailer::MODE_SENDMAIL));
        self::assertTrue($mailer->setMode(Mailer::MODE_QMAIL));
        self::assertTrue($mailer->setMode(Mailer::MODE_MAIL));
    }

    public function testSetModeRejectsInvalidMode(): void {
        $mailer = $this->createMailer(['exceptions' => false]);

        self::assertFalse($mailer->setMode('invalid-mode'));
        self::assertStringContainsString('Invalid mode', $mailer->lastError);
    }

    public function testEmailValidateAcceptsValidAddress(): void {
        $mailer = $this->createMailer();

        self::assertTrue($mailer->emailValidate('user@example.com'));
        self::assertSame('', $mailer->lastError);
    }

    public function testEmailValidateRejectsInvalidAddress(): void {
        $mailer = $this->createMailer();

        self::assertFalse($mailer->emailValidate('not-an-email'));
        self::assertStringContainsString('Invalid email address', $mailer->lastError);
    }

    public function testGetValidAddrFiltersInvalidEntries(): void {
        $mailer = $this->createMailer();

        $valid = $mailer->getValidAddr([
            'good@example.com' => 'Good',
            'bad-address' => 'Bad',
        ]);

        self::assertSame(['good@example.com' => 'Good'], $valid);
    }

    public function testAddAddressFromRejectsInvalidLocalhost(): void {
        $mailer = $this->createMailer(['exceptions' => false]);

        self::assertFalse($mailer->addAddress('from', ['noreply@localhost' => 'MeowBase2']));
        self::assertSame([], $mailer->getFrom());
        self::assertNotSame('', $mailer->lastError);
    }

    public function testAddAddressAndGetters(): void {
        $mailer = $this->createMailer();

        self::assertTrue($mailer->addAddress('from', ['sender@example.com' => 'Sender']));
        self::assertTrue($mailer->addAddress('to', ['to@example.com' => 'Recipient']));
        self::assertTrue($mailer->addAddress('cc', ['cc@example.com' => 'CC']));
        self::assertTrue($mailer->addAddress('bcc', ['bcc@example.com' => 'BCC']));
        self::assertTrue($mailer->addAddress('replyto', ['reply@example.com' => 'Reply']));

        self::assertSame(['sender@example.com' => 'Sender'], $mailer->getFrom());
        self::assertSame(['to@example.com' => 'Recipient'], $mailer->getTo());
        self::assertSame(['cc@example.com' => 'CC'], $mailer->getCC());
        self::assertSame(['bcc@example.com' => 'BCC'], $mailer->getBCC());
        self::assertSame(['reply@example.com' => 'Reply'], $mailer->getReplyTo());
    }

    public function testSetSubjectAndBody(): void {
        $mailer = $this->createMailer();
        $mailer->setSubject('Unit Test Subject');
        $mailer->setBody('<p>HTML</p>', true, 'Plain text');

        self::assertSame('Unit Test Subject', $mailer->getSubject());
        self::assertSame('<p>HTML</p>', $mailer->getBody());
        self::assertSame('Plain text', $mailer->getAltBody());
    }

    public function testAddAttachmentAndEmbeddedImage(): void {
        $mailer = $this->createMailer();
        $tempFile = $this->spoolDir . DIRECTORY_SEPARATOR . 'attach.txt';
        file_put_contents($tempFile, 'attachment body');

        self::assertTrue($mailer->addAttachment($tempFile, 'attach.txt'));
        self::assertTrue($mailer->addStringAttachment('inline-data', 'inline.txt'));
        self::assertTrue($mailer->addEmbeddedImage($tempFile, 'cid-image', 'image.txt'));
        self::assertNotEmpty($mailer->getAttachments());
    }

    public function testResetClearsRecipientsAndBody(): void {
        $mailer = $this->createMailer();
        $mailer->addAddress('to', ['to@example.com' => 'Recipient']);
        $mailer->setSubject('Subject');
        $mailer->setBody('Body');

        $mailer->reset();

        self::assertSame([], $mailer->getTo());
        self::assertSame('', $mailer->getSubject());
        self::assertSame('', $mailer->getBody());
    }

    public function testAsyncSendDispatchesToQueue(): void {
        $transport = new MemoryQueueTransport();
        $transport->init();
        $dispatcher = new QueueDispatcher($transport);

        $mailer = $this->createMailer(['async' => true]);
        $mailer->setDispatcher($dispatcher);
        $mailer->addAddress('from', ['sender@example.com' => 'Sender']);
        $mailer->addAddress('to', ['recipient@example.com' => 'Recipient']);
        $mailer->setSubject('Queue Subject');
        $mailer->setBody('<p>Queue body</p>', true, 'Queue body');

        self::assertTrue($mailer->send());

        $envelope = $transport->receive(QueueTransportInterface::CHANNEL_REQUEST);
        self::assertNotNull($envelope);
        self::assertSame(Mailer::QUEUE_TYPE_SEND, $envelope->type);
        self::assertFalse($envelope->stamps['expectResponse'] ?? true);

        $emailData = $envelope->getDataValue('email');
        self::assertIsArray($emailData);
        self::assertSame('Queue Subject', $emailData['subject'] ?? null);
        self::assertSame('Recipient', $emailData['to']['recipient@example.com'] ?? null);
        self::assertTrue($emailData['useHTML'] ?? false);
    }

    public function testAsyncSendFailsWithoutDispatcher(): void {
        $mailer = $this->createMailer(['async' => true, 'exceptions' => false]);
        $mailer->addAddress('from', ['sender@example.com' => 'Sender']);
        $mailer->addAddress('to', ['recipient@example.com' => 'Recipient']);
        $mailer->setSubject('No dispatcher');
        $mailer->setBody('Body');

        self::assertFalse($mailer->send());
        self::assertStringContainsString('dispatcher', strtolower($mailer->lastError));
    }

    public function testLoadFromPayloadRestoresFields(): void {
        $payload = [
            'smtp' => ['mode' => Mailer::MODE_MAIL],
            'from' => ['sender@example.com' => 'Sender'],
            'to' => ['recipient@example.com' => 'Recipient'],
            'subject' => 'Payload Subject',
            'body' => '<p>Payload</p>',
            'altBody' => 'Payload plain',
            'useHTML' => true,
            'attachments' => [],
            'embeddedImages' => [],
            'stringAttachments' => [],
        ];

        $mailer = $this->createMailer();
        $mailer->loadFromPayload($payload);

        self::assertSame('Payload Subject', $mailer->getSubject());
        self::assertSame(['recipient@example.com' => 'Recipient'], $mailer->getTo());
        self::assertSame('<p>Payload</p>', $mailer->getBody());
    }

    public function testPropertyCtrlFromAlias(): void {
        $mailer = $this->createMailer();
        $mailer->from = ['alias@example.com' => 'Alias Name'];

        self::assertSame(['alias@example.com' => 'Alias Name'], $mailer->getFrom());
        self::assertSame(['alias@example.com' => 'Alias Name'], $mailer->from);
    }

    public function testGetSmtpReturnsCurrentSettings(): void {
        $mailer = $this->createMailer([
            'host' => 'smtp.example.com',
            'port' => 587,
            'username' => 'user',
            'password' => 'secret',
            'encryption' => 'tls',
            'auth' => true,
            'debug' => 0,
        ]);
        $mailer->setMode(Mailer::MODE_SMTP);

        $smtp = $mailer->getSMTP();
        self::assertSame(Mailer::MODE_SMTP, $smtp['mode']);
        self::assertSame('smtp.example.com', $smtp['host']);
        self::assertSame(587, $smtp['port']);
        self::assertSame('user', $smtp['username']);
        self::assertSame('secret', $smtp['password']);
        self::assertSame('tls', $smtp['encryption']);
        self::assertTrue($smtp['auth']);
    }

    public function testSetConfigEnablesSmtpAuthWhenUsernameIsSet(): void {
        $mailer = $this->createMailer([
            'host' => 'smtp.example.com',
            'username' => 'user@example.com',
            'password' => 'secret',
            'encryption' => 'tls',
        ]);
        $mailer->setMode(Mailer::MODE_SMTP);

        self::assertTrue($mailer->getSMTP()['auth']);
    }

    public function testSetConfigAuthFalseWinsOverUsername(): void {
        $mailer = $this->createMailer([
            'username' => 'user@example.com',
            'auth' => false,
        ]);
        $mailer->setMode(Mailer::MODE_SMTP);

        self::assertFalse($mailer->getSMTP()['auth']);
    }
}
