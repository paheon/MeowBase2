# Queue CLI + smtpQueue + ErrorCtrl SDD Progress

Governance: No git commits unless user requests. Working on main (user consented).

Task 1: complete (resolveDriverType + resolveCliDriver + --type worker args + socket broker in runner; review Approved; Important notes: broker/--type unit coverage deferred, QueueFactory may include prior MailerFactory wiring)

Task 2: complete (bin/queue.php + smtpQueue.php; old bin scripts deleted; review Approved)

Task 3: complete (ErrorCtrl on Dispatcher/Worker/Factory; review Approved; Transport deferred; QueueEnvelope::__unserialize still raw throw)

Task 4: complete (all Transport + Envelope throws via ErrorCtrl; zero throw new in meowbase/Queue; review Approved; Memcached env errors noted)

Task 5: complete (docs/demo/ChangeLog; review Approved)

All tasks 1-5 complete. Minor carryover: broker/--type unit coverage; Memcached env flaky; ChangeLog historical FileQueue line intentional.

Final review Important fixes applied (QueueProcessPool, ProcessPool useException, createProcessPool --type). Feature ready for integration decision.

---

# Queue Transport API Key SDD Progress

Governance: No git commits unless user requests. Working on main (user consented).
Plan: docs/superpowers/plans/2026-08-21-queue-transport-api-key.md
Spec: docs/superpowers/specs/2026-08-21-queue-transport-api-key-design.md

(Task completion lines appended below as reviews pass.)

Task 1: complete (QueueEnvelopeCrypto + tests; review Approved; Minor: malformed-blob test optional)

Task 2: complete (QueueTransportApiKey trait + tests; review Approved; Minor: trait-level crypto edge tests optional)

Task 3: complete (FileQueueTransport apiKey seal/open + FileQueueApiKeyTest; review Approved; Minor: receiveById quarantine/double-open notes)

Task 4: complete (AbstractKeyedQueueTransport apiKey; review Approved; Minor: findPendingId scan quarantine)

Task 5: complete (SocketQueueTransport apiKey; review Approved; Minor: decrypt-fail leaves broker processing)

Task 6: complete (QueueFactory + config apiKey; review Approved; Minor: only File factory test)

Task 7: complete (en + zh-Hant Queue.md apiKey docs; review Approved; Minor: no demo example)

Task 8: complete (focused suite 67→fixes 53 covering OK; final review Approved after Should-Fix patches; residual: Socket fail best-effort, factory File-only test, no demo)

All API Key tasks 1–8 complete. Feature ready for integration decision.
