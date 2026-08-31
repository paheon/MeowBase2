# Queue — 分發與處理非同步任務

[English](../en/Queue.md)

## 設計理念 (Design Philosophy)

Queue 組件提供了一個穩健且解耦的架構，用於非同步任務處理與跨進程通訊。它將訊息傳輸（transport）、分發（dispatching）與處理（processing）的關注點分離。透過依賴統一的 `QueueEnvelope` 進行資料交換，確保了在不同傳輸方式（如記憶體或基於檔案的佇列）中有一致的訊息結構。系統設計支援「射後不理」（fire-and-forget）的背景任務，以及請求與回應（RPC 風格）的模式，使其能靈活應對各種非同步工作流程。

## 運作原理及應用場景 (How it works & when to use)

系統由幾個關鍵組件構成：
- **QueueEnvelope**：標準的資料容器，包含任務 ID、類型、服務名稱、負載資料（payload data）以及元資料標記（如重試次數或關聯 ID）。
- **QueueTransportInterface**：儲存後端。`MemoryQueueTransport` 用於同進程測試。`FileQueueTransport` 使用檔案系統。`ApcuQueueTransport`（`shm`）、`MemcachedQueueTransport`、`RedisQueueTransport`、`SocketQueueTransport` 可透過 APCu、Memcached、Redis 或 TCP/Unix socket broker 跨進程共享佇列。
- **QueueDispatcher**：生產者用來將 Envelope 發送到佇列中。它可以非同步分發任務、以非阻塞的 `onResponse` + `tick()` 收集回覆，或使用 `ask()` / `waitForResponse()` 等待回應（同一路徑）。
- **QueueWorker**：核心處理器，負責接收 Envelope，尋找合適的處理常式（透過直接註冊或從 DI 容器解析服務），並執行它。
- **QueueReceiver**：較高階的消費者，從傳輸層拉取任務並傳遞給 Worker，且會自動將任何回傳的負載資料路由回回應頻道（response channel）。

**應用場景：**
- 當你需要將繁重的處理（如發送電子郵件或產生報表）卸載給背景 Worker 時。
- 當你想要在應用程式中解耦微服務或各個組件時。
- 當你需要在 Web 請求與背景 CLI 進程之間進行可靠的通訊時。
- 在單元測試或簡單的同進程延遲處理中，使用 `MemoryQueueTransport`。
- 使用 `FileQueueTransport` 搭配 `php bin/queue.php --type=file` 進行檔案系統背景工作。
- 當 Web Dispatcher 與 CLI Worker 需共享佇列時，使用 `shm`（APCu）、`memcached`、`redis` 或 `socket`。在 Queue 設定中配置 `driver` 與 `driverList`（與 Cache 設定獨立）。缺少擴充、DSN 無效或 broker 無法連線會拋出 `InvalidArgumentException`，不會靜默退回 `file`/`memory`。

## 生命週期概覽 (Lifecycle)

雙頻道模型：`request`（任務）與 `response`（回覆）。

```text
Producer (Web / CLI)                         Consumer (Worker / CLI)
─────────────────────                        ─────────────────────────
1. Dispatcher::dispatch / ask / fireAndForget
   → Transport::dispatch(envelope, request)
                                              2. Receiver::run()
                                                 → Transport::receive(request)
                                                 → Worker::processEnvelope()
                                                    (type handler 或 Container service)
                                                 → 若 expectResponse：
                                                      Transport::dispatch(response, response)
                                                 → Transport::ack(request)
3. Dispatcher::onResponse / tick   (或 waitForResponse / ask = 一次性 handler + tick)
   → poll receiveById(id, 0)
   → Socket/Redis：若仍待處理則 waitForNotify(ids)
   → receiveById + ack → handler
```

| 步驟 | 誰做 | 做什麼 |
|------|------|--------|
| 分發 | `QueueDispatcher` | 建立 UUID Envelope，寫入 **request** 頻道 |
| 領取 | `QueueReceiver` | 從 **request** `receive()`，狀態變為 processing |
| 處理 | `QueueWorker` | 依 `type` 找 handler，或依 `service` 從 Container 解析 |
| 回覆 | `QueueReceiver` | handler 回傳 `array` 時，組 response Envelope（`replyTo` = 原 id）寫入 **response** |
| 確認 | `QueueReceiver` | 對 request `ack()`（成功從佇列移除） |
| 取回 | `QueueDispatcher` | `onResponse` + `tick()`，或 `waitForResponse`/`ask`（同一路徑）。Socket/Redis 可用 `waitForNotify`；其餘驅動輪詢。Catch-all `onAnyResponse` 不會 `ack`。 |

`fireAndForget()` 會設 `expectResponse = false`：Receiver 處理後**不會**寫 response，Producer 也不等待。

File / APCu / Memcached / Memory 在 `tick()` 內輪詢。Socket / Redis 在 `supportsNotify()` 為 true 時改用 `waitForNotify` 喚醒。Notify 只負責喚醒；Dispatcher 一律自行 `receiveById` + `ack`。

## 端到端流程（非同步寄信範例）

以下說明典型的 **fire-and-forget** 寄信任務——從 `example/sendmail.php`（Producer）到 `bin/queue.php`（Consumer）。Envelope 結構與 Transport API 對所有任務類型都相同。

### CLI 進入點

`bin/queue.php` 是唯一的 queue supervisor / worker / broker CLI。它啟動 `QueueCliRunner`、依設定建立 Transport（可用 `--type` 覆寫，或省略 `--type` 使用 `Config Queue.driver`）、建立 `QueueWorker` + `QueueReceiver`，並迴圈處理直到閒置或達到 `--once` / `--max` 限制。

`QueueFactory::createWorker()` 會讀取 Config 的 `Queue.handler`，將每個 type → handler 類別（或 Container service id）註冊到 worker。預設設定已對應 `mail.send` → `MailSendHandler`，同一 worker 可處理非同步寄信與其他任務，無需修改 factory 程式碼。

### 逐步說明（非同步寄信）

```text
Server A — Producer（Web / example/sendmail.php）
────────────────────────────────────────────────
1. 啟動 MeowBase + Config
2. QueueFactory::createDispatcher($queueConfig)
3. buildMailEnvelopePayload() → data.email
4. QueueDispatcher::fireAndForget('mail.send', 'mailer', ['email' => …])
   → 建立 QueueEnvelope { type, service, data: { email: … } }
   → Transport::dispatch(envelope, request)   ← Envelope 寫入共享後端

共享後端（file / Redis / Memcached / socket broker …）
──────────────────────────────────────────────────────
Envelope 留在 request 頻道，直到 worker 領取。

Server B — Consumer（bin/queue.php）
───────────────────────────────────
5. QueueCliRunner 啟動；`Queue.handler` 設定註冊 `mail.send` → `MailSendHandler`
6. QueueReceiver::run() 迴圈
   → Transport::receive(request)              ← 領取 Envelope（processing）
   → QueueWorker::processEnvelope()
   → MailSendHandler::handle($envelope)
   → Mailer::sendFromPayload() → SMTP
   → Transport::ack(request)                  ← fire-and-forget：不寫 response 頻道
```

