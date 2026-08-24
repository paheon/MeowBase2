<?php
/**
 * FileQueueApiKeyTest.php - PHPUnit tests for FileQueueTransport apiKey
 *
 * Asserts envelope data is sealed on disk with AES-256-GCM and opened on receive; routing
 * metadata stays cleartext.
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2
 */
declare(strict_types=1);

use Paheon\MeowBase2\Queue\QueueEnvelope;
use Paheon\MeowBase2\Queue\Transport\FileQueueTransport;
use Paheon\MeowBase2\Queue\Transport\QueueTransportInterface;
use PHPUnit\Framework\TestCase;

final class FileQueueApiKeyTest extends TestCase {

    private string $tempDir = '';

    protected function setUp(): void {
        $this->tempDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'meow-q-apikey-' . uniqid('', true);
        mkdir($this->tempDir, 0775, true);
    }

    protected function tearDown(): void {
        if ($this->tempDir !== '' && is_dir($this->tempDir)) {
            $this->removeDirectory($this->tempDir);
        }
        parent::tearDown();
    }

    public function testRoundTripWithApiKey(): void {
        $t = new FileQueueTransport($this->tempDir);
        $t->init();
        $t->setApiKey('file-secret');
        $id = '550e8400-e29b-41d4-a716-446655440010';
        $t->dispatch(new QueueEnvelope($id, 't', 's', ['secret' => 'payload']));
        $got = $t->receive(QueueTransportInterface::CHANNEL_REQUEST);
        self::assertNotNull($got);
        self::assertSame('payload', $got->getDataValue('secret'));
        $raw = json_decode(
            (string)file_get_contents(
                $this->tempDir . '/processing-request/' . $id . '.json'
            ),
            true
        );
        self::assertIsArray($raw);
        self::assertSame('v1', $raw['data']['_enc'] ?? null);
    }

    public function testHardCutPreventsReceive(): void {
        $t = new FileQueueTransport($this->tempDir);
        $t->init();
        $t->setApiKey('old');
        $t->dispatch(new QueueEnvelope(
            '550e8400-e29b-41d4-a716-446655440011',
            't',
            's',
            ['x' => 1]
        ));
        $t->setApiKey('new');
        $this->expectException(\RuntimeException::class);
        $t->receive(QueueTransportInterface::CHANNEL_REQUEST);
    }

    public function testReceiveByIdSkipsWrongKeyWhileScanning(): void {
        $dir = $this->tempDir;
        $writerWrong = new FileQueueTransport($dir);
        $writerWrong->init();
        $writerWrong->setApiKey('wrong-key');
        $decoyId = '550e8400-e29b-41d4-a716-446655440012';
        $writerWrong->dispatch(new QueueEnvelope($decoyId, 't', 's', ['decoy' => 1], [
            'correlationId' => '660e8400-e29b-41d4-a716-446655440099',
        ]), QueueTransportInterface::CHANNEL_RESPONSE);

        $writer = new FileQueueTransport($dir);
        $writer->setApiKey('right-key');
        $targetId = '550e8400-e29b-41d4-a716-446655440013';
        $corr = '660e8400-e29b-41d4-a716-446655440098';
        $writer->dispatch(new QueueEnvelope($targetId, 't', 's', ['ok' => true], [
            'correlationId' => $corr,
        ]), QueueTransportInterface::CHANNEL_RESPONSE);

        $reader = new FileQueueTransport($dir);
        $reader->setApiKey('right-key');
        $got = $reader->receiveById($corr, QueueTransportInterface::CHANNEL_RESPONSE);
        self::assertNotNull($got);
        self::assertSame($targetId, $got->id);
        self::assertTrue($got->getDataValue('ok'));
        // Decoy remains pending (not quarantined during scan).
        self::assertFileExists($dir . '/pending-response/' . $decoyId . '.json');
        self::assertFileDoesNotExist($dir . '/failed-response/' . $decoyId . '.json');
    }

    private function removeDirectory(string $dir): void {
        if (!is_dir($dir)) {
            return;
        }
        $items = scandir($dir) ?: [];
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . DIRECTORY_SEPARATOR . $item;
            if (is_dir($path)) {
                $this->removeDirectory($path);
            } else {
                @unlink($path);
            }
        }
        @rmdir($dir);
    }
}
