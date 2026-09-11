# MeowBase2 使用指南

[English](README.md)

這是 MeowBase2 使用指南的正體中文目錄。

- **說明：** 各篇對應 `meowbase/` 套件（加上 `Core`）。
- **結構：** 每篇與 [Queue](zh-Hant/Queue.md) 相同：設計理念 → 運作原理 → **生命週期**（流程 + 步驟）→ 使用說明 → **應用例子**（實際情境）→ API／設定參考。


| 群組          | 正體中文                              | English                 | 摘要                                                                         |
| ----------- | --------------------------------- | ----------------------- | -------------------------------------------------------------------------- |
| Core        | [zh-Hant](zh-Hant/Core.md)        | [en](en/Core.md)        | 生命週期：啟動 + `MeowBase::webRun()` 事件；Container、Config                            |
| API         | [zh-Hant](zh-Hant/API.md)         | [en](en/API.md)         | JsonAPI 請求／回應生命週期                                                          |
| Cache       | [zh-Hant](zh-Hant/Cache.md)       | [en](en/Cache.md)       | findItem → set/tag/save；CacheFactory                                       |
| CachedDB    | [zh-Hant](zh-Hant/CachedDB.md)    | [en](en/CachedDB.md)    | Cache-aside 資料庫；CSV/SQL + factory                                          |
| DataSource  | [zh-Hant](zh-Hant/DataSource.md)  | [en](en/DataSource.md)  | 陣列管線：SQL／CSV／JSON／API                                                    |
| CsvDB       | [zh-Hant](zh-Hant/CsvDB.md)       | [en](en/CsvDB.md)       | 檔案 CSV 儲存；CRUD / queue / orderBy                                           |
| DTree       | [zh-Hant](zh-Hant/DTree.md)       | [en](en/DTree.md)       | 建樹 → 路徑 → iterator                                                         |
| HTML        | [zh-Hant](zh-Hant/HTML.md)        | [en](en/HTML.md)        | Request / Response；以事件串接 `send()`                                          |
| Mail        | [zh-Hant](zh-Hant/Mail.md)        | [en](en/Mail.md)        | Mailer 寄送／非同步；MailBox IMAP                                                 |
| Model       | [zh-Hant](zh-Hant/Model.md)       | [en](en/Model.md)       | 可選 Model；由 `MeowBase::webRun()` 執行 Controller                                  |
| ProcessPool | [zh-Hant](zh-Hant/ProcessPool.md) | [en](en/ProcessPool.md) | start/tick/stop；EXIT_HAD_WORK / IDLE                                       |
| Profiler    | [zh-Hant](zh-Hant/Profiler.md)    | [en](en/Profiler.md)    | record → report；記憶體／檔案驅動                                                   |
| Queue       | [zh-Hant](zh-Hant/Queue.md)       | [en](en/Queue.md)       | Transport + Dispatcher/Receiver/Worker；`bin/queue.php` |
| Router      | [zh-Hant](zh-Hant/Router.md)      | [en](en/Router.md)      | Handler 鏈 → Controller；快取；RouteException                                   |
| SysLog      | [zh-Hant](zh-Hant/SysLog.md)      | [en](en/SysLog.md)      | PSR-3 + backTrace；Log/SysLog 設定注意                                          |
| Tools       | [zh-Hant](zh-Hant/Tools.md)       | [en](en/Tools.md)       | File、Mime、Password、PHPTools、Url                                            |
| Trait       | [zh-Hant](zh-Hant/Trait.md)       | [en](en/Trait.md)       | PropertyCtrl、EventList、ErrorCtrl                                           |
| UserCtrl    | [zh-Hant](zh-Hant/UserCtrl.md)    | [en](en/UserCtrl.md)    | 登入 → 權限 → 登出                                                               |