**僅 socket driver：** 在步驟 5 之前，於 producer 與 worker 都能連到的主機執行 `php bin/queue.php --type=socket --broker`。兩邊設定的 `driverList[socket][listen]` 必須一致（遠端時請用 `tcp://10.0.0.20:9630`，勿只用 `127.0.0.1`）。

**Redis / Memcached：** 不需 broker 進程。Producer 與 worker 直接連同一組 `servers` 與 `prefix`。

## Worker 路由：從 Envelope 到 Handler

Worker 領取任務後，**`QueueWorker::dispatchToHandler()` 先依 `envelope.type` 路由**，找不到才從 Container 解析 `envelope.service`。內建的非同步寄信在 worker 啟動時已註冊 `mail.send`，因此 **`service = 'mailer'` 不參與路由**。

### Envelope 欄位（Producer → Transport）

| 欄位 | 範例（`mail.send`） | 用途 |
|------|---------------------|------|
| `type` | `mail.send` | **主要路由鍵** — 在 `$worker->handlers` 中查找 |
| `service` | `mailer` | 無 type handler 時的 fallback — Container 綁定名稱 |
| `data.email` | to/from/subject/body… | `MailSendHandler` 讀取的 payload |
| `stamps.expectResponse` | `false` | 射後不理：worker 只 ack，不寫 response 頻道 |

Producer（`example/sendmail.php` 或 `Mailer::send()` 開啟 `async`）：

```php
$dispatcher->fireAndForget(
    Mailer::QUEUE_TYPE_SEND,  // 'mail.send'
    'mailer',
    ['email' => $emailData]
);
```

`QueueDispatcher` 建立 `QueueEnvelope` 並寫入 transport 的 **request** 頻道。

### Worker 啟動：註冊 Handler

`bin/queue.php` → `QueueCliRunner::runWorker()` 建立 transport、worker、receiver：

```php
$worker = QueueFactory::createWorker($queueConfig, $transport, $container, $log);
$receiver = QueueFactory::createReceiver($queueConfig, $transport, $worker);
```

`QueueFactory::createWorker()` 呼叫 `registerHandlersFromConfig()`，讀取 `Queue.handler`：

```php
// meowbase-data/config/Queue/000-Queue.php（節錄）
'handler' => [
    Mailer::QUEUE_TYPE_SEND => MailSendHandler::class,
],
```

執行時等同：

```php
$worker->registerHandler('mail.send', $container->make(MailSendHandler::class));
```

結果：`$worker->handlers['mail.send']` → `MailSendHandler` 實例。

### 領取 → 路由 → 執行

```text
QueueReceiver::run()
  → Transport::receive(CHANNEL_REQUEST)
  → QueueWorker::processEnvelope($envelope)
       → dispatchToHandler($envelope)
            1. 若 handlers[type] 存在 → handler->handle($envelope)
            2. 否則 → container->get(service)->handle($envelope)
  → 若 expectResponse：dispatch response + ack
  → 否則：僅 ack（射後不理）
```

對 `mail.send` 而言，步驟 1 即命中 — **`service` 不會被用到**。

### `dispatchToHandler()` 優先順序

```php
// QueueWorker（簡化）
protected function dispatchToHandler(QueueEnvelope $envelope): ?array {
    $type = $envelope->type;
    if (isset($this->handlers[$type])) {
        return $this->handlers[$type]->handle($envelope);
    }
    // Fallback：從 Container 解析 envelope.service
    $service = $this->container->get($envelope->service);
    return $service->handle($envelope);
}
```

| 問題 | 答案 |
|------|------|
| 靠什麼路由？ | 主要靠 **`envelope.type`** |
| `service = 'mailer'` 做什麼？ | 已註冊 `mail.send` handler 時**不用**；僅供 Container fallback |
| 誰註冊 mail handler？ | Config `Queue.handler` → `QueueFactory::registerHandlersFromConfig()` |
| 誰從 queue 取 job？ | `QueueReceiver::receive()` → `QueueWorker::processEnvelope()` |
| SMTP 在哪跑？ | `MailSendHandler::handle()` → `Mailer::sendFromPayload()` |

### `MailSendHandler` 與重試

`MailSendHandler` 讀取 `$envelope->getDataValue('email')`，依 Config 建立 `Mailer`，再呼叫 `sendFromPayload()`。成功回傳 `['sent' => true]`；射後不理任務只 **ack**，不寫 response envelope。

`processEnvelope()` 以 try/catch 包住執行：

- **`InvalidArgumentException`**（例如缺少 `data.email`）→ 直接 **fail**，不重試
- **其他錯誤**（例如 SMTP 失敗）→ 在 `attempts <= stamps.retry` 時 **nack** 重入隊，超過次數才 **fail**

### 新增自訂任務類型

在 Config 的 `Queue.handler` 加入項目即可（無需改程式）：

```php
// meowbase-data/config/Queue/000-Queue.php
'handler' => [
    Mailer::QUEUE_TYPE_SEND => MailSendHandler::class,
    'my.job' => MyJobHandler::class,           // FQCN；由 Container 解析
    'legacy.job' => 'myLegacyHandler',         // Container service id
],
```

Handler 須實作 `QueueEnvelopeHandlerInterface`（或可呼叫）。類別名稱在未綁定時以 `$container->make()` 建立。

測試或一次性腳本仍可在程式中 `$receiver->registerHandler('my.job', $handler)`。

## 跨 server 部署

Producer 與 worker **不必**在同一台機器。關鍵是兩邊都連到**同一個共享後端**（且 `driver`、`prefix`、以及有設定時的 `apiKey` 必須一致）。

### 各 driver 跨 server 支援

| Driver | 跨 server？ | 條件 |
|--------|------------|------|
| **socket** | 可以 | 執行 `php bin/queue.php --type=socket --broker`；`listen` 須讓遠端能連（例如 `tcp://0.0.0.0:9630` 或 broker 主機 IP）。 |
| **redis** | 可以（建議） | 不需 broker。兩邊 `driverList[redis].servers` 指向同一 Redis；`dbindex` 建議與 Cache 分開。 |
| **memcached** | 可以 | 不需 broker。兩邊共用相同 Memcached `servers` 與 `prefix`。 |
| **file** | 理論上可以，不建議 | 兩台主機必須看到**同一目錄**（NFS、SMB 等）。各自本機路徑無法跨機互通。 |
| **shm**（APCu） | 不行 | 僅限同一台機器。 |
| **memory** | 不行 | 僅限同一 PHP 進程。 |

> **注意：** `--broker` **僅適用於 socket**。Redis / Memcached worker 直接連資料庫服務，**不會**啟動 MeowBase broker 進程。

