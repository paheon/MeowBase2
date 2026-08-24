<?php
/**
 * KeyedQueueTransportTest.php - PHPUnit tests for AbstractKeyedQueueTransport
 *
 * Uses InMemoryQueueKeyStore to cover pending lists, locks, ack/nack/fail, receiveById,
 * and decrypt quarantine.
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2
 */
declare(strict_types=1);

use Paheon\MeowBase2\Queue\Transport\AbstractKeyedQueueTransport;
use Paheon\MeowBase2\Queue\Transport\InMemoryQueueKeyStore;
use Paheon\MeowBase2\Queue\QueueEnvelope;
use Paheon\MeowBase2\Queue\Transport\QueueTransportInterface;
use PHPUnit\Framework\TestCase;

final class KeyedQueueTransportTest extends TestCase {

    public function testInMemoryStoreListFifo(): void {
        $store = new InMemoryQueueKeyStore();
        $store->listPush('pending', 'a');
        $store->listPush('pending', 'b');
        self::assertSame('a', $store->listShift('pending'));
        self::assertSame('b', $store->listShift('pending'));
        self::assertNull($store->listShift('pending'));
    }

    public function testInMemoryStoreWithLockSerializesCallbacks(): void {
        $store = new InMemoryQueueKeyStore();
        $order = [];
        $store->withLock('lock', static function () use (&$order): void {
            $order[] = 1;
        }, 1);
        $store->withLock('lock', static function () use (&$order): void {
            $order[] = 2;
        }, 1);
        self::assertSame([1, 2], $order);
    }

    public function testKeyedTransportDispatchReceiveAck(): void {
        $transport = new AbstractKeyedQueueTransport(new InMemoryQueueKeyStore());
        $env = new QueueEnvelope('550e8400-e29b-41d4-a716-446655440000', 't', 's', ['a' => 1]);
        $transport->dispatch($env, QueueTransportInterface::CHANNEL_REQUEST);
        $got = $transport->receive(QueueTransportInterface::CHANNEL_REQUEST);
        self::assertNotNull($got);
        self::assertSame('550e8400-e29b-41d4-a716-446655440000', $got->id);
        self::assertSame(1, $got->getDataValue('a'));
        $transport->ack($got, QueueTransportInterface::CHANNEL_REQUEST);
        self::assertNull($transport->receive(QueueTransportInterface::CHANNEL_REQUEST));
    }

    public function testKeyedTransportReceiveByIdUsesCorrelation(): void {
        $transport = new AbstractKeyedQueueTransport(new InMemoryQueueKeyStore());
        $reqId = '550e8400-e29b-41d4-a716-446655440000';
        $resp = new QueueEnvelope(
            '660e8400-e29b-41d4-a716-446655440001',
            't',
            's',
            ['ok' => true],
            ['correlationId' => $reqId]
        );
        $transport->dispatch($resp, QueueTransportInterface::CHANNEL_RESPONSE);
        $got = $transport->receiveById($reqId, QueueTransportInterface::CHANNEL_RESPONSE);
        self::assertNotNull($got);
        self::assertTrue($got->getDataValue('ok'));
    }

    public function testKeyedTransportDuplicateIdThrows(): void {
        $transport = new AbstractKeyedQueueTransport(new InMemoryQueueKeyStore());
        $env = new QueueEnvelope('550e8400-e29b-41d4-a716-446655440000', 't', 's');
        $transport->dispatch($env);
        $this->expectException(\RuntimeException::class);
        $transport->dispatch($env);
    }

    public function testKeyedTransportNackRequeues(): void {
        $transport = new AbstractKeyedQueueTransport(new InMemoryQueueKeyStore());
        $env = new QueueEnvelope('550e8400-e29b-41d4-a716-446655440000', 't', 's', ['a' => 1]);
        $transport->dispatch($env);
        $got = $transport->receive(QueueTransportInterface::CHANNEL_REQUEST);
        self::assertNotNull($got);
        $transport->nack($got, true, QueueTransportInterface::CHANNEL_REQUEST);
        $again = $transport->receive(QueueTransportInterface::CHANNEL_REQUEST);
        self::assertNotNull($again);
        self::assertSame($got->id, $again->id);
        self::assertSame(1, $again->getDataValue('a'));
    }

