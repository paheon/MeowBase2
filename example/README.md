# MeowBase2 examples

[正體中文](README_zh-Hant.md)

These scripts show four ways to use the framework. The full sample site is `index.php` at the project root.

| Script | Kind | How to run |
| --- | --- | --- |
| `web-page.php` | Simple HTML page | `php -S 127.0.0.1:8081 example/web-page.php` then open `/` |
| `web-app.php` | Small application | `php -S 127.0.0.1:8082 example/web-app.php` then open `/notes` |
| `api.php` | JSON API | `php -S 127.0.0.1:8083 example/api.php` then `php example/api-client.php http://127.0.0.1:8083` |
| `cli-app.php` | CLI | `php example/cli-app.php status` |
| `api-client.php` | CLI client for the sample API | `php example/api-client.php` |
| `demo.php` | Module walkthrough | `php example/demo.php` |

CLI examples write to stdout or stderr and choose their own exit code. They do not call `Response::send()` or `webRun()`.

The standalone web examples turn the route cache off so they do not reuse a recipe saved by another front controller.
