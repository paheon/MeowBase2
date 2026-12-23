# MeowBase2 User Guide

[正體中文](README_zh-Hant.md)

MeowBase2 is a PHP 8.2 framework for four kinds of programs: a JSON API, a web application, an HTML page, and a CLI tool. The same `MeowBase` object loads config, logging, and services. A web request then goes through `Router` and a `Controller`. A CLI script uses the same services and chooses its own output and exit code. CLI programs do not have to call `Response::send()`.

## Start here

1. Point the web server at the project root. `index.php` is the sample front controller.
2. Open `/` for the sample home page, `/notes` for a small application, `/login` for the login form, and `/api/health` for JSON.
3. Run `php example/cli-app.php status` for a CLI sample that prints to stdout.
4. See `example/README.md` for a simple page, a notes application, a JSON API, and the CLI samples.
5. Run `php example/demo.php` for the long module walkthrough.

Sample routes in `index.php`:

| Path | What it shows |
| --- | --- |
| `GET /` | HTML page rendered from `meow-app/view` |
| `GET` and `POST /notes` | Application form, CSRF token, JSON file store |
| `GET` and `POST /login` | Login form. A successful login needs the UserCtrl database |
| `GET /api/health` | JSON response from `Controller::json()` |
| `POST /api/echo` | Reads the JSON body with `Request::getJson()` |
| `GET` and `POST /api/notes` | JSON list and create |

`index.php` calls `buildSecurityChain()` so CORS, rate limit, and the body-size check run. It does not pass a `UserManager`, so a missing login is not required on these sample routes. Pass a `UserManager` when a route must be authenticated.

## How a web request runs

1. `index.php` creates the container and `MeowBase`.
2. `Request` records method, path, query, headers, and `REMOTE_ADDR`. Trusted proxies may replace the client IP.
3. `webRun()` calls `Router::route()`. The security chain runs before the route cache.
4. The matched controller action returns a `Response`.
5. `webRun()` applies security headers and calls `Response::send()` once.

Read the body with `getRawBody()`, `getJson()`, `getPost()`, `getFiles()`, or `input()`. A form that uses the session should call `csrfField()` and `csrfValid()`.

## How a CLI program runs

Create `MeowBase` as usual. On CLI, `request`, `router`, and `response` stay null. Read `argv`, use Config, Model, Queue, or Mail, write to stdout or stderr, and `exit` with your own code. `bin/queue.php` is the queue worker. `example/cli-app.php` is a small command sample. Do not call `webRun()` from CLI.

## Guide index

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
| HTML        | [en](en/HTML.md)        | [zh-Hant](zh-Hant/HTML.md)        | Request body, Response, and `send()`                                          |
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
