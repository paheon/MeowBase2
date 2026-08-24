# Task 1 Brief: Driver type resolution + CLI runner API

**Source plan:** `docs/superpowers/plans/2026-08-17-queue-cli-smtp-errorctrl.md`

## Global Constraints (binding)

- Spec: `docs/superpowers/specs/2026-08-17-queue-cli-smtp-errorctrl-design.md`
- `apcu` CLI alias ≡ `shm` (`QueueFactory::DRIVER_SHM`)
- Exception *types* must remain equivalent for existing tests (`exceptionClass`)
- **Commits:** DO NOT commit unless user explicitly asks (skip all commit steps)
- Work in: `c:\Users\VincentLeung\Documents\MeowBase2` (main branch, user consented)

## Task 1: Driver type resolution + CLI runner API

**Files:**
- Modify: `meowbase/Queue/QueueFactory.php`
- Modify: `meowbase/Queue/QueueCliRunner.php`
- Create: `tests/QueueCliTypeTest.php`

**Interfaces:**
- Produces: `QueueFactory::resolveDriverType(string $type): string` — maps aliases (`apcu`→`shm`), validates against known drivers, throws via ErrorCtrl
- Produces: `QueueCliRunner::run(...)` accepts empty `$forcedDriver` meaning read `--type` / config
- Produces: `QueueCliRunner::resolveCliDriver(?string $forcedDriver, array $options, array $queueConfig, bool $allowConfigDriverDefault = false): string`
- Also add 6th param to `run`: `bool $allowConfigDriverDefault = false` (Task 2 will use it from smtpQueue)

### Steps (TDD)

1. Write failing tests in `tests/QueueCliTypeTest.php` (exact code from plan for resolveDriverType accept/reject). Also add tests for `resolveCliDriver`:
   - forced driver wins
   - `--type` from options when forced empty
   - config driver when `$allowConfigDriverDefault=true` and no type
   - throws when missing and allowConfig=false

2. Run: `php vendor/phpunit/phpunit/phpunit tests/QueueCliTypeTest.php` — expect FAIL

3. Implement `QueueFactory::resolveDriverType` with ErrorCtrl (plan code). Wire `createTransport` to use `resolveDriverType` for the driver string.

4. Extend `QueueCliRunner`:
   - `use ErrorCtrl`
   - Parse `type::` and `broker` in getopt
   - `resolveCliDriver` as above with `$allowConfigDriverDefault`
   - Supervisor worker args MUST include `--type=` + resolved driver
   - When broker flag set AND driver is socket: port broker loop from `bin/SocketQueue.php` into runner (do not delete SocketQueue.php yet — Task 2 deletes)

5. Re-run `tests/QueueCliTypeTest.php` — expect OK. Also run `tests/QueueTest.php` if ProcessPool args assertions need updating for `--type`.

6. Skip commit.

## Report

Write full report to: `.superpowers/sdd/task-1-cli-type-report.md`
Return only: Status, commits (none), one-line test summary, concerns, report path.
