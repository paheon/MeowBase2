<?php
/**
 * QueueTransportApiKeyTest.php - PHPUnit tests for transport-level apiKey sealing
 *
 * Covers Memory/keyed paths: data encrypted at rest, metadata readable, open() on receive.
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2
 */
declare(strict_types=1);

use Paheon\MeowBase2\Queue\Transport\QueueTransportApiKey;
use Paheon\MeowBase2\Trait\ErrorCtrl;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class QueueTransportApiKeyTest extends TestCase {

    public function testSetGetAndSealOpenViaTrait(): void {
        $t = new class {
            use ErrorCtrl;
            use QueueTransportApiKey;
            public function __construct() {
                $this->exceptionClass = RuntimeException::class;
                $this->useException = true;
            }
            public function roundTrip(array $env): array {
                return $this->openEnvelopeArray($this->sealEnvelopeArray($env));
            }
        };
        $t->setApiKey('k1');
        self::assertSame('k1', $t->getApiKey());
        $env = [
            'id' => '550e8400-e29b-41d4-a716-446655440000',
            'type' => 't',
            'service' => 's',
            'data' => ['n' => 9],
            'stamps' => [],
        ];
        $out = $t->roundTrip($env);
        self::assertSame(['n' => 9], $out['data']);
        self::assertSame('t', $out['type']);
    }

    public function testOpenWrongKeyThrows(): void {
        $t = new class {
            use ErrorCtrl;
            use QueueTransportApiKey;
            public function __construct() {
                $this->exceptionClass = RuntimeException::class;
                $this->useException = true;
            }
            public function sealPublic(array $env): array { return $this->sealEnvelopeArray($env); }
            public function openPublic(array $env): array { return $this->openEnvelopeArray($env); }
        };
        $t->setApiKey('a');
        $sealed = $t->sealPublic([
            'id' => '550e8400-e29b-41d4-a716-446655440000',
            'type' => 't',
            'service' => 's',
            'data' => ['n' => 1],
            'stamps' => [],
        ]);
        $t->setApiKey('b');
        $this->expectException(RuntimeException::class);
        $t->openPublic($sealed);
    }
}