### 架構示意

```text
Producer（Server A）                         Worker（Server B）
      |                                           |
      | enqueue                                   | dequeue + handler
      v                                           v
┌─────────────────────────────────────────────────────────────┐
│  共享後端（擇一）                                              │
│  • Redis / Memcached — 連中央服務，無 broker                   │
│  • Socket broker     — 在可連主機跑 php bin/queue.php         │
│                         --type=socket --broker               │
│  • 共享檔案系統       — file driver + NFS/SMB 掛載             │
└─────────────────────────────────────────────────────────────┘
```

### 實務建議

- **多台 server、正式環境：** 優先 **Redis**（或已有 Memcached 時用它）。
- **不想另架服務、規模較小：** **socket** broker + worker；遠端 producer 時 broker 勿只聽 `127.0.0.1`。
- **同機多進程：** `file` 或 `shm` 即可。
- **跨 server 用 file：** 僅在已有共享掛載的維運模式下考慮；否則用 Redis / Memcached。

### 設定範例（Redis，兩台 server）

Server A（Web / `sendmail.php`）與 Server B（`bin/queue.php`）使用相同 Queue 設定：

```php
'driver' => QueueFactory::DRIVER_REDIS,
'driverList' => [
    QueueFactory::DRIVER_REDIS => [
        'prefix' => 'meowbase:queue',
        'servers' => [
            ['host' => '10.0.0.50', 'port' => 6379, 'dbindex' => 1],
        ],
    ],
],
```

Server B：

```bash
php bin/queue.php --type=redis --workers=2
```

寄信流程與 socket 相同，僅 Transport 不同。

## 使用說明 (Usage)

最小同進程範例（測試用 Memory transport）：

```php
use Paheon\MeowBase2\Queue\QueueDispatcher;
use Paheon\MeowBase2\Queue\QueueEnvelope;
use Paheon\MeowBase2\Queue\QueueReceiver;
use Paheon\MeowBase2\Queue\QueueWorker;
use Paheon\MeowBase2\Queue\Transport\MemoryQueueTransport;

$transport = new MemoryQueueTransport();
$dispatcher = new QueueDispatcher($transport);
$worker = new QueueWorker($transport);
$receiver = new QueueReceiver($transport, $worker);

$receiver->registerHandler('demo.echo', static function (QueueEnvelope $envelope): array {
    return ['reply' => 'Echo: ' . $envelope->getDataValue('msg')];
});

$id = $dispatcher->dispatch('demo.echo', 'svc', ['msg' => 'Hello Queue']);
$receiver->run(1); // 消費 1 筆：process → 寫 response → ack request
$response = $dispatcher->waitForResponse($id, 1.0);
echo $response?->getDataValue('reply'); // Echo: Hello Queue
```

### 負載加密（`apiKey`）

共享 transport（`file`、`shm`、`memcached`、`redis`、`socket`）可在 `driverList` 中設定可選的 per-driver `apiKey`。空字串表示關閉加密（預設）。啟用後僅 envelope 的 **`data`** 會以 AES-256-GCM 密封；`id`、`type`、`service`、`stamps` 維持明文。

`QueueFactory::createTransport()` 會讀取 `driverList[<driver>].apiKey`，並在 transport 支援時呼叫 `setApiKey()`。執行期可用 `$transport->getApiKey()` / `$transport->setApiKey('...')`。變更 key 為 **hard cut** — 已以舊 key 寫入佇列的密文無法解密，receive 時會失敗。

`MemoryQueueTransport` 沒有 `apiKey`。請勿在 log 中記錄 key。

## 應用例子 (Examples)

### 1. 完整請求／回應生命週期（同進程 Memory）

適用：單元測試、同進程延遲處理。Producer 與 Consumer 共用同一個 `$transport`。

```php
use Paheon\MeowBase2\Queue\QueueDispatcher;
use Paheon\MeowBase2\Queue\QueueEnvelope;
use Paheon\MeowBase2\Queue\QueueReceiver;
use Paheon\MeowBase2\Queue\QueueWorker;
use Paheon\MeowBase2\Queue\Transport\MemoryQueueTransport;

$transport = new MemoryQueueTransport();
$dispatcher = new QueueDispatcher($transport);
$receiver = new QueueReceiver($transport, new QueueWorker($transport));

$receiver->registerHandler('report.build', static function (QueueEnvelope $e): array {
    // 真實工作：讀 $e->data、回傳結果陣列
    return ['pdf' => '/tmp/report-' . $e->getDataValue('userId') . '.pdf'];
});

// A) 同步 RPC：dispatch + 阻塞等待（內部仍靠同一 process 內先 run 才有回覆）
//    同進程時通常拆成：dispatch → run → waitForResponse
$id = $dispatcher->dispatch('report.build', 'reports', ['userId' => 42]);
$n = $receiver->run(1);
$response = $dispatcher->waitForResponse($id, 2.0);
if ($response !== null) {
    echo $response->getDataValue('pdf');
}

// B) ask() = dispatch + waitForResponse（同進程仍須另處呼叫 $receiver->run()）
//    跨進程時：Web 只 ask()；CLI worker 在另一進程 run()
```

### 2. 非阻塞 onResponse + tick

註冊 handler 後以 `tick()` 收集回覆，不必在 `waitForResponse()` 上阻塞。File / APCu / Memcached / Memory 在 `tick()` 內輪詢；Socket / Redis 在 `supportsNotify()` 為 true 時使用 `waitForNotify`。

```php
$id = $dispatcher->dispatch('report.build', 'reports', ['userId' => 42]);
$dispatcher->onAnyResponse(static function (QueueEnvelope $resp): void {
    // metrics / log only — does not consume
});
$dispatcher->onResponse(
    $id,
    static function (QueueEnvelope $resp): void {
        echo $resp->getDataValue('pdf');
    },
    5.0,
    static function (string $timedOutId): void {
        echo "timeout $timedOutId";
    }
);
$receiver->run(1);
$dispatcher->tick(0.05);
// waitForResponse()/ask() still work; they register a one-shot and loop tick()
```

### 3. 射後不理（背景寄信／不需回覆）

適用：寄信、寫 log、不關心回傳值。

```php
$dispatcher->fireAndForget('mail.send', 'mailer', [
    'to' => 'user@example.com',
    'subject' => 'Welcome',
]);
// stamp expectResponse=false → Receiver 處理後不寫 response channel
$receiver->run(1);
```

### 4. File transport：Web 分發 + CLI Worker 接收

適用：單機、不需 Redis/Memcached。

**設定** `meowbase-data/config/Queue/000-Queue.php`：

```php
'driver' => QueueFactory::DRIVER_FILE,
'driverList' => [
    QueueFactory::DRIVER_FILE => [
        'path' => MEOWBASE_DATA_PATH . '/spool/queue',
    ],
],
```

