<?php
/**
 * EventListTest.php - PHPUnit tests for EventList
 *
 * Covers register/trigger/unregister order and handler IDs.
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2
 */
declare(strict_types=1);

use Paheon\MeowBase2\Trait\EventList;
use PHPUnit\Framework\TestCase;

final class EventListFixture {
    use EventList;
}

final class EventListTest extends TestCase {

    public function testRegisterTriggerAndUnregisterEvent(): void {
        $host = new EventListFixture();
        $calls = [];

        $handlerId = $host->registerEvent('demo.event', static function (array $args) use (&$calls): string {
            $calls[] = $args;
            return 'ok';
        });

        $results = $host->triggerEvent('demo.event', $host, ['value' => 42]);

        self::assertSame('ok', $results[$handlerId]);
        self::assertCount(1, $calls);
        self::assertSame('demo.event', $calls[0]['event']);
        self::assertSame(42, $calls[0]['value']);
        self::assertSame($handlerId, $calls[0]['handlerID']);

        $host->unregisterEvent('demo.event', $handlerId);
        self::assertSame([], $host->triggerEvent('demo.event'));
    }

    public function testUnregisterEventRemovesAllHandlersWhenIdIsZero(): void {
        $host = new EventListFixture();

        $host->registerEvent('batch.event', static fn (): string => 'one');
        $host->registerEvent('batch.event', static fn (): string => 'two');
        self::assertCount(2, $host->triggerEvent('batch.event'));

        $host->unregisterEvent('batch.event');
        self::assertSame([], $host->triggerEvent('batch.event'));
    }
}
