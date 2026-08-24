<?php
declare(strict_types=1);

use Paheon\MeowBase2\Queue\QueueEnvelopeCrypto;
use PHPUnit\Framework\TestCase;

final class QueueEnvelopeCryptoTest extends TestCase {

    public function testEmptyKeySealIsNoOp(): void {
        $data = ['a' => 1, 'b' => 'x'];
        self::assertSame($data, QueueEnvelopeCrypto::seal($data, ''));
        self::assertSame($data, QueueEnvelopeCrypto::open($data, ''));
    }

    public function testSealOpenRoundTrip(): void {
        $data = ['path' => '/tmp/a', 'n' => 2];
        $sealed = QueueEnvelopeCrypto::seal($data, 'secret-key');
        self::assertTrue(QueueEnvelopeCrypto::isEncrypted($sealed));
        self::assertSame('v1', $sealed['_enc']);
        self::assertSame($data, QueueEnvelopeCrypto::open($sealed, 'secret-key'));
    }

    public function testWrongKeyFails(): void {
        $sealed = QueueEnvelopeCrypto::seal(['x' => 1], 'key-a');
        $this->expectException(\RuntimeException::class);
        QueueEnvelopeCrypto::open($sealed, 'key-b');
    }

    public function testCiphertextWithEmptyKeyFails(): void {
        $sealed = QueueEnvelopeCrypto::seal(['x' => 1], 'key-a');
        $this->expectException(\RuntimeException::class);
        QueueEnvelopeCrypto::open($sealed, '');
    }

    public function testPlaintextWithActiveKeyFails(): void {
        $this->expectException(\RuntimeException::class);
        QueueEnvelopeCrypto::open(['x' => 1], 'key-a');
    }

    public function testHardCutAfterKeyChange(): void {
        $sealed = QueueEnvelopeCrypto::seal(['x' => 1], 'old');
        $this->expectException(\RuntimeException::class);
        QueueEnvelopeCrypto::open($sealed, 'new');
    }
}
