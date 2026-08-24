<?php
/**
 * EventList.php - MeowBase2 Component Event List Trait
 *
 * Register, trigger and unregister named event callbacks on a host object.
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2\Trait
 */
namespace Paheon\MeowBase2\Trait;

trait EventList {

    protected array $eventList = [];
    protected int $eventSerial = 1;

    public function registerEvent(string $event, callable $callback): int {
        $this->eventList[$event][$this->eventSerial] = $callback;
        return $this->eventSerial++;
    }

    /**
     * @param array<string, mixed> $args
     * @return array<int, mixed>
     */
    public function triggerEvent(string $event, mixed $caller = null, array $args = []): array {
        $result = [];
        if (!isset($this->eventList[$event])) {
            return $result;
        }

        foreach ($this->eventList[$event] as $handlerID => $callback) {
            $payload = ['event' => $event, 'caller' => $caller, 'handlerID' => $handlerID] + $args;
            $result[$handlerID] = call_user_func_array($callback, [$payload]);
        }

        return $result;
    }

    public function unregisterEvent(string $event, int $handlerID = 0): bool {
        if (!isset($this->eventList[$event])) {
            return false;
        }

        if ($handlerID > 0) {
            unset($this->eventList[$event][$handlerID]);
        } else {
            unset($this->eventList[$event]);
        }

        return true;
    }
}
