# MeowBase2

[English](README.md)

MeowBase2 是一套輕量的 PHP 框架，同時支援 Web 與 CLI。設計模組化、依賴關係明確：以 PHP-DI 容器管理物件生命週期，`MeowBase` 負責啟動 Config、SysLog、Profiler，並在 Web 環境準備 Request / Router / Response；應用資料放在 `meow-data/`。

框架刻意避開隱藏的全域狀態與深層繼承。服務以組合方式注入、設定來自 PHP 檔，生命週期則透過事件串接，讓應用自行決定何時執行 Model、何時送出 Response。

[完整使用指南](docs/user-guide/README_zh-Hant.md)

## 檔案架構

Composer 把 `Paheon\MeowBase2\` 對應到 `meowbase/`，把 `Paheon\MeowBase2\App\` 對應到 `meow-app/`。應用設定與執行期資料放在 `meow-data/`。本機檔案（`vendor/`、`composer.lock`、快取／日誌內容、`myconfig.php` 覆寫）不會進版本庫。

```text
.
├── index.php              Web 入口
├── composer.json          依賴與 PSR-4 自動載入
├── phpunit.xml            PHPUnit 設定
├── PathConfig.php         可選：覆寫資料目錄路徑
├── ht.access              Apache 轉寫範本（實際 `.htaccess` 僅本機）
├── LICENSE
├── ChangeLog
├── README.md
├── README_zh-Hant.md
├── .gitignore
├── bin/                   CLI 入口
│   ├── queue.php          Queue worker／dispatcher
│   ├── queueStatus.php    Queue 狀態監控
│   ├── PathConfig.php
│   ├── RunAllTest.bat     Windows PHPUnit 輔助腳本
│   └── RunAllTest.sh      Unix PHPUnit 輔助腳本
├── meowbase/              框架原始碼
│   ├── MeowBase.php       應用中樞
│   ├── Config.php
│   ├── Container.php
│   ├── API/               JsonAPI 用戶端／伺服端輔助
│   ├── Cache/
│   ├── CachedDB/
│   ├── Controller/        Controller 基底與 ExceptionController
│   ├── CsvDB/
│   ├── DataSource/
│   ├── DTree/
│   ├── HTML/              Request / Response
│   ├── Mail/
│   ├── ProcessPool/
│   ├── Profiler/
│   ├── Queue/             Envelope、worker、transport
│   ├── Router/            Router、hop、handler、RouteException
│   ├── SysLog/
│   ├── Tools/
│   ├── Trait/             PropertyCtrl、EventList、ErrorCtrl
│   ├── UserCtrl/
│   └── View/
├── meow-app/              應用資產（`Paheon\MeowBase2\App\`、例外頁面）
├── meow-data/             納入版本的設定 + 空的執行期目錄
│   ├── .htaccess
│   ├── config/            各元件編號 PHP 設定（`000-*.php`）
│   ├── cache/             佔位（僅 `.gitkeep`）
│   ├── db/
│   ├── log/
│   ├── spool/
│   └── tmp/
├── docs/user-guide/       使用指南（English 與正體中文）
├── example/               範例腳本（`web-page.php`、`web-app.php`、`api.php`、`cli-app.php`、`demo.php`）
└── tests/                 PHPUnit 測試與 fixtures
```

---

## Core

Core 是啟動層。`Container`（PHP-DI）負責建立共享或每次新建的服務，避免散落各處的單例。`Config` 掃描 `meow-data/config/`、合併 PHP 設定檔，並以斜線路徑存取。`MeowBase` 是中樞：載入設定、接上 SysLog 與 Profiler，Web 模式再準備 Request、Router、Response。

`webRun()` 以事件驅動 Web 生命週期（`onBeforeRouting`、`onAfterRouting`、`onBeforeController`、`onBeforeResponse` 等）。它會呼叫 `Router::route()`、用 `routeInfo` 實例化 Controller、執行指定 action，再 `response->send()`。CLI 通常設 `webAccess = false`，不必呼叫 `webRun()`。

[使用指南](docs/user-guide/zh-Hant/Core.md)

## API

`JsonAPI` 是 PHP cURL 的精簡封裝，用來呼叫 HTTP JSON API，也在 MeowBase2 作為提供者時輸出 JSON。設計目標是減少樣板程式：由同一個物件組裝 URL、標頭、逾時與 SSL，再把回應本文與標頭分開。

伺服端用 `response()` 設定 `Content-Type: application/json` 並編碼內容。可選的 `getUserApiKey()`、`compareApiKey()` 用來核對進來的 API key，不必另建一套驗證堆疊。

[使用指南](docs/user-guide/zh-Hant/API.md)

## Cache

Cache 把 Symfony 的標籤感知快取（檔案、Array、Memcached、Redis）收成一套偏 Active Record 的小 API。重點是隔離與可預期：鍵會被清理、項目以 `siteID` 標籤分站，避免環境互相汙染，並能一次失效整組相關項目。