    public function testKeyedTransportFailSetsStamps(): void {
        $transport = new AbstractKeyedQueueTransport(new InMemoryQueueKeyStore());
        $env = new QueueEnvelope('550e8400-e29b-41d4-a716-446655440000', 't', 's');
        $transport->dispatch($env);
        $got = $transport->receive(QueueTransportInterface::CHANNEL_REQUEST);
        self::assertNotNull($got);
        $transport->fail($got, 'boom', QueueTransportInterface::CHANNEL_REQUEST);
        self::assertNull($transport->receive(QueueTransportInterface::CHANNEL_REQUEST));
    }

    public function testKeyedTransportReceiveByIdMatchesEnvelopeId(): void {
        $transport = new AbstractKeyedQueueTransport(new InMemoryQueueKeyStore());
        $id = '550e8400-e29b-41d4-a716-446655440000';
        $resp = new QueueEnvelope($id, 't', 's', ['ok' => 1]);
        $transport->dispatch($resp, QueueTransportInterface::CHANNEL_RESPONSE);
        $got = $transport->receiveById($id, QueueTransportInterface::CHANNEL_RESPONSE);
        self::assertNotNull($got);
        self::assertSame(1, $got->getDataValue('ok'));
    }

    public function testApiKeyEncryptsStoredData(): void {
        $store = new InMemoryQueueKeyStore();
        $transport = new AbstractKeyedQueueTransport($store, 'test:apikey');
        $transport->setApiKey('keyed-secret');
        $id = '550e8400-e29b-41d4-a716-446655440020';
        $transport->dispatch(new QueueEnvelope($id, 't', 's', ['hidden' => true]));
        $stored = $store->get('test:apikey:request:msg:' . $id);
        self::assertIsArray($stored);
        self::assertSame('v1', $stored['envelope']['data']['_enc'] ?? null);
        $got = $transport->receive(QueueTransportInterface::CHANNEL_REQUEST);
        self::assertNotNull($got);
        self::assertTrue($got->getDataValue('hidden'));
    }

    public function testApiKeyWrongKeyOnReceiveFails(): void {
        $store = new InMemoryQueueKeyStore();
        $a = new AbstractKeyedQueueTransport($store, 'test:apikey2');
        $a->setApiKey('right');
        $a->dispatch(new QueueEnvelope(
            '550e8400-e29b-41d4-a716-446655440021',
            't',
            's',
            ['hidden' => 1]
        ));
        $b = new AbstractKeyedQueueTransport($store, 'test:apikey2');
        $b->setApiKey('wrong');
        $this->expectException(\RuntimeException::class);
        $b->receive(QueueTransportInterface::CHANNEL_REQUEST);
    }

    public function testFindPendingIdSkipsWrongKeyWithoutHalting(): void {
        $store = new InMemoryQueueKeyStore();
        $wrong = new AbstractKeyedQueueTransport($store, 'test:scan');
        $wrong->setApiKey('wrong-key');
        $decoyId = '550e8400-e29b-41d4-a716-446655440022';
        $wrong->dispatch(new QueueEnvelope($decoyId, 't', 's', ['decoy' => 1], [
            'correlationId' => '660e8400-e29b-41d4-a716-446655440090',
        ]), QueueTransportInterface::CHANNEL_RESPONSE);

        $right = new AbstractKeyedQueueTransport($store, 'test:scan');
        $right->setApiKey('right-key');
        $targetId = '550e8400-e29b-41d4-a716-446655440023';
        $corr = '660e8400-e29b-41d4-a716-446655440091';
        $right->dispatch(new QueueEnvelope($targetId, 't', 's', ['ok' => 1], [
            'correlationId' => $corr,
        ]), QueueTransportInterface::CHANNEL_RESPONSE);

        $got = $right->receiveById($corr, QueueTransportInterface::CHANNEL_RESPONSE);
        self::assertNotNull($got);
        self::assertSame($targetId, $got->id);
        self::assertSame(1, $got->getDataValue('ok'));

        // Decoy still pending (scan must not quarantine decrypt failures).
        $decoy = $store->get('test:scan:response:msg:' . $decoyId);
        self::assertIsArray($decoy);
        self::assertSame('pending', $decoy['status']);
    }
}
