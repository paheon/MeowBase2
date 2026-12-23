# MeowBase2 範例

[English](README.md)

這些腳本展示框架的四種用法。完整範例網站是專案根目錄的 `index.php`。

| 腳本 | 類型 | 執行方式 |
| --- | --- | --- |
| `web-page.php` | 簡單 HTML 頁 | `php -S 127.0.0.1:8081 example/web-page.php`，然後打開 `/` |
| `web-app.php` | 小型應用 | `php -S 127.0.0.1:8082 example/web-app.php`，然後打開 `/notes` |
| `api.php` | JSON API | `php -S 127.0.0.1:8083 example/api.php`，然後執行 `php example/api-client.php http://127.0.0.1:8083` |
| `cli-app.php` | CLI | `php example/cli-app.php status` |
| `api-client.php` | 呼叫範例 API 的 CLI 客戶端 | `php example/api-client.php` |
| `demo.php` | 模組示範 | `php example/demo.php` |

CLI 範例把結果寫到 stdout 或 stderr，並自行決定結束碼。它們不呼叫 `Response::send()`，也不呼叫 `webRun()`。

獨立的網頁範例會關掉路由快取，避免沿用另一個前端控制器存下的配方。