**Web／應用程式（Producer）**：

```php
use Paheon\MeowBase2\Queue\QueueFactory;

$queueConfig = $meow->config->data['Queue'];
$queueConfig['driver'] = QueueFactory::DRIVER_FILE;
$transport = QueueFactory::createTransport($queueConfig);
$dispatcher = QueueFactory::createDispatcher($queueConfig, $transport);

// 需要結果時
$id = $dispatcher->dispatch('image.resize', 'media', ['path' => '/uploads/a.jpg']);
// 稍後輪詢（worker 已處理完才會有）
$response = $dispatcher->waitForResponse($id, 30.0);

// 或不需結果
$dispatcher->fireAndForget('image.resize', 'media', ['path' => '/uploads/b.jpg']);
```

**CLI Worker（Consumer）** — 內建腳本會強制 `file` driver 並跑 `QueueReceiver`：

```bash
# 監督者 + 子進程池
php bin/queue.php --type=file --workers=2

# 或單一進程批次清空佇列
php bin/queue.php --type=file --single --once --max=100
```

自訂 worker（註冊 type handler；預設 CLI 只靠 Container `service` 綁定）：

```php
// 例如在應用啟動或自訂 bin 腳本中
$transport = QueueFactory::createTransport($queueConfig);
$worker = QueueFactory::createWorker($queueConfig, $transport, $container, $log);
$receiver = QueueFactory::createReceiver($queueConfig, $transport, $worker);
$receiver->registerHandler('image.resize', static function (QueueEnvelope $e): array {
    // resize...
    return ['ok' => true, 'path' => $e->getDataValue('path')];
});
while (true) {
    if ($receiver->run(1) === 0) {
        sleep(1);
    }
}
```

### 5. 跨進程共享：shm / Memcached / Redis

適用：Web 與多個 CLI worker 必須看到同一佇列。API 與 File 相同，只換 `driver`。

```php
// 任選其一（需對應 extension / 服務）
$queueConfig['driver'] = QueueFactory::DRIVER_SHM;        // APCu；CLI 需 apc.enable_cli=1
// $queueConfig['driver'] = QueueFactory::DRIVER_MEMCACHED;
// $queueConfig['driver'] = QueueFactory::DRIVER_REDIS;

$transport = QueueFactory::createTransport($queueConfig);
$dispatcher = new QueueDispatcher($transport);

$id = $dispatcher->dispatch('demo.echo', 'svc', ['msg' => 'via-shared']);
// 另一終端：php bin/queue.php --type=apcu --single  （或 --type=memcached / redis）
$response = $dispatcher->waitForResponse($id, 10.0);
```

```bash
php bin/queue.php --type=apcu --workers=2
php bin/queue.php --type=memcached --single --once
php bin/queue.php --type=redis --workers=4
```

缺少擴充或 DSN 無效會拋 `InvalidArgumentException`，**不會**靜默退回 memory/file。

### 6. Socket broker：先起 broker，再分發／消費

適用：不想裝 Redis/Memcached，又要跨進程（甚至本機多 app）共享。

```bash
# 終端 1 — broker（RAM；可設定 persistMode 關機／變更時快照）
php bin/queue.php --type=socket --broker

# 終端 2 — workers
php bin/queue.php --type=socket --workers=4
```

```php
$queueConfig['driver'] = QueueFactory::DRIVER_SOCKET;
// driverList.socket.listen 必須與 broker 相同，例如 tcp://127.0.0.1:9630
$transport = QueueFactory::createTransport($queueConfig);
$dispatcher = new QueueDispatcher($transport);

$id = $dispatcher->dispatch('demo.echo', 'svc', ['msg' => 'socket']);
$response = $dispatcher->waitForResponse($id, 5.0); // worker 處理完才有
```

Broker 未啟動時 `init()` / `detect()` 會失敗；請先確認 listen 位址。

### 7. 拆開 ask：Web 只等回覆、Worker 只處理

跨進程時 `ask()` 會阻塞到 timeout；請確保 worker 已在跑。

```php
// Web
$id = $dispatcher->dispatch('order.total', 'billing', ['orderId' => 99]);
// … worker 進程正在 $receiver->run() …
$reply = $dispatcher->waitForResponse($id, 15.0);
$total = $reply?->getDataValue('total');
```

Worker 端 handler：

```php
$receiver->registerHandler('order.total', static function (QueueEnvelope $e): array {
    return ['total' => 199.0, 'currency' => 'HKD'];
});
```

Receiver 內部會：`receive(request)` → `processEnvelope` → `dispatch(response)`（含 `replyTo`）→ `ack(request)`。Dispatcher 再以**同一個 request id**（無自訂 correlationId 時）從 response 頻道取回。

### 8. Container 解析 handler（不註冊 type）

`bin/queue.php` 預設 worker 從 Config `Queue.handler` 解析 handler。內建預設已註冊 `mail.send` → `MailSendHandler`。若 type 無對應 handler，仍可 fallback 至 Envelope 的 `service` 從 Container 解析（須實作 `QueueEnvelopeHandlerInterface`）。

```php
use Paheon\MeowBase2\Queue\QueueEnvelope;
use Paheon\MeowBase2\Queue\QueueEnvelopeHandlerInterface;

final class MailSendHandler implements QueueEnvelopeHandlerInterface {
    public function handle(QueueEnvelope $envelope): ?array {
        // 寄信…
        return ['sent' => true];
    }
}

$container->set('mailer', new MailSendHandler());
$dispatcher->dispatch('mail.send', 'mailer', ['to' => 'a@b.c']); // type 可任意；靠 service 解析
```

## Queue CLI

所有 queue driver 共用相同的 supervisor / worker 體驗（`QueueCliRunner`）。包含 `mail.send` 非同步寄信在內，一律使用 `bin/queue.php`（會自動註冊 `MailSendHandler`）。

| `--type` | Driver | 說明 |
|--------|--------|-------|
| `file` | `file` | 檔案系統 spool |
| `apcu` 或 `shm` | `shm` | 需 `ext-apcu`；CLI 需 `apc.enable_cli=1` |
| `memcached` | `memcached` | 需 `ext-memcached` |
| `redis` | `redis` | 需 `ext-redis` 或 Predis |
| `socket` | `socket` | `--broker` 啟動記憶體 broker；否則為 supervisor/worker |
| `memory` | `memory` | 僅同進程測試 |

> **注意：** `--broker` 只適用於 **Socket**（`--type=socket`）。Redis **不需要** broker 進程；Redis worker 直接連 Redis，並可在 `tick()` 內使用 pub/sub notify。

