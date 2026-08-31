<?php
/**
 * QueueHandlerConfigTest.php - Config-driven Queue handler registration
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2
 */
declare(strict_types=1);

use Paheon\MeowBase2\Container;
use Paheon\MeowBase2\Mail\Mailer;
use Paheon\MeowBase2\Mail\MailSendHandler;
use Paheon\MeowBase2\Queue\QueueEnvelope;
use Paheon\MeowBase2\Queue\QueueEnvelopeHandlerInterface;
use Paheon\MeowBase2\Queue\QueueFactory;
use Paheon\MeowBase2\Queue\QueueReceiver;
use Paheon\MeowBase2\Queue\Transport\MemoryQueueTransport;
use Paheon\MeowBase2\Queue\Transport\QueueTransportInterface;
use PHPUnit\Framework\TestCase;

final class QueueHandlerConfigTest extends TestCase {

    public function testCreateWorkerRegistersHandlerFromConfigClass(): void {
        $container = new Container();
        $transport = new MemoryQueueTransport();
        $transport->init();

        $worker = QueueFactory::createWorker([
            'handler' => [
                'test.echo' => QueueHandlerConfigEchoHandler::class,
            ],
        ], $transport, $container);
        $receiver = new QueueReceiver($transport, $worker);

        $transport->dispatch(
            new QueueEnvelope(
                '550e8400-e29b-41d4-a716-446655440010',
                'test.echo',
                'ignored',
                ['msg' => 'hello-config']
            ),
            QueueTransportInterface::CHANNEL_REQUEST
        );

        QueueHandlerConfigEchoHandler::$lastMsg = null;
        self::assertSame(1, $receiver->run(1));
        self::assertSame('hello-config', QueueHandlerConfigEchoHandler::$lastMsg);
    }

    public function testCreateWorkerRegistersHandlerFromContainerService(): void {
        $container = new Container();
        $container->set('queue.echoHandler', new QueueHandlerConfigEchoHandler());

        $transport = new MemoryQueueTransport();
        $transport->init();

        $worker = QueueFactory::createWorker([
            'handler' => [
                'test.echo' => 'queue.echoHandler',
            ],
        ], $transport, $container);
        $receiver = new QueueReceiver($transport, $worker);

        $transport->dispatch(
            new QueueEnvelope(
                '550e8400-e29b-41d4-a716-446655440011',
                'test.echo',
                'ignored',
                ['msg' => 'via-service']
            ),
            QueueTransportInterface::CHANNEL_REQUEST
        );

        QueueHandlerConfigEchoHandler::$lastMsg = null;
        self::assertSame(1, $receiver->run(1));
        self::assertSame('via-service', QueueHandlerConfigEchoHandler::$lastMsg);
    }

    public function testDefaultQueueConfigFileDeclaresMailSendHandler(): void {
        if (!defined('MEOWBASE_DATA_PATH')) {
            define('MEOWBASE_DATA_PATH', dirname(__DIR__) . '/meowbase-data');
        }

        $configPath = dirname(__DIR__) . '/meowbase-data/config/Queue/000-Queue.php';
        self::assertFileExists($configPath);

        /** @var array<string, mixed> $queueConfig */
        $queueConfig = require $configPath;

        self::assertArrayHasKey('handler', $queueConfig);
        self::assertSame(
            MailSendHandler::class,
            $queueConfig['handler'][Mailer::QUEUE_TYPE_SEND] ?? null
        );
    }

    public function testHandlerConfigWithoutContainerThrows(): void {
        $transport = new MemoryQueueTransport();
        $transport->init();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Queue handler config requires a Container');

        QueueFactory::createWorker([
            'handler' => ['test.echo' => QueueHandlerConfigEchoHandler::class],
        ], $transport, null);
    }

    public function testInvalidHandlerSpecThrows(): void {
        $container = new Container();
        $transport = new MemoryQueueTransport();
        $transport->init();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Queue handler entry must specify');

        QueueFactory::createWorker([
            'handler' => ['test.echo' => ''],
        ], $transport, $container);
    }
}

final class QueueHandlerConfigEchoHandler implements QueueEnvelopeHandlerInterface {
    public static ?string $lastMsg = null;

    public function handle(QueueEnvelope $envelope): ?array {
        self::$lastMsg = (string)$envelope->getDataValue('msg');

        return ['echo' => self::$lastMsg];
    }
}