# Task 4 Brief: ErrorCtrl migration — transports

**Source plan:** `docs/superpowers/plans/2026-08-17-queue-cli-smtp-errorctrl.md` Task 4

## Global Constraints

- Every class under `meowbase/Queue/Transport/` that currently `throw new` must use ErrorCtrl
- Also fix remaining raw throw in `QueueEnvelope::__unserialize` if still present (same pattern)
- Preserve exception class (InvalidArgumentException vs RuntimeException) via `exceptionClass`
- Preserve messages and previous-exception chaining where `$e` was passed as previous
- For `throwException` with previous: check if ErrorCtrl supports previous — it does (`throwException(string $message = "", int $code = 0, ?\Throwable $previous = null)`)
- Static helpers: use short-lived instance (QueueEnvelope::newLoader style) if needed
- **DO NOT commit**

## Files (all that still throw)

From grep: FileQueueTransport, MemoryQueueTransport, AbstractKeyedQueueTransport, ApcuQueueTransport, ApcuQueueStore, MemcachedQueueTransport, MemcachedQueueStore, RedisQueueTransport, RedisQueueStore, SocketQueueTransport, SocketQueueBroker, SocketQueueProtocol, SocketQueueSnapshot, InMemoryQueueKeyStore, plus QueueEnvelope unserialize

## Approach

1. Each class: `use ErrorCtrl`
2. Constructor: `$this->useException = true`; default `$this->exceptionClass = RuntimeException::class`
3. At InvalidArgument sites: set exceptionClass before throwException
4. For encode failures with previous: `$this->throwException($this->lastError, $code, $e)`

## Verify

```
php vendor/phpunit/phpunit/phpunit tests/QueueTest.php tests/ApcuQueueTransportTest.php tests/MemcachedQueueTransportTest.php tests/RedisQueueTransportTest.php tests/SocketQueueTransportTest.php tests/QueueCliTypeTest.php tests/QueueDispatcherEventsTest.php
```

Expected: OK (skipped only when extensions/services unavailable)

After migration, `rg "throw new" meowbase/Queue` should show zero hits (or only comments).

## Report

`.superpowers/sdd/task-4-errorctrl-transport-report.md`