| 參數 (Flag) | 角色 (Role) | 何時使用 (When to use) |
|------|------|-------------|
| `--single` | 子進程接收模式 | 直接執行單一 `QueueReceiver` 迴圈，不嵌套進程池。 |
| `--workers=N` | 監督者 `workerMin` | 啟動包含 `N` 個子進程的監督者池（覆蓋設定中的 `workerMin`）。 |
| `--workerMax=N` | 監督者最大 Worker 數 | 設定監督者池的最大子進程數量。 |
| `--once` | 佇列為空時退出 | 批次模式（配合 `--single`）：處理完所有待處理任務後退出。 |
| `--max=N` | 處理 N 個任務後停止 | 配合 `--single`：限制 Worker 處理剛好 `N` 個任務後退出。 |
| `--sleep=N` | 閒置休眠秒數 | Worker 模式：閒置時休眠秒數（預設 1）。監督者模式：若設定檔有 `idleSleep` 則以設定為準。 |

**Socket broker 操作（僅 Socket）：**
```bash
# 終端 1：啟動 broker（使用 driverList[socket][listen]，預設 tcp://127.0.0.1:9630）
php bin/queue.php --type=socket --broker

# 終端 2：worker（設定 driver => socket，listen 位址需一致）
php bin/queue.php --type=socket --workers=4
```

> Redis worker 啟動不需要 `--broker`：
> `php bin/queue.php --type=redis --workers=2`

**Socket broker 持久化**（僅 broker；執行期一律在 RAM）：

| 設定 | 預設 | 說明 |
|-----|---------|---------|
| `persistMode` | `shutdown` | `shutdown`：正常關閉 broker 時寫檔。`mutation`：每次 `dispatch` / `ack` / `nack` / `fail` 後寫檔。 |
| `persistPath` | `{MEOWBASE_DATA}/spool/socket-queue-state.json` | JSON 快照檔（原子寫入）。 |

Broker 啟動時若快照存在會載入；原本 `processing` 的訊息會改回 `pending`。`kill -9` 或當機可能遺失上次成功寫檔之後的資料。

**範例：**
```bash
php bin/queue.php --type=file
php bin/queue.php --type=file --workers=4
php bin/queue.php --type=file --single --once --max=100
php bin/queue.php --type=redis --workers=2
php bin/queue.php --type=file --workers=2
```

## 常用 members（精簡）

- **QueueDispatcher**: `dispatch()`, `fireAndForget()`, `ask()`, `onResponse()`, `onAnyResponse()`, `tick()`
- **QueueReceiver**: `registerHandler()`, `run()`
- **QueueWorker**: `registerHandler()`, `run()`, `processEnvelope()`
- **QueueEnvelope**: `getDataValue()`, `hasStamp()`, `withStamp()`, `toArray()`, `createFromArray()`, `createFromJson()`
- **QueueFactory**: `createTransport()`, `createDispatcher()`, `createWorker()`, `createReceiver()`

## Public API Reference

### `Paheon\MeowBase2\Queue\QueueFactory`

| 類型 | Member | 說明 |
| ---- | ------ | ----------- |
| `const` | `DRIVER_MEMORY` | 記憶體驅動識別碼 (`memory`)。 |
| `const` | `DRIVER_FILE` | 檔案驅動識別碼 (`file`)。 |
| `const` | `DRIVER_SHM` | APCu 共享記憶體驅動識別碼 (`shm`)。 |
| `const` | `DRIVER_MEMCACHED` | Memcached 驅動識別碼 (`memcached`)。 |
| `const` | `DRIVER_REDIS` | Redis 驅動識別碼 (`redis`)。 |
| `const` | `DRIVER_SOCKET` | Socket broker 客戶端驅動識別碼 (`socket`)。 |
| `method` | `static createTransport(array $queueConfig): QueueTransportInterface` | 根據設定建立傳輸實例。 |
| `method` | `static createDispatcher(array $queueConfig, ?QueueTransportInterface $transport = null): QueueDispatcher` | 建立分發器實例。 |
| `method` | `static createWorker(array $queueConfig, ?QueueTransportInterface $transport = null, ?ContainerInterface $container = null, ?SysLog $logger = null, array $handlers = []): QueueWorker` | 建立 Worker 實例。 |
| `method` | `static registerHandlersFromConfig(QueueWorker $worker, array $queueConfig, ?ContainerInterface $container = null): void` | 依 `Queue.handler` 設定註冊 handler。 |
| `method` | `static createReceiver(array $queueConfig, ?QueueTransportInterface $transport = null, ?QueueWorker $worker = null, ?ContainerInterface $container = null, ?SysLog $logger = null): QueueReceiver` | 建立接收器實例。 |
| `method` | `static createTransportFromConfig(Config $config): QueueTransportInterface` | 使用全域 Config 物件建立傳輸實例。 |
| `method` | `static createDispatcherFromConfig(Config $config, QueueTransportInterface $transport): QueueDispatcher` | 使用全域 Config 物件建立分發器實例。 |
| `method` | `static createWorkerFromConfig(Config $config, QueueTransportInterface $transport, ContainerInterface $container, ?SysLog $logger = null): QueueWorker` | 使用全域 Config 物件建立 Worker 實例。 |
| `method` | `static createReceiverFromConfig(Config $config, QueueTransportInterface $transport, QueueWorker $worker): QueueReceiver` | 使用全域 Config 物件建立接收器實例。 |
| `method` | `static createProcessPool(array $queueConfig, string $scriptPath, ?string $phpBinary = null): ProcessPool` | 根據佇列設定建立 ProcessPool 實例。 |
| `method` | `static registerContainerBindings(Container $container): void` | 在 DI 容器中註冊預設的佇列服務綁定。 |
| `method` | `static getDefinitionsFromContainer(): array` | 取得佇列服務的 DI 容器定義。 |

### `Paheon\MeowBase2\Queue\QueueEnvelope`

實作了 `\JsonSerializable`。

| 類型 | Member | 說明 |
| ---- | ------ | ----------- |
| `method` | `__construct(string $id, string $type, string $service, array $data = [], array $stamps = [])` | 初始化新的 Envelope。以 ErrorCtrl 驗證 UUID；成功時設定 `$isValid`。 |
| `prop` | `$isValid` (bool, 唯讀) | Envelope 是否通過 UUID 驗證。 |
| `method` | `getDataValue(string $key, mixed $default = null): mixed` | 安全地從負載資料中取得值；`!$isValid` 時回傳 `$default`。 |
| `method` | `hasStamp(string $name): bool` | 檢查特定的元資料標記是否存在。 |
| `method` | `withStamp(string $name, mixed $value): self` | 回傳一個新增/更新標記後的新 Envelope 實例。 |
| `method` | `withData(array $data): self` | 回傳一個替換負載資料後的新 Envelope 實例。 |
| `method` | `toArray(): array` | 將 Envelope 轉換為陣列。 |
| `method` | `fromArray(array $payload): ?self` | 實例反序列化（ErrorCtrl）；傳輸層請優先使用 `createFromArray()`。 |
| `method` | `static createFromArray(array $payload): ?self` | 從陣列負載建立 Envelope（ErrorCtrl；預設會丟出例外）。 |
| `method` | `toJson(int $flags = 0): false\|string` | 序列化為 JSON；編碼失敗時設定 `$lastError` 並走 ErrorCtrl。 |
| `method` | `fromJson(string $json): ?self` | 從 JSON 反序列化（ErrorCtrl）；請優先使用 `createFromJson()`。 |
| `method` | `static createFromJson(string $json): ?self` | 從 JSON 字串建立 Envelope。 |
| `method` | `jsonSerialize(): array` | 回傳用於 JSON 序列化的資料。 |
| `method` | `__serialize(): array` | 序列化物件供 PHP `serialize()` 使用。 |
| `method` | `__unserialize(array $data): void` | 反序列化供 PHP `unserialize()` 使用。 |

