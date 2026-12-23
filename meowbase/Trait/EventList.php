<?php
/**
 * EventList.php - Synchronous named events
 *
 * registerEvent(), triggerEvent(), unregisterEvent(). Lifecycle hooks
 * (onBeforeRouting, onModelRunBegin, ...) are this trait on MeowBase and Model.
 * Callbacks run in-process in registration order.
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

    /**
     * Registers $callback for $event and returns a handler id that can later be used to unregister it.
     * Handler ids increase for the lifetime of this object.
     */
    public function registerEvent(string $event, callable $callback): int {
        $this->eventList[$event][$this->eventSerial] = $callback;
        return $this->eventSerial++;
    }

    /**
     * Returns true when at least one handler is registered for $event.
     */
    public function hasEvent(string $event): bool {
        return isset($this->eventList[$event]);
    }

    /**
     * Invokes every handler for $event in registration order with a payload of event, caller, handlerID, and $args.
     * Returns handlerID => callback result, or null when no handlers are registered.
     *
     * @param array<string, mixed> $args
     * @return array<int, mixed>
     */
    public function triggerEvent(string $event, mixed $caller = null, array $args = []): ?array {
        if (!isset($this->eventList[$event])) {
            return null;
        }

        $result = [];
        foreach ($this->eventList[$event] as $handlerID => $callback) {
            $payload = ['event' => $event, 'caller' => $caller, 'handlerID' => $handlerID] + $args;
            $result[$handlerID] = call_user_func_array($callback, [$payload]);
        }

        return $result;
    }

    /**
     * Removes one handler when $handlerID is greater than 0, or all handlers for $event when it is 0.
     * Returns false when $event is not registered.
     */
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
