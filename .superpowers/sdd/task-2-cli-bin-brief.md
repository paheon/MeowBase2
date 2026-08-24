# Task 2 Brief: bin/queue.php + smtpQueue; delete old scripts

**Source plan:** `docs/superpowers/plans/2026-08-17-queue-cli-smtp-errorctrl.md`

## Global Constraints

- Delete old `bin/*Queue.php` scripts (no thin wrappers)
- `smtpQueue` default type = Config `Queue.driver`; optional `--type=` override
- `queue.php` requires `--type` (allowConfigDriverDefault=false)
- `smtpQueue` passes allowConfigDriverDefault=true
- MailSendHandler via QueueFactory::createWorker (do not re-register in bin scripts)
- **DO NOT commit**

## Prerequisites (Task 1 done)

- `QueueFactory::resolveDriverType()`
- `QueueCliRunner::run(..., bool $allowConfigDriverDefault = false)`
- `QueueCliRunner::resolveCliDriver(..., bool $allowConfigDriverDefault = false)`
- Socket broker already in runner when `--broker` + type=socket

## Deliverables

**Create:**
- `bin/queue.php` — `QueueCliRunner::run($meow, $container, '', __FILE__, 'Queue', false);`
- `bin/smtpQueue.php` — same with log prefix `SmtpQueue` and `$allowConfigDriverDefault = true`

**Delete:**
- `bin/FileQueue.php`, `bin/ApcuQueue.php`, `bin/MemcachedQueue.php`, `bin/RedisQueue.php`, `bin/SocketQueue.php`

**Update tests** that hardcode `FileQueue.php` path strings:
- `tests/QueueTest.php`
- `tests/ProcessPoolTest.php`
→ use `queue.php` in path assertions

## Verify

```
php -l bin/queue.php
php -l bin/smtpQueue.php
php bin/queue.php 2>&1   # expect missing --type error / non-zero
php vendor/phpunit/phpunit/phpunit tests/QueueCliTypeTest.php tests/QueueTest.php tests/ProcessPoolTest.php
```

## Report

Write to: `.superpowers/sdd/task-2-cli-bin-report.md`
