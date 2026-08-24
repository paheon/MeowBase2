# Task 3 Brief: ErrorCtrl migration — core Queue classes

**Source plan:** `docs/superpowers/plans/2026-08-17-queue-cli-smtp-errorctrl.md` Task 3

## Global Constraints

- Pattern: `use ErrorCtrl`; set `useException=true`; set `exceptionClass` to InvalidArgumentException or RuntimeException as appropriate; `lastError` then `throwException($this->lastError, $code)`
- Match existing `QueueEnvelope` style
- Exception *types* must stay equivalent so PHPUnit expectations still pass
- **DO NOT commit**
- Do NOT migrate Transport/* in this task (Task 4)

## Files to modify

- `meowbase/Queue/QueueDispatcher.php`
- `meowbase/Queue/QueueWorker.php`
- `meowbase/Queue/QueueReceiver.php` (only if it throws)
- `meowbase/Queue/QueueFactory.php` (remaining raw throws after Task 1)
- `meowbase/Queue/QueueProcessPool.php` if present and throws

## Pattern example

```php
$this->exceptionClass = InvalidArgumentException::class;
$this->useException = true;
$this->lastError = '…';
$this->throwException($this->lastError, $code);
```

## Unchanged

Handler exceptions inside `QueueWorker::processEnvelope` still drive nack/fail/retry (catch Throwable) — do not break that.

## Verify

```
php vendor/phpunit/phpunit/phpunit tests/QueueTest.php tests/QueueDispatcherEventsTest.php tests/QueueCliTypeTest.php
```

## Report

`.superpowers/sdd/task-3-errorctrl-core-report.md`
