# MeowBase2 使用指南

[English](README.md)

MeowBase2 是 PHP 8.2 框架，可用來做四類程式：JSON API、網頁應用、HTML 頁面，以及 CLI 工具。同一個 `MeowBase` 會載入設定、日誌和服務。網頁請求接著經過 `Router` 和 `Controller`。CLI 腳本使用同一套服務，並自行決定輸出和結束碼。CLI 程式不必呼叫 `Response::send()`。

## 從這裡開始

1. 讓網站伺服器指向專案根目錄。`index.php` 是範例前端控制器。
2. 打開 `/` 看範例首頁，`/notes` 看小型應用，`/login` 看登入表單，`/api/health` 看 JSON。
3. 執行 `php example/cli-app.php status`，看一個把結果寫到 stdout 的 CLI 範例。
4. 見 `example/README_zh-Hant.md`，裡面有簡單頁面、筆記應用、JSON API 和 CLI 範例。
5. 執行 `php example/demo.php`，看完整的模組示範。

`index.php` 裡的範例路由：

| 路徑 | 展示內容 |
| --- | --- |
| `GET /` | 由 `meow-app/view` 渲染的 HTML 頁 |
| `GET` 與 `POST /notes` | 應用表單、CSRF token、JSON 檔案儲存 |
| `GET` 與 `POST /login` | 登入表單。登入成功需要 UserCtrl 資料庫 |
| `GET /api/health` | 由 `Controller::json()` 回傳的 JSON |
| `POST /api/echo` | 用 `Request::getJson()` 讀取 JSON 正文 |
| `GET` 與 `POST /api/notes` | JSON 列表與新增 |

`index.php` 會呼叫 `buildSecurityChain()`，因此 CORS、速率限制和正文大小檢查會執行。它沒有傳入 `UserManager`，所以這些範例路由不要求登入。需要認證的路由再傳入 `UserManager`。

## 一次網頁請求如何執行

1. `index.php` 建立容器和 `MeowBase`。
2. `Request` 記錄 method、path、query、header 和 `REMOTE_ADDR`。受信任的 proxy 可以改寫客戶端 IP。
3. `webRun()` 呼叫 `Router::route()`。安全鏈在路由快取之前執行。
4. 命中的 controller action 回傳 `Response`。
5. `webRun()` 套用安全標頭，並只呼叫一次 `Response::send()`。

讀取正文可用 `getRawBody()`、`getJson()`、`getPost()`、`getFiles()` 或 `input()`。使用 session 的表單應呼叫 `csrfField()` 和 `csrfValid()`。

## CLI 程式如何執行

照常建立 `MeowBase`。在 CLI 下，`request`、`router`、`response` 保持 null。讀取 `argv`，使用 Config、Model、Queue 或 Mail，把結果寫到 stdout 或 stderr，再用自己的碼 `exit`。`bin/queue.php` 是佇列 worker。`example/cli-app.php` 是小型命令範例。CLI 不要呼叫 `webRun()`。

## 指南目錄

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
| HTML        | [zh-Hant](zh-Hant/HTML.md)        | [en](en/HTML.md)        | Request 正文、Response，以及 `send()`                                          |
| Mail        | [zh-Hant](zh-Hant/Mail.md)        | [en](en/Mail.md)        | Mailer 寄送／非同步；MailBox IMAP                                                 |
| Model       | [zh-Hant](zh-Hant/Model.md)       | [en](en/Model.md)       | 可選 Model；由 `MeowBase::webRun()` 執行 Controller                                  |
| ProcessPool | [zh-Hant](zh-Hant/ProcessPool.md) | [en](en/ProcessPool.md) | start/tick/stop；EXIT_HAD_WORK / IDLE                                       |
| Profiler    | [zh-Hant](zh-Hant/Profiler.md)    | [en](en/Profiler.md)    | record → report；記憶體／檔案驅動                                                   |
| Queue       | [zh-Hant](zh-Hant/Queue.md)       | [en](en/Queue.md)       | Transport + Dispatcher/Receiver/Worker；`bin/queue.php` |
| Router      | [zh-Hant](zh-Hant/Router.md)      | [en](en/Router.md)      | Handler 鏈 → Controller；快取前的安全鏈；RouteException                         |
| SysLog      | [zh-Hant](zh-Hant/SysLog.md)      | [en](en/SysLog.md)      | PSR-3 + backTrace；Log/SysLog 設定注意                                          |
| Tools       | [zh-Hant](zh-Hant/Tools.md)       | [en](en/Tools.md)       | File、Mime、Password、PHPTools、Url                                            |
| Trait       | [zh-Hant](zh-Hant/Trait.md)       | [en](en/Trait.md)       | PropertyCtrl、EventList、ErrorCtrl                                           |
| UserCtrl    | [zh-Hant](zh-Hant/UserCtrl.md)    | [en](en/UserCtrl.md)    | Session、API key、JWT 經 authenticate()，再檢查權限                           |
