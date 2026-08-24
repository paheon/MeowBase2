# Task 5 Report: Docs, demo, ChangeLog

## Status
Complete. User-guide (en/zh-Hant Queue, Mail, ProcessPool), README, demo.php §20.9, and ChangeLog updated for unified `bin/queue.php --type=…` and `bin/smtpQueue.php`.

## Commits
None (per brief).

## Verify
- **rg** (`FileQueue.php|…|SocketQueue.php`, excluding superpowers): **0 hits** (exit 1, empty output).
- **PHPUnit** (`QueueCliTypeTest`, `MailSendHandlerTest`, `MailerTest`, `QueueTest`): **47 tests, 149 assertions — OK**.

## Self-review
- All brief file list touched; old per-driver bin script names removed from user-guide and demo.
- Mail lifecycle + example 2 document `php bin/smtpQueue.php` for async delivery.
- demo 20.9 smoke uses single `queue.php` with `--type=` per driver; socket broker hint updated.
- ChangeLog adds CLI unification + ErrorCtrl migration bullets.

## Concerns
- ChangeLog line 14 still records historical per-driver CLIs (pre-unification); intentional changelog history, not a runtime reference.
- Memcached integration tests may skip/fail locally without daemon (unchanged; not in this task’s PHPUnit set).

## Report path
`.superpowers/sdd/task-5-docs-report.md`