`findItem()` 載入目前項目；`set()`、`tag()`、`expiresAfter()`、`save()` 都作用在該項目上。適合快取昂貴查詢（或交給 CachedDB 自動做）、API 回應，或跨請求共享狀態。

[使用指南](docs/user-guide/zh-Hant/Cache.md)

## CachedDB

CachedDB 是 cache-aside 資料層：同一套 Medoo 風格 API 可走 SQL（`CachedDBSQL`）或 CSV（`CachedDBCSV`）。用意是換儲存引擎不必改存取程式，讀取可快取，寫入時也不會忘記清快取。

讀取（`select`、`get`、`has`、`count` 等）會產生確定性快取鍵。未命中時查引擎、寫入快取，並以資料表名稱標籤。寫入且 `$autoClear = true` 時會清掉該表標籤下的項目，避免回傳過期資料。

[使用指南](docs/user-guide/zh-Hant/CachedDB.md)

## DataSource

DataSource 把 SQL、CSV（透過 CachedDB）、JSON 檔、序列化陣列與 JSON API 統一成陣列，並套用欄位對應、驗證與計算欄位。寫入依 adapter 選擇性支援。v1 沒有 factory：每個資源建構一個 DataSource，傳入 `MeowBase`、adapter 與 schema。

[使用指南](docs/user-guide/zh-Hant/DataSource.md)

## CsvDB

CsvDB 把 CSV 當成記憶體中的資料表：標頭、內建 `csvRowID` / `csvCreate` / `csvUpdate`、搜尋，以及 Medoo 風格的 `orderBy`。讓中小型資料能放在檔案裡、不必架 SQL，同時作為 CachedDBCSV 的底層引擎。

單行程工具可直接 `load()` / `setRow()` / `save()`。Web 併發寫入應使用 `queueAppend` / `queueUpdate` / `queueDelete`，再 `runQueue()`：以檔案獨佔鎖套用批次並覆寫，避免請求互相覆蓋。

[使用指南](docs/user-guide/zh-Hant/CsvDB.md)

## DTree

DTree 是記憶體樹，用來表達選單、目錄、組織圖等層級資料——扁平陣列不夠用時才需要。節點有親子連結與任意 `data`；路徑用 `/`（絕對從根、相對從目前節點）。Iterator 可 DFS 或 BFS，走整棵或子樹。

序列化可帶 HMAC，放進 session 或 cookie 時能察覺竄改。清單請用普通陣列；需要路徑導覽、有序走訪、搬移／複製節點時再用 DTree。

[使用指南](docs/user-guide/zh-Hant/DTree.md)

## HTML

HTML 群組用 `Request` 與 `Response` 取代直接操作 `$_SERVER`、`header()`、`echo`。`Request` 把方法、主機、路徑、查詢、IP 正規成一致的 `info`。`Response` 依 HTML、JSON、檔案下載或轉址準備狀態碼、Content-Type、標頭與本文，再以 `send()` 送出。

這些物件在 `webAccess` 開啟時建立。Router 依 Request 匹配；`MeowBase::webRun()` 在 controller action 之後會呼叫 `Response::send()`。

[使用指南](docs/user-guide/zh-Hant/HTML.md)

## Mail

Mail 以 PHPMailer（`Mailer`）寄信、以 Webklex PHPIMAP（`MailBox`）讀 IMAP。工廠從設定注入，讓寄收與全域狀態脫鉤、便於測試。

同步寄送走 SMTP / Sendmail / mail()。開啟 `async` 時，`Mailer` 把 `mail.send` 以射後不理排進 Queue，Web 請求可立刻返回；由 CLI 或 ProcessPool worker（`bin/queue.php`）在背景投遞。應用需要讀取、解析或處理來信時使用 `MailBox` 切換帳號與資料夾。

[使用指南](docs/user-guide/zh-Hant/Mail.md)

## Model

`Model` 是供 Controller 使用的應用邏輯基底類別。子類可取得 `MeowBase` 實例、以 `PropertyCtrl` 保護屬性、以 `ErrorCtrl` 統一錯誤。

路由解析的是 Controller，不是 Model。Controller 可自行建構並呼叫 `$model->run()`。預設 `run()` 會觸發 `onModelRunBegin` 與 `onModelRunEnd` 供掛鉤。

[使用指南](docs/user-guide/zh-Hant/Model.md)

## ProcessPool

ProcessPool 是輕量、與作業系統無關的 PHP 子程序監督器。它是通用元件：子程序帶 worker 旗標啟動（預設 `--single`），以結束碼回報負載，並不內嵌某一套 Queue。

池內維持 `workerMin` 待命 worker（掛掉會重啟），並依 `EXIT_HAD_WORK`（0）擴充、`EXIT_IDLE`（10）或其他碼縮減，上限 `workerMax`。閒置時會定期派出一顆 burst 探測。管道一律排空以免阻塞；`logChildOutput` 可在結束時記錄 stdout/stderr。