#### 繼承自 Traits (見 [`Trait.md`](Trait.md))

| Trait | 繼承的 Members |
| :--- | :--- |
| `PropertyCtrl` | `__get(string $prop): mixed`<br>`__set(string $prop, mixed $value): void`<br>`massGetter(array $propList): mixed`<br>`massSetter(array $propList): array`<br>`getElemByPath(string $prop, string $path = ""): mixed`<br>`setElemByPath(string $prop, string $path, mixed $value): bool`<br>`isTrue(mixed $value, mixed $matchValue = null): bool` |
| `ErrorCtrl` | `throwException(string $message = "", int $code = 0, ?\Throwable $previous = null): void`<br>`$exceptionClass` (string)<br>`$useException` (bool)<br>`$lastError` (string) |

### `Paheon\MeowBase2\Queue\QueueDispatcher`

| 類型 | Member | 說明 |
| ---- | ------ | ----------- |
| `method` | `__construct(QueueTransportInterface $transport, int $defaultRetry = 0)` | 初始化分發器。 |
| `method` | `setDefaultRetry(int $defaultRetry): void` | 設定已分發 Envelope 的預設重試次數。 |
| `method` | `dispatch(string $type, string $service, array $data = [], array $stamps = []): string` | 建立並分發新的 Envelope。回傳任務 ID。 |
| `method` | `dispatchEnvelope(QueueEnvelope $envelope): string` | 分發一個現有的 Envelope 實例。回傳任務 ID。 |
| `method` | `fireAndForget(string $type, string $service, array $data = [], array $stamps = []): string` | 分發任務且不預期會有回應。 |
| `method` | `ask(string $type, string $service, array $data = [], array $stamps = [], ?float $timeoutSec = 5.0): ?QueueEnvelope` | 分發任務並同步等待回應（dispatch + `waitForResponse`）。 |
| `method` | `waitForResponse(string $id, ?float $timeoutSec = 5.0): ?QueueEnvelope` | 註冊一次性 handler 並迴圈 `tick()`。Timeout `<= 0` 表示一次非阻塞輪詢。 |
| `method` | `onResponse(string $id, callable $handler, ?float $timeoutSec = null, ?callable $onTimeout = null): int` | 依 id 註冊回應 handler。同一 id 再次 `onResponse` 會取代前一個，且不會呼叫 `$onTimeout`。 |
| `method` | `onAnyResponse(callable $handler): int` | 註冊 catch-all 觀察者。不會消費或 `ack` Envelope。 |
| `method` | `offResponse(int $handlerId): bool` | 移除待處理的 per-id 或 catch-all handler。 |
| `method` | `tick(?float $timeoutSec = 0.0): int` | 輪詢待處理回覆（先 `receiveById`）。Socket/Redis 在 `supportsNotify()` 為 true 時可再 `waitForNotify`；其餘驅動輪詢。回傳已觸發的 handler 數量。 |
| `method` | `receiveResponse(string $id, ?float $timeoutSec = null): ?QueueEnvelope` | 嘗試透過 ID 接收一次回應 Envelope。 |

#### 繼承自 Traits (見 [`Trait.md`](Trait.md))

| Trait | 繼承的 Members |
| :--- | :--- |
| `PropertyCtrl` | `__get(string $prop): mixed`<br>`__set(string $prop, mixed $value): void`<br>`massGetter(array $propList): mixed`<br>`massSetter(array $propList): array`<br>`getElemByPath(string $prop, string $path = ""): mixed`<br>`setElemByPath(string $prop, string $path, mixed $value): bool`<br>`isTrue(mixed $value, mixed $matchValue = null): bool` |

### `Paheon\MeowBase2\Queue\QueueReceiver`

| 類型 | Member | 說明 |
| ---- | ------ | ----------- |
| `method` | `__construct(QueueTransportInterface $transport, QueueWorker $worker)` | 初始化接收器。 |
| `method` | `registerHandler(string $type, QueueEnvelopeHandlerInterface\|callable $handler): void` | 為特定任務類型註冊處理常式。 |
| `method` | `run(int $maxJobs = 0, ?float $timeoutSec = null): int` | 處理請求任務並分發回應。回傳已處理的任務數量。 |

#### 繼承自 Traits (見 [`Trait.md`](Trait.md))

| Trait | 繼承的 Members |
| :--- | :--- |
| `PropertyCtrl` | `__get(string $prop): mixed`<br>`__set(string $prop, mixed $value): void`<br>`massGetter(array $propList): mixed`<br>`massSetter(array $propList): array`<br>`getElemByPath(string $prop, string $path = ""): mixed`<br>`setElemByPath(string $prop, string $path, mixed $value): bool`<br>`isTrue(mixed $value, mixed $matchValue = null): bool` |

### `Paheon\MeowBase2\Queue\QueueWorker`

| 類型 | Member | 說明 |
| ---- | ------ | ----------- |
| `method` | `__construct(QueueTransportInterface $transport, ?ContainerInterface $container = null, ?SysLog $logger = null, array $handlers = [])` | 初始化 Worker。 |
| `method` | `registerHandler(string $type, QueueEnvelopeHandlerInterface\|callable $handler): void` | 為特定任務類型註冊處理常式。 |
| `method` | `run(int $maxJobs = 0, ?float $timeoutSec = null): int` | 處理任務但不分發回應。回傳已處理的任務數量。 |
| `method` | `processEnvelope(QueueEnvelope $envelope): ?array` | 執行 Envelope 對應的處理常式。回傳負載資料，失敗則回傳 null。 |

#### 繼承自 Traits (見 [`Trait.md`](Trait.md))

| Trait | 繼承的 Members |
| :--- | :--- |
| `PropertyCtrl` | `__get(string $prop): mixed`<br>`__set(string $prop, mixed $value): void`<br>`massGetter(array $propList): mixed`<br>`massSetter(array $propList): array`<br>`getElemByPath(string $prop, string $path = ""): mixed`<br>`setElemByPath(string $prop, string $path, mixed $value): bool`<br>`isTrue(mixed $value, mixed $matchValue = null): bool` |

### `Paheon\MeowBase2\Queue\QueueProcessPool`

