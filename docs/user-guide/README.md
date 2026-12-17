# MeowBase2 User Guide

[正體中文](README_zh-Hant.md)

This is the English index for the MeowBase2 User Guide.

- **Note:** These guides mirror the `meowbase/` packages (+ `Core`).
- **Structure:** Each guide follows the same layout as [Queue](en/Queue.md): Design Philosophy → How it works → **Lifecycle** (flow + steps) → Usage → **Examples** (real scenarios) → API / Config reference.


| Group       | English                 | 正體中文                              | Summary                                                                       |
| ----------- | ----------------------- | --------------------------------- | ----------------------------------------------------------------------------- |
| Core        | [en](en/Core.md)        | [zh-Hant](zh-Hant/Core.md)        | Lifecycle: bootstrap + `MeowBase::webRun()` events; Container, Config            |
| API         | [en](en/API.md)         | [zh-Hant](zh-Hant/API.md)         | JsonAPI request/response lifecycle                                            |
| Cache       | [en](en/Cache.md)       | [zh-Hant](zh-Hant/Cache.md)       | findItem → set/tag/save; CacheFactory                                         |
| CachedDB    | [en](en/CachedDB.md)    | [zh-Hant](zh-Hant/CachedDB.md)    | Cache-aside DB; CSV/SQL + factory                                             |
| DataSource  | [en](en/DataSource.md) | [zh-Hant](zh-Hant/DataSource.md) | Array pipeline over SQL/CSV/JSON/API |
| CsvDB       | [en](en/CsvDB.md)       | [zh-Hant](zh-Hant/CsvDB.md)       | File CSV store; CRUD / queue / orderBy                                        |
| DTree       | [en](en/DTree.md)       | [zh-Hant](zh-Hant/DTree.md)       | Tree build → path → iterator                                                  |
| HTML        | [en](en/HTML.md)        | [zh-Hant](zh-Hant/HTML.md)        | Request / Response; wire `send()` via events                                  |
| Mail        | [en](en/Mail.md)        | [zh-Hant](zh-Hant/Mail.md)        | Mailer send / async; MailBox IMAP                                             |
| Model       | [en](en/Model.md)       | [zh-Hant](zh-Hant/Model.md)       | Optional Model; Controllers run via `MeowBase::webRun()`                         |
| ProcessPool | [en](en/ProcessPool.md) | [zh-Hant](zh-Hant/ProcessPool.md) | start/tick/stop; EXIT_HAD_WORK / IDLE                                         |
| Profiler    | [en](en/Profiler.md)    | [zh-Hant](zh-Hant/Profiler.md)    | record → report; memory / file drivers                                        |
| Queue       | [en](en/Queue.md)       | [zh-Hant](zh-Hant/Queue.md)       | Transports + Dispatcher/Receiver/Worker; `bin/queue.php` |
| Router      | [en](en/Router.md)      | [zh-Hant](zh-Hant/Router.md)      | Handler chain → Controller; security chain before cache; RouteException       |
| SysLog      | [en](en/SysLog.md)      | [zh-Hant](zh-Hant/SysLog.md)      | PSR-3 + backTrace; Log/SysLog config note                                     |
| Tools       | [en](en/Tools.md)       | [zh-Hant](zh-Hant/Tools.md)       | File, Mime, Password, PHPTools, Url                                           |
| Trait       | [en](en/Trait.md)       | [zh-Hant](zh-Hant/Trait.md)       | PropertyCtrl, EventList, ErrorCtrl                                            |
| UserCtrl    | [en](en/UserCtrl.md)    | [zh-Hant](zh-Hant/UserCtrl.md)    | Session, API key, and JWT through authenticate(); then permission             |