[使用指南](docs/user-guide/zh-Hant/ProcessPool.md)

## Profiler

Profiler 用來量測時間花在哪：在標記點 `record()`，再產出各段耗時與佔比。預設 `Profiler` 存在記憶體（負擔小）。`ProfilerFile` 隨記隨寫，適合長時間或記憶體吃緊、記憶體紀錄會膨脹的流程（檔案 I/O 會稍微影響數字）。

`ProfilerFactory` 依設定建立驅動。典型用法是在 `index.php` 或 `demo.php` 開頭記下起始時間，在昂貴工作前後打標，請求結束時出報告。

[使用指南](docs/user-guide/zh-Hant/Profiler.md)

## Queue

Queue 把傳輸、分發、處理分開，讓同一種工作形狀能在行程內或跨機器使用。每件工作都是 `QueueEnvelope`（id、type、service、payload、stamps）。傳輸包含記憶體（測試）、檔案、APCu（`shm`）、Memcached、Redis，以及 socket broker。

`QueueDispatcher` 負責生產：射後不理、RPC 式 `ask` / `waitForResponse`，或非阻塞 `onResponse` + `tick()`。`QueueReceiver` 搭配 `QueueWorker` 消費、執行 handler（直接註冊或從容器解析），必要時走回應通道回覆。CLI 統一為 `bin/queue.php`（可省略 `--type` 使用 Config `Queue.driver`；透過 `MailSendHandler` 處理 `mail.send`）。可選 `apiKey` 以 AES-256-GCM 密封 envelope 的 `data`；路由用的中繼資料維持明文。

[使用指南](docs/user-guide/zh-Hant/Queue.md)

## Router

Router 把 HTTP 請求轉成 controller 配方 `{controller, action, routeInfo}`：依序走 hops，第一個非 SKIP 結果獲勝。`MeowBase::webRun()` 實例化 Controller 並呼叫指定 action。

無人配對或 hop 回傳終端整數時，由 `RouteException::handle()` 提供後備配方（404、錯誤）。可選路由快取讓熱門且穩定的 URL 跳過 hop 巡覽；查詢與寫入都在 `route()` 內部完成。

[使用指南](docs/user-guide/zh-Hant/Router.md)

## SysLog

SysLog 是建在 Katzgrau KLogger 上的 PSR-3 日誌，可附帶 backtrace，方便看出**哪一行**寫下紀錄。標準方法（`info`、`debug`、`error` 等）不帶追蹤；`sysLog()`、`sysLogContext()`、`log()` 可依設定在訊息前後加上堆疊。門檻值避免過低層級寫進磁碟。

`SysLogFactory` 讀取設定裡的 `Log` 區段。啟動後實例為 `$meow->log`，一般使用不必手動 new。

[使用指南](docs/user-guide/zh-Hant/SysLog.md)

## Tools

Tools 是彼此獨立的工具，不是一條流水線。設計目的是把路徑、URL、MIME、密碼與環境查詢從全域命名空間與隨手寫的 regex 裡抽離。

- **File** — 目錄、唯一暫存檔、遞迴刪除、ZIP 壓縮／解壓  
- **Url** — 解析／組合，依 home URL 做相對 ↔ 絕對  
- **Mime** — 由副檔名或 `finfo` 解析類型與別名  
- **Password** — 依強度規則產生，並驗證／雜湊  
- **PHPTools** — CLI 或 Web、函式是否被停用、session 資訊、類別 dump

[使用指南](docs/user-guide/zh-Hant/Tools.md)

## Trait

Trait 讓 MeowBase2 在沒有深層繼承的情況下共用行為。任何類別 `use` 之後仍可保持精簡。

- **PropertyCtrl** — `__get` / `__set`、拒絕清單、對應、批次 get/set（`opSuccess`），以及用斜線路徑存取巢狀陣列  
- **EventList** — 同步具名事件（註冊、觸發、取消），用於生命週期掛鉤  
- **ErrorCtrl** — `lastError`，以及可選的 `throwException()`（可指定例外類別）

撰寫要與框架風格一致的 Model 或服務時使用這些 trait。

[使用指南](docs/user-guide/zh-Hant/Trait.md)

## UserCtrl

UserCtrl 在 CachedDB（SQL 或 CSV）之上做登入、群組與權限。儲存拆成 `User`、`UserGroup`、`UserPerm`；`UserManager` 是對外介面（session、登入、密碼、RBAC），呼叫端不必理會權限來自使用者或群組。

Web 與 CLI session 皆可用。需要登入、單一登入限制，或細到項目層級的權限、又不想綁死某套資料庫時使用。

[使用指南](docs/user-guide/zh-Hant/UserCtrl.md)

---

授權：MIT