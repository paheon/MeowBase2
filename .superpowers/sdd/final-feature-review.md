# Final whole-feature review: Queue CLI unification + smtpQueue + ErrorCtrl

**Date:** 2026-08-17  
**Assessment:** **Needs work**

## Strengths

- `bin/queue.php` and `bin/smtpQueue.php` are thin entrypoints sharing `QueueCliRunner`; strict generic CLI type selection and smtp config fallback are cleanly separated by `allowConfigDriverDefault`.
- Driver normalization is centralized in `QueueFactory::resolveDriverType()`, including the required `apcu` → `shm` alias and preservation of `InvalidArgumentException`.
- The main CLI supervisor correctly propagates `--type=<resolved driver>` to child workers, and socket `--broker` is restricted to the socket driver.
- `smtpQueue.php` reaches the normal worker factory, where `MailerFactory::registerQueueHandlers()` registers `mail.send`; it does not duplicate handler setup.
- Queue core and transport code contains no raw `throw new`; migrated paths consistently set `lastError`, choose an exception class, and call `throwException()`.
- Documentation, demo, and ChangeLog describe the unified commands in both English and Traditional Chinese. Historical ChangeLog references are appropriately retained.
- Fresh verification passed: **62 tests, 196 assertions** across CLI type, mail handler/mailer, Queue, ProcessPool, and dispatcher-event tests. Key feature files also pass `php -l`.

## Critical issues

None.

## Important issues

### 1. Deprecated `QueueProcessPool` compatibility wrapper cannot be constructed

`QueueProcessPool::__construct()` calls the new parent constructor with the old argument order:

- `QueueProcessPool.php:28-33` passes `$phpBinary` as the first argument.
- `ProcessPool::__construct()` requires a `SysLog` object as its first argument.

Any legacy caller using the documented compatibility constructor will immediately receive a `TypeError`. This contradicts the class's stated purpose as a compatibility wrapper. Either add/obtain a logger while preserving the legacy constructor, or remove the wrapper and clearly make the API break explicit.

### 2. `ProcessPool` ErrorCtrl paths are disabled

`ProcessPool` uses `ErrorCtrl` and calls `throwException()` for invalid constructor arguments, invalid modes, and process-spawn failures, but its constructor never sets `$this->useException = true`. Consequently these failure paths do not throw:

- invalid constructor state survives initialization;
- an invalid mode can continue into command construction;
- a failed `proc_open()` can return silently after only setting `lastError`.

Enable ErrorCtrl in the constructor and set a sensible default `exceptionClass`; retain site-specific `InvalidArgumentException` / `RuntimeException` selection. Add direct failure-path tests.

### 3. `QueueFactory::createProcessPool()` does not propagate the queue type

The unified `queue.php` requires `--type`, but `QueueFactory::createProcessPool()` builds worker arguments with only `--sleep`. If callers use this public factory with `bin/queue.php`, every child is launched with `--single` but without `--type`, so it exits at CLI validation instead of consuming jobs.

`QueueCliRunner::runSupervisor()` handles this correctly; the factory should likewise resolve `queueConfig['driver']` and include `--type=<driver>`. Extend the existing factory command test to assert this argument.

## Minor issues

- The deferred carryover remains: there is no direct test for the real `--broker` branch or an end-to-end assertion that supervisor child argv preserves `--type`.
- Memcached transport coverage remains environment-dependent/flaky as previously documented.
- Queue API docs list `QueueFactory::createProcessPool(..., ?string $phpBinary = null)` but omit its newer `$log` and `$logChildOutput` parameters in the signature table.
- The historical `FileQueue` ChangeLog line is intentional and is not a stale runtime reference.

## Assessment

**Needs work.** The primary unified CLI and smtp worker paths are well structured and the focused suite is green, but the process-pool compatibility and ErrorCtrl defects are real runtime failures, and the public QueueFactory pool path cannot launch the newly required typed CLI correctly. Fix the three Important issues before declaring the whole feature ready.

## Short summary / 短摘要

**EN:** The main Queue CLI/smtpQueue implementation is coherent and focused tests pass, but three ProcessPool integration defects make the whole feature not ready yet.  
**中文:** Queue CLI／smtpQueue 主流程設計一致，重點測試亦通過；但 ProcessPool 整合仍有三項實際缺陷，因此整體功能尚未可交付。