*注意：此類別已棄用。請改用 [`ProcessPool`](ProcessPool.md)。*

| 類型 | Member | 說明 |
| ---- | ------ | ----------- |
| `method` | `__construct(string $phpBinary, string $scriptPath, int $workers = 1, array $workerArgs = [])` | 用於固定 Worker 數量的舊版建構子。 |
| `method` | `tick(bool $restart = true): void` | 舊版簽章。`$restart` 會被忽略。 |
| `method` | `supervise(bool $restart = true, ?float $idlePollSec = 0.2): void` | 舊版簽章。阻塞並監督 Workers。 |

### `Paheon\MeowBase2\Queue\FileQueueTransport`

實作了 `QueueTransportInterface`。

| 類型 | Member | 說明 |
| ---- | ------ | ----------- |
| `method` | `__construct(string $rootPath)` | 使用根目錄路徑初始化傳輸層。 |
| `method` | `init(): bool` | 建立必要的佇列目錄。 |
| `method` | `detect(): bool` | 檢查佇列目錄是否存在。 |
| `method` | `dispatch(QueueEnvelope $envelope, string $channel = self::CHANNEL_REQUEST): string` | 將 Envelope 寫入待處理（pending）目錄。 |
| `method` | `receive(string $channel = self::CHANNEL_REQUEST, ?float $timeoutSec = null): ?QueueEnvelope` | 透過將 Envelope 移至處理中（processing）目錄來宣告取得該任務。 |
| `method` | `receiveById(string $id, string $channel = self::CHANNEL_RESPONSE, ?float $timeoutSec = null): ?QueueEnvelope` | 透過 ID 或關聯 ID 宣告取得特定的 Envelope。 |
| `method` | `ack(QueueEnvelope $envelope, string $channel = self::CHANNEL_REQUEST): void` | 刪除已成功處理的 Envelope 檔案。 |
| `method` | `nack(QueueEnvelope $envelope, bool $requeue = true, string $channel = self::CHANNEL_REQUEST): void` | 將 Envelope 移回待處理或標記為失敗。 |
| `method` | `fail(QueueEnvelope $envelope, string $reason = '', string $channel = self::CHANNEL_REQUEST): void` | 將 Envelope 移至失敗（failed）目錄。 |
| `method` | `getApiKey(): string` | 回傳負載加密 key（關閉時為空字串）。 |
| `method` | `setApiKey(string $apiKey): void` | 設定負載加密 key（會 trim）。變更 key 對既有密文為 hard cut。 |
| `method` | `__get(string $prop): mixed` | 已棄用的屬性存取器，用於舊版目錄路徑。 |

#### 繼承自 Traits (見 [`Trait.md`](Trait.md))

| Trait | 繼承的 Members |
| :--- | :--- |
| `PropertyCtrl` | `__get(string $prop): mixed`<br>`__set(string $prop, mixed $value): void`<br>`massGetter(array $propList): mixed`<br>`massSetter(array $propList): array`<br>`getElemByPath(string $prop, string $path = ""): mixed`<br>`setElemByPath(string $prop, string $path, mixed $value): bool`<br>`isTrue(mixed $value, mixed $matchValue = null): bool` |

### `Paheon\MeowBase2\Queue\ApcuQueueTransport`

驅動 `shm`。繼承 `AbstractKeyedQueueTransport`。透過 APCu 在同機器跨進程共享。

| 類型 | Member | 說明 |
| ---- | ------ | ----------- |
| `method` | `__construct(array $config = [])` | 需要 `ext-apcu` 與 `apc.enabled`。可選 `prefix`（預設 `meowbase:queue`）。 |
| `method` | `getApiKey(): string` | 回傳負載加密 key（關閉時為空字串）。 |
| `method` | `setApiKey(string $apiKey): void` | 設定負載加密 key（會 trim）。變更 key 對既有密文為 hard cut。 |

### `Paheon\MeowBase2\Queue\MemcachedQueueTransport`

驅動 `memcached`。繼承 `AbstractKeyedQueueTransport`。

| 類型 | Member | 說明 |
| ---- | ------ | ----------- |
| `method` | `__construct(array $config)` | 需要 `ext-memcached` 與有效 `servers`。可選 `prefix`、`connectionOptions`。 |
| `method` | `getApiKey(): string` | 回傳負載加密 key（關閉時為空字串）。 |
| `method` | `setApiKey(string $apiKey): void` | 設定負載加密 key（會 trim）。變更 key 對既有密文為 hard cut。 |

### `Paheon\MeowBase2\Queue\RedisQueueTransport`

驅動 `redis`。繼承 `AbstractKeyedQueueTransport`。

| 類型 | Member | 說明 |
| ---- | ------ | ----------- |
| `method` | `__construct(array $config)` | 需要 `ext-redis` 或 Predis 與有效 `servers`。可選 `prefix`、`connectionOptions`。 |
| `method` | `getApiKey(): string` | 回傳負載加密 key（關閉時為空字串）。 |
| `method` | `setApiKey(string $apiKey): void` | 設定負載加密 key（會 trim）。變更 key 對既有密文為 hard cut。 |

### `Paheon\MeowBase2\Queue\SocketQueueTransport`

驅動 `socket`。Socket broker 客戶端。實作 `QueueTransportInterface`。

| 類型 | Member | 說明 |
| ---- | ------ | ----------- |
| `method` | `getApiKey(): string` | 回傳負載加密 key（關閉時為空字串）。 |
| `method` | `setApiKey(string $apiKey): void` | 設定負載加密 key（會 trim）。變更 key 對既有密文為 hard cut。 |

### `Paheon\MeowBase2\Queue\MemoryQueueTransport`

實作了 `QueueTransportInterface`。

| 類型 | Member | 說明 |
| ---- | ------ | ----------- |
| `method` | `__construct()` | 初始化記憶體傳輸層。 |
| `method` | `init(): bool` | 準備記憶體陣列。 |
| `method` | `detect(): bool` | 若已初始化則回傳 true。 |
| `method` | `dispatch(QueueEnvelope $envelope, string $channel = self::CHANNEL_REQUEST): string` | 將 Envelope 加入待處理陣列。 |
| `method` | `receive(string $channel = self::CHANNEL_REQUEST, ?float $timeoutSec = null): ?QueueEnvelope` | 將 Envelope 從待處理陣列移至處理中。 |
| `method` | `receiveById(string $id, string $channel = self::CHANNEL_RESPONSE, ?float $timeoutSec = null): ?QueueEnvelope` | 透過 ID 或關聯 ID 宣告取得特定的 Envelope。 |
| `method` | `ack(QueueEnvelope $envelope, string $channel = self::CHANNEL_REQUEST): void` | 移除已成功處理的 Envelope。 |
| `method` | `nack(QueueEnvelope $envelope, bool $requeue = true, string $channel = self::CHANNEL_REQUEST): void` | 將 Envelope 放回待處理或標記為失敗。 |
| `method` | `fail(QueueEnvelope $envelope, string $reason = '', string $channel = self::CHANNEL_REQUEST): void` | 將 Envelope 移至失敗陣列。 |

