<?php
/**
 * MailSendHandlerTest.php - PHPUnit tests for MailSendHandler
 *
 * Covers valid data.email payloads, missing payload errors, and sendFromPayload
 * success/failure via ErrorCtrl.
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
use Paheon\MeowBase2\Mail\MailSendHandler;
use Paheon\MeowBase2\Mail\MailerFactory;
use Paheon\MeowBase2\Queue\QueueDispatcher;
use Paheon\MeowBase2\Queue\QueueEnvelope;
use Paheon\MeowBase2\Queue\QueueFactory;
use Paheon\MeowBase2\Queue\QueueReceiver;
use Paheon\MeowBase2\Queue\Transport\MemoryQueueTransport;
use Paheon\MeowBase2\Queue\Transport\QueueTransportInterface;
use PHPUnit\Framework\TestCase;

final class MailSendHandlerTest extends TestCase {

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

    public function testHandleRejectsMissingEmailPayload(): void {
        $handler = new MailSendHandler($this->configWith([
            'Mail' => [
                'Mailer' => [
                    'mode' => Mailer::MODE_MAIL,
                ],
            ],
        ]));

        $envelope = new QueueEnvelope(
            '550e8400-e29b-41d4-a716-446655440000',
            Mailer::QUEUE_TYPE_SEND,
            'mailer',
            ['notEmail' => true]
        );

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('mail.send requires data.email array');
        $handler->handle($envelope);
    }

    public function testHandleReturnsSentWhenSendFromPayloadSucceeds(): void {
        $handler = new class($this->configWith([
            'Mail' => [
                'Mailer' => [
                    'mode' => Mailer::MODE_MAIL,
                ],
            ],
        ])) extends MailSendHandler {
            public static ?array $lastPayload = null;

            protected function createMailer(): Mailer {
                return new class(['mode' => Mailer::MODE_MAIL]) extends Mailer {
                    public function sendFromPayload(array $emailData): bool {
                        MailSendHandlerTestStubMailer::$lastPayload = $emailData;

                        return true;
                    }
                };
            }
        };

        $emailData = [
            'from' => ['sender@example.com' => 'Sender'],
            'to' => ['recipient@example.com' => 'Recipient'],
            'subject' => 'Handler test',
            'body' => '<p>Body</p>',
            'altBody' => 'Body',
            'useHTML' => true,
            'attachments' => [],
            'embeddedImages' => [],
            'stringAttachments' => [],
        ];

        $envelope = new QueueEnvelope(
            '550e8400-e29b-41d4-a716-446655440001',
            Mailer::QUEUE_TYPE_SEND,
            'mailer',
            ['email' => $emailData]
        );

        $result = $handler->handle($envelope);

        self::assertSame(['sent' => true], $result);
        self::assertSame('Handler test', MailSendHandlerTestStubMailer::$lastPayload['subject'] ?? null);
        self::assertSame('Recipient', MailSendHandlerTestStubMailer::$lastPayload['to']['recipient@example.com'] ?? null);
    }

    public function testMailSendEndToEndViaQueue(): void {
        $config = $this->configWith([
            'Mail' => [
                'Mailer' => [
                    'mode' => Mailer::MODE_MAIL,
                ],
            ],
        ]);

        $transport = new MemoryQueueTransport();
        $transport->init();
        $dispatcher = new QueueDispatcher($transport);

        $container = new Container([
            Config::class => $config,
        ]);

        $worker = QueueFactory::createWorker([], $transport, $container);
        $worker->registerHandler(
            Mailer::QUEUE_TYPE_SEND,
            new class($config) extends MailSendHandler {
                protected function createMailer(): Mailer {
                    return new class(['mode' => Mailer::MODE_MAIL]) extends Mailer {
                        public function sendFromPayload(array $emailData): bool {
                            MailSendHandlerTestStubMailer::$lastPayload = $emailData;

                            return true;
                        }
                    };
                }
            }
        );

        $receiver = new QueueReceiver($transport, $worker);

        $mailer = MailerFactory::createFromConfig($config, $dispatcher);
        $mailer->async = true;
        $mailer->addAddress('from', ['sender@example.com' => 'Sender']);
        $mailer->addAddress('to', ['recipient@example.com' => 'Recipient']);
        $mailer->setSubject('End-to-end queue mail');
        $mailer->setBody('<p>E2E</p>', true, 'E2E');

        MailSendHandlerTestStubMailer::$lastPayload = null;
        self::assertTrue($mailer->send());

        $processed = $receiver->run(1);
        self::assertSame(1, $processed);
        self::assertNull($transport->receive(QueueTransportInterface::CHANNEL_REQUEST, 0.0));
        self::assertSame('End-to-end queue mail', MailSendHandlerTestStubMailer::$lastPayload['subject'] ?? null);
        self::assertSame('Recipient', MailSendHandlerTestStubMailer::$lastPayload['to']['recipient@example.com'] ?? null);
    }
}

/** @internal Shared stub state for anonymous Mailer classes in this test file. */
final class MailSendHandlerTestStubMailer {
    public static ?array $lastPayload = null;
}
