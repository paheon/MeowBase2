# Task 5 Brief: Docs, demo, ChangeLog

**Source plan:** `docs/superpowers/plans/2026-08-17-queue-cli-smtp-errorctrl.md` Task 5

## Global Constraints

- Replace all runtime/docs references to old `bin/FileQueue.php`, `ApcuQueue.php`, `MemcachedQueue.php`, `RedisQueue.php`, `SocketQueue.php` with `bin/queue.php --type=…` or `bin/smtpQueue.php`
- Spec/plan history under docs/superpowers and .superpowers may keep old names
- **DO NOT commit**

## Files to modify

- `docs/user-guide/en/Queue.md`, `docs/user-guide/zh-Hant/Queue.md`
- `docs/user-guide/en/Mail.md`, `docs/user-guide/zh-Hant/Mail.md` — async worker: `php bin/smtpQueue.php`
- `docs/user-guide/en/ProcessPool.md`, `docs/user-guide/zh-Hant/ProcessPool.md`
- `docs/user-guide/README.md`
- `demo.php` section 20.9 CLI smoke → `queue.php --type=…`
- `ChangeLog` — add bullets:
  - Queue CLI: unify bin/*Queue.php into bin/queue.php --type=…; add bin/smtpQueue.php for mail.send
  - Queue: migrate throws to ErrorCtrl (lastError / exceptionClass / throwException)

## Example replacements

```text
php bin/queue.php --type=file --workers=2
php bin/queue.php --type=socket --broker
php bin/smtpQueue.php --type=file --workers=2
php bin/queue.php --type=apcu --workers=2
```

## Verify

```
rg "FileQueue\\.php|ApcuQueue\\.php|MemcachedQueue\\.php|RedisQueue\\.php|SocketQueue\\.php" --glob "!docs/superpowers/**" --glob "!.superpowers/**"
```

Expected: no remaining hits in docs/user-guide, demo.php, ChangeLog, bin, meowbase, tests (except historical SDD if any outside those globs).

Also run: `php vendor/phpunit/phpunit/phpunit tests/QueueCliTypeTest.php tests/MailSendHandlerTest.php tests/MailerTest.php tests/QueueTest.php`

## Report

`.superpowers/sdd/task-5-docs-report.md`