#### 繼承自 Traits (見 [`Trait.md`](Trait.md))

| Trait | 繼承的 Members |
| :--- | :--- |
| `PropertyCtrl` | `__get(string $prop): mixed`<br>`__set(string $prop, mixed $value): void`<br>`massGetter(array $propList): mixed`<br>`massSetter(array $propList): array`<br>`getElemByPath(string $prop, string $path = ""): mixed`<br>`setElemByPath(string $prop, string $path, mixed $value): bool`<br>`isTrue(mixed $value, mixed $matchValue = null): bool` |

### `Paheon\MeowBase2\Queue\QueueTransportInterface`

| 類型 | Member | 說明 |
| ---- | ------ | ----------- |
| `const` | `CHANNEL_REQUEST` | 請求頻道識別碼 (`request`)。 |
| `const` | `CHANNEL_RESPONSE` | 回應頻道識別碼 (`response`)。 |
| `method` | `init(): bool` | 建立 / 確保請求與回應頻道已準備就緒。 |
| `method` | `detect(): bool` | 健康檢查：頻道存在且可用。 |
| `method` | `dispatch(QueueEnvelope $envelope, string $channel = self::CHANNEL_REQUEST): string` | 將 Envelope 加入頻道佇列。 |
| `method` | `receive(string $channel = self::CHANNEL_REQUEST, ?float $timeoutSec = null): ?QueueEnvelope` | 從頻道拉取下一個可用的 Envelope。 |
| `method` | `receiveById(string $id, string $channel = self::CHANNEL_RESPONSE, ?float $timeoutSec = null): ?QueueEnvelope` | 透過 ID 或關聯 ID 宣告取得 Envelope。 |
| `method` | `ack(QueueEnvelope $envelope, string $channel = self::CHANNEL_REQUEST): void` | 標記為成功處理。 |
| `method` | `nack(QueueEnvelope $envelope, bool $requeue = true, string $channel = self::CHANNEL_REQUEST): void` | 標記處理失敗。 |
| `method` | `fail(QueueEnvelope $envelope, string $reason = '', string $channel = self::CHANNEL_REQUEST): void` | 永久失敗（可選填原因）。 |

### `Paheon\MeowBase2\Queue\QueueEnvelopeHandlerInterface`

| 類型 | Member | 說明 |
| ---- | ------ | ----------- |
| `method` | `handle(QueueEnvelope $envelope): ?array` | 處理 Envelope 並回傳回應負載資料（或 null）。 |

## Config Reference

Queue 組件依賴於 `meowbase-data/config/Queue/000-Queue.php` 檔案。

### `000-Queue.php`

| 鍵名 (Key) | 類型 | 預設值 | 用途 |
| :--- | :--- | :--- | :--- |
| `enable` | bool | `true` | 啟用或停用佇列系統。 |
| `driver` | string | `QueueFactory::DRIVER_MEMORY` | 傳輸驅動 (`memory`、`file`、`shm`、`memcached`、`redis`、`socket`)。 |
| `defaultRetry` | int | `0` | 失敗任務的預設重試次數。 |
| `workerMin` | int | `1` | 監督者池的最小 Worker 數量。 |
| `workerMax` | int | `10` | 監督者池的最大 Worker 數量。 |
| `workers` | int | `1` | 向後相容的別名（對應至 `workerMin`）。 |
| `idleSleep` | int | `1` | 佇列閒置時的休眠秒數。 |
| `handler` | array | `[]` | 任務 type → handler 類別或 Container service id。見下方 **Handler 設定**。 |
| `driverList` | array | `[...]` | 特定驅動的設定陣列。 |

**Handler 設定（`handler`）：**

將每個 job `type` 對應到 worker 啟動時解析的 handler：

| 值格式 | 範例 | 解析方式 |
|--------|------|----------|
| 類別名稱（字串） | `MailSendHandler::class` | 未綁定時 `$container->make(FQCN)`；已綁定則 `$container->get()` |
| Container service id（字串） | `'myJobHandler'` | `$container->get('myJobHandler')` |
| 陣列 | `['class' => MyHandler::class]` | 同類別名稱 |
| 陣列 | `['service' => 'myJobHandler']` | 同 service id |

預設 `000-Queue.php` 包含：

```php
'handler' => [
    Mailer::QUEUE_TYPE_SEND => MailSendHandler::class,
],
```

新增或移除項目即可註冊 handler，無需修改 `QueueFactory` 或 worker 腳本。

**驅動清單設定 (Driver List Configuration):**

- **`memory`**: 空陣列 `[]`（僅同進程）。無 `apiKey`。
- **`file`**:
  - `path`: (string) 檔案佇列根目錄（預設：`MEOWBASE_DATA_PATH . '/spool/queue'`）。
  - `apiKey`: (string) 可選負載加密 key；空字串關閉（預設 `''`）。僅密封 envelope `data`（AES-256-GCM）。
- **`shm`**（APCu）:
  - `prefix`: (string) 鍵前綴（預設：`meowbase:queue`）。需要 `ext-apcu`；CLI Worker 需 `apc.enable_cli=1`。
  - `apiKey`: (string) 可選負載加密 key；空字串關閉（預設 `''`）。
- **`memcached`**: `prefix`、`servers[]`、`useCombinedDsn`、`connectionOptions` — DSN 格式同 Cache Memcached adapter。
  - `apiKey`: (string) 可選負載加密 key；空字串關閉（預設 `''`）。
- **`redis`**: `prefix`、`servers[]`、`connectionOptions` — DSN 格式同 Cache Redis adapter。建議使用與 Cache 不同的 `dbindex`。
  - `apiKey`: (string) 可選負載加密 key；空字串關閉（預設 `''`）。
- **`socket`**: `listen`（如 `tcp://127.0.0.1:9630`）、`timeoutSec`、`persistMode`（`shutdown`|`mutation`）、`persistPath`。
  - `apiKey`: (string) 可選負載加密 key；空字串關閉（預設 `''`）。Broker 以 pass-through 儲存密封 `data`；客戶端在 wire 上 seal/open。

**跨進程注意事項：** Worker 異常結束可能留下 `processing` 狀態訊息（v1 無自動回收）。驅動設定錯誤時不會靜默退回 `file`/`memory`。Producer 與 worker 分屬不同主機時，見上文 **跨 server 部署**。

**關於 Factory 與 Config 的注意事項：**
Factory 方法使用 `workerMin` 與 `workerMax` 來設定 `ProcessPool`。保留 `workers` 鍵是為了向後相容，並作為 `workerMin` 的別名。`bin/queue.php` 也接受 `--workers`（會覆蓋 `workerMin` / `workers`）與 `--workerMax` 參數。
