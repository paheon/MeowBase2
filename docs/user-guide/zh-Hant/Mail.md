# Mail — 郵件發送與 IMAP 信箱封裝

[English](../en/Mail.md)

## 設計理念 (Design Philosophy)

Mail 元件為發送電子郵件與讀取 IMAP 信箱提供了一個強大且統一的介面。它封裝了受歡迎且久經考驗的函式庫（用於發送的 `PHPMailer` 以及用於讀取的 `Webklex/PHPIMAP`），並將它們無縫整合到 MeowBase2 生態系統中。透過工廠模式（Factories）和依賴注入容器（DI Container），它確保了郵件服務易於設定、便於測試，且與全域狀態解耦。當 `async` 啟用時，`Mailer` 透過 Queue 子系統以射後不理（`mail.send`）方式排入郵件，讓 Web 請求快速返回，由 CLI 或 worker pool 在背景真正發送。

## 運作原理及應用場景 (How it works & when to use)

- **Mailer**：`PHPMailer` 的封裝。它負責處理地址驗證、MIME 訊息建構、附件以及內嵌圖片。它支援透過 SMTP/Sendmail/Mail 直接發送，或是透過 Queue 非同步發送（`QueueDispatcher::fireAndForget('mail.send', …)`）。
- **MailerFactory**：從 DI 容器解析 `Mailer` 實例，注入來自 `Mail/Mailer` 的設定，並映射日誌設定。
- **MailBox**：`Webklex/PHPIMAP` 的封裝。它管理 IMAP 連線、帳號切換以及資料夾擷取。它支援多帳號設定，並允許使用 `setAccount()` 進行即時切換。
- **MailBoxFactory**：解析 `MailBox` 實例，將扁平的 MeowBase 設定轉換為 Webklex 客戶端管理器所預期的巢狀結構。

**何時使用：**
- 當你需要發送交易郵件、電子報或通知時，請使用 `Mailer`。使用其 `async` 模式將發送任務卸載到 Queue worker（Config `Queue.handler` 列出 `mail.send` → `MailSendHandler` 時由 worker 處理）。
- 當你的應用程式需要讀取、解析或處理傳入的電子郵件（例如：客服工單系統或自動退信處理）時，請使用 `MailBox`。

## 生命週期概覽 (Lifecycle)

兩條路徑：**發送**（`Mailer`）與 **讀取**（`MailBox`）。設定位於 `meowbase-data/config/Mail/000-Mail.php`（`Mailer` / `MailBox` 區塊）。

```text
Send (Mailer)                              Read (MailBox)
─────────────                              ──────────────
1. MailerFactory::createFromConfig
   或 $container->get(Mailer::class)
2. 組信：
   addAddress / setSubject / setBody
   [addAttachment / addEmbeddedImage]
3a. async=false → send()  → SMTP / mail
3b. async=true  → send()  → Queue 射後不理（mail.send）
4. (CLI / worker) 執行 `php bin/queue.php` 的 `MailSendHandler`
   → sendFromPayload() → 真正 SMTP 發送
                                               1. MailBoxFactory::createFromConfig
                                                  或 $container->get(MailBox::class)
                                               2. setAccount()（可選）
                                               3. connect()
                                               4. getFolder / listFolderNames
                                                  → Webklex messages()->…->get()
                                               5. disconnect()
```

| 步驟 | 誰做 | 做什麼 |
|------|------|--------|
| 解析 | `MailerFactory` / `MailBoxFactory` | 從 `Config` 建立；有 `QueueDispatcher` 時注入 Mailer；補上 `logPath` 預設 |
| 組信 | `Mailer` | 地址、主旨、HTML/純文字內文、附件 |
| 立即發送 | `Mailer::send()` | `async` 為 false 時：PHPMailer 立即發送 |
| 佇列 | `Mailer::send()` | `async` 為 true 時：`fireAndForget('mail.send', …)` 序列化郵件（需 `setDispatcher()` 或容器注入） |
| 消化 | `MailSendHandler` | Worker 以 `sendFromPayload()` 同步發送 |
| 連線 | `MailBox::connect()` | 開啟預設或具名帳號的 IMAP |
| 擷取 | `getFolder` + Webklex | 在 Folder API 上列出／取得訊息 |
| 關閉 | `MailBox::disconnect()` | 結束 IMAP 工作階段 |

工廠也會從頂層 `Log` 設定鍵讀取日誌路徑（不是 `SysLog`）。

## 使用說明 (Usage)

**發送電子郵件 (Mailer)**

```php
use Paheon\MeowBase2\Mail\Mailer;

// 假設 $container 是你的 DI 容器
$mailer = $container->get(Mailer::class);

$mailer->addAddress('to', ['recipient@example.com' => '收件人名稱']);
$mailer->addAddress('from', ['sender@example.com' => '寄件人名稱']);
$mailer->setSubject('來自 MeowBase2 的問候');
$mailer->setBody('<h1>Hello!</h1><p>這是一封測試郵件。</p>', true, 'Hello! 這是一封測試郵件。');

if ($mailer->send()) {
    echo "郵件發送成功！";
}
```

**讀取電子郵件 (MailBox)**

```php
use Paheon\MeowBase2\Mail\MailBox;

$mailbox = $container->get(MailBox::class);

// 連線到預設帳號
if ($mailbox->connect()) {
    $inbox = $mailbox->getFolder('INBOX');
    if ($inbox) {
        // 擷取訊息 (使用 Webklex API)
        $messages = $inbox->messages()->all()->limit(10)->get();
        foreach ($messages as $message) {
            echo $message->getSubject() . "\n";
        }
    }
    $mailbox->disconnect();
}
```

## 應用例子 (Examples)

### 1. 發送 HTML 郵件（組信 → send）

```php
use Paheon\MeowBase2\Mail\Mailer;

$mailer = $container->get(Mailer::class);

$mailer->addAddress('from', ['noreply@example.com' => 'MeowBase']);
$mailer->addAddress('to', ['user@example.com' => 'User']);
$mailer->setSubject('訂單已確認');
$mailer->setBody(
    '<h1>謝謝</h1><p>您的訂單 <b>#42</b> 已確認。</p>',
    true,
    '謝謝。您的訂單 #42 已確認。'
);
$mailer->addAttachment('/path/to/invoice.pdf', 'invoice.pdf');

if ($mailer->send()) {
    echo "sent\n";
} else {
    echo $mailer->lastError;
}
$mailer->reset(); // 清除收件人／內文以便下一封
```

### 2. 非同步 Queue：Web 入佇列，Worker 消化

```php
// Web / 請求：只排入佇列（容器會將 QueueDispatcher 注入 Mailer）
$mailer = $container->get(Mailer::class);
$mailer->async = true;
$mailer->addAddress('to', ['user@example.com' => 'User']);
$mailer->setSubject('Welcome!');
$mailer->setBody('<p>歡迎來到我們的平台。</p>');
$mailer->send(); // fireAndForget mail.send — 立即返回
```

```bash
# 非同步寄信 CLI worker（MailSendHandler 來自 Queue.handler 設定）
php bin/queue.php --type=file --workers=2
# 可省略 --type 以使用 Config Queue.driver；--single --once 可批次清空
```

### 3. MailBox：連線、列出資料夾、擷取 INBOX

需在 `000-Mail.php`（或臨時設定）提供可連線的 IMAP 帳號。

```php
use Paheon\MeowBase2\Mail\MailBox;

$mailbox = $container->get(MailBox::class);

if ($mailbox->connect()) {
    print_r($mailbox->listFolderNames());
    $inbox = $mailbox->getFolder('INBOX');
    if ($inbox) {
        $messages = $inbox->messages()->all()->limit(10)->get();
        foreach ($messages as $message) {
            echo $message->getSubject() . "\n";
        }
    }
    $mailbox->disconnect();
} else {
    echo $mailbox->lastError;
}
```

### 4. 從 Config 工廠建立（`Mail/` 區塊）

```php
use Paheon\MeowBase2\Config;
use Paheon\MeowBase2\Mail\MailerFactory;
use Paheon\MeowBase2\Mail\MailBoxFactory;

$config = $container->get(Config::class);
// Config 已合併 meowbase-data/config/Mail/000-Mail.php

$mailer = MailerFactory::createFromConfig($config);
$mailbox = MailBoxFactory::createFromConfig($config);

// 或透過 DI（工廠已註冊綁定）：
// $mailer = $container->get(\Paheon\MeowBase2\Mail\Mailer::class);
```

### 5. 切換 IMAP 帳號 (MailBox)

在 MailBox 設定中定義多個帳號（`accounts` + `default`）：

```php
// MailBoxFactory::buildWebklexConfig() 之後預期的結構
$config = [
    'default' => 'default',
    'accounts' => [
        'default' => ['host' => 'imap-a.example.com', 'port' => 993, 'username' => 'a@example.com', 'password' => 'a'],
        'backup'  => ['host' => 'imap-b.example.com', 'port' => 993, 'username' => 'b@example.com', 'password' => 'b'],
    ],
];
```

```php
$mailbox->setAccount('backup');
if ($mailbox->connect()) {
    print_r($mailbox->listFolderNames());
    $mailbox->disconnect();
}
```

## 常用 members（精簡） (Common members (concise))

- **Mailer**: `send()`, `setDispatcher()`, `sendFromPayload()`, `addAddress()`, `setSubject()`, `setBody()`, `addAttachment()`, `reset()`
- **MailBox**: `connect()`, `disconnect()`, `setAccount()`, `getFolder()`, `listFolderNames()`
- **MailSendHandler**: Queue 的 `mail.send` handler
- **MailerFactory**: `createFromConfig()`, `buildMailerConfig()`
- **MailBoxFactory**: `createFromConfig()`, `buildWebklexConfig()`

## Public API Reference

### `Paheon\MeowBase2\Mail\Mailer`

| 類型 | 成員 | 描述 |
| ---- | ------ | ----------- |
| `const` | `MODE_MAIL`, `MODE_SMTP`, `MODE_SENDMAIL`, `MODE_QMAIL` | Mailer 模式識別常數。 |
| `const` | `QUEUE_TYPE_SEND` | 非同步郵件的 Queue 工作類型（`mail.send`）。 |
| `method` | `__construct(array $config = [])` | 初始化 mailer 與 logger。 |
| `method` | `reset(bool $keepFrom = false, bool $keepSubject = false, bool $keepBody = false, bool $keepAttachments = false): void` | 清除地址、主旨、內文與附件。 |
| `method` | `setConfig(array $setting = []): void` | 套用設定。 |
| `method` | `setMode(string $mode): bool` | 設定發送模式（例如 SMTP）。 |
| `method` | `setTo(array $address): void` | 設定收件人 (To) 地址。 |
| `method` | `setCC(array $address): void` | 設定副本 (CC) 地址。 |
| `method` | `setBCC(array $address): void` | 設定密件副本 (BCC) 地址。 |
| `method` | `setReplyTo(array $address): void` | 設定回覆 (Reply-To) 地址。 |
| `method` | `setFrom(array $address): void` | 設定寄件人 (From) 地址。 |
| `method` | `setSubject(string $subject = ""): void` | 設定郵件主旨。 |
| `method` | `setBody(string $body, bool $isHtml = true, string $altBody = ""): void` | 設定郵件內文與格式。 |
| `method` | `setAltBody(string $altBody): void` | 設定純文字替代內文。 |
| `method` | `addAddress(string $type, array $address, bool $add = true): bool` | 新增指定類型（`to`, `cc`, `bcc`, `from`, `replyto`）的地址。 |
| `method` | `addAttachment(string $path, string $name = '', string $encoding = 'base64', string $type = '', string $disposition = 'attachment'): bool` | 新增檔案附件。 |
| `method` | `addStringAttachment(string $string, string $filename, string $encoding = 'base64', string $type = '', string $disposition = 'attachment'): bool` | 從字串新增附件。 |
| `method` | `addEmbeddedImage(string $path, string $cid, string $name = '', string $encoding = 'base64', string $type = '', string $disposition = 'inline'): bool` | 新增內嵌圖片。 |
| `method` | `getTo(): array` | 取得收件人地址。 |
| `method` | `getCC(): array` | 取得副本地址。 |
| `method` | `getBCC(): array` | 取得密件副本地址。 |
| `method` | `getReplyTo(): array` | 取得回覆地址。 |
| `method` | `getFrom(): array` | 取得寄件人地址。 |
| `method` | `getSubject(): string` | 取得主旨。 |
| `method` | `getBody(): string` | 取得內文。 |
| `method` | `getAltBody(): string` | 取得替代內文。 |
| `method` | `getAttachments(): array` | 取得附件陣列。 |
| `method` | `getHeaders(): string` | 取得 MIME 標頭。 |
| `method` | `getSMTP(): array` | 取得 SMTP 設定。 |
| `method` | `emailValidate(string $email, bool $checkDNS = false): bool` | 驗證電子郵件地址格式，並可選擇驗證其 DNS MX 紀錄。 |
| `method` | `getValidAddr(array\|string $address, string $name = "", bool $checkDNS = false): array` | 過濾並回傳有效的電子郵件地址。 |
| `method` | `setDispatcher(?QueueDispatcher $dispatcher): void` | 設定 `async` 為 true 時使用的 Queue dispatcher。 |
| `method` | `loadFromPayload(array $emailData): void` | 從佇列 payload 還原地址、內文與附件。 |
| `method` | `sendFromPayload(array $emailData): bool` | 載入 payload 並同步發送（由 `MailSendHandler` 使用）。 |
| `method` | `send(): bool` | 立即發送，或於 `async` 為 true 時 enqueue `mail.send`。 |

#### 繼承自 Traits (請參閱 [`Trait.md`](Trait.md))

| Trait | 繼承成員 |
| :--- | :--- |
| `PropertyCtrl` | `__get(string $prop): mixed`<br>`__set(string $prop, mixed $value): void`<br>`massGetter(array $propList): mixed`<br>`massSetter(array $propList): array`<br>`getElemByPath(string $prop, string $path = ""): mixed`<br>`setElemByPath(string $prop, string $path, mixed $value): bool`<br>`isTrue(mixed $value, mixed $matchValue = null): bool` |
| `ErrorCtrl` | `throwException(string $message = "", int $code = 0, ?\Throwable $previous = null): void`<br>`$exceptionClass` (string) |

> **錯誤處理注意事項：** `ErrorCtrl` 提供的 `$lastError` 屬性是透過 `PropertyCtrl` 動態存取的（例如 `$instance->lastError`）。**請注意**，這裡**沒有**專用的 getter 方法。

### `Paheon\MeowBase2\Mail\MailerFactory`

| 類型 | 成員 | 描述 |
| ---- | ------ | ----------- |
| `method` | `static buildMailerConfig(Config $config): array` | 建構 Mailer 的設定陣列。 |
| `method` | `static createFromConfig(Config $config, ?QueueDispatcher $dispatcher = null): Mailer` | 使用全域 Config 建立 Mailer 實例。 |
| `method` | `static registerQueueHandlers(QueueWorker $worker, ContainerInterface $container): void` | **已棄用。** 請改在 Config `Queue.handler` 註冊 `mail.send`。 |
| `method` | `static registerContainerBindings(Container $container): void` | 在 DI 容器中註冊預設的 Mailer 綁定。 |
| `method` | `static getDefinitionsFromContainer(): array` | 回傳 Mailer 的 DI 容器定義。 |

### `Paheon\MeowBase2\Mail\MailBox`

| 類型 | 成員 | 描述 |
| ---- | ------ | ----------- |
| `method` | `__construct(array $config = [])` | 初始化信箱管理器與客戶端。 |
| `method` | `setConfig(array $setting = []): void` | 套用設定。 |
| `method` | `setAccount(string $account): bool` | 切換作用中的 IMAP 帳號。 |
| `method` | `getAccount(): string` | 取得作用中的帳號名稱。 |
| `method` | `connect(?string $account = null): bool` | 連線至 IMAP 伺服器。 |
| `method` | `disconnect(): bool` | 斷開 IMAP 伺服器連線。 |
| `method` | `reconnect(): bool` | 重新連線至 IMAP 伺服器。 |
| `method` | `isConnected(): bool` | 檢查客戶端目前是否已連線。 |
| `method` | `getClient(): ?Client` | 取得底層的 Webklex 客戶端實例。 |
| `method` | `getManager(): ?ClientManager` | 取得底層的 Webklex 客戶端管理器實例。 |
| `method` | `getClientConfig(): array` | 取得完整的客戶端設定陣列。 |
| `method` | `getAccountConfig(): array` | 取得作用中帳號的設定。 |
| `method` | `makeClient(array $accountConfig): ?Client` | 從臨時設定建立獨立的客戶端。 |
| `method` | `getFolder(string $folderName, ?string $delimiter = null, bool $utf7 = false): ?Folder` | 擷取特定資料夾。 |
| `method` | `getFolders(bool $hierarchical = true, ?string $parentFolder = null, bool $softFail = false): ?FolderCollection` | 擷取所有資料夾。 |
| `method` | `listFolderNames(bool $hierarchical = false): array` | 回傳資料夾路徑列表。 |

#### 繼承自 Traits (請參閱 [`Trait.md`](Trait.md))

| Trait | 繼承成員 |
| :--- | :--- |
| `PropertyCtrl` | `__get(string $prop): mixed`<br>`__set(string $prop, mixed $value): void`<br>`massGetter(array $propList): mixed`<br>`massSetter(array $propList): array`<br>`getElemByPath(string $prop, string $path = ""): mixed`<br>`setElemByPath(string $prop, string $path, mixed $value): bool`<br>`isTrue(mixed $value, mixed $matchValue = null): bool` |
| `ErrorCtrl` | `throwException(string $message = "", int $code = 0, ?\Throwable $previous = null): void`<br>`$exceptionClass` (string) |

> **錯誤處理注意事項：** `ErrorCtrl` 提供的 `$lastError` 屬性是透過 `PropertyCtrl` 動態存取的（例如 `$instance->lastError`）。**請注意**，這裡**沒有**專用的 getter 方法。

### `Paheon\MeowBase2\Mail\MailBoxFactory`

| 類型 | 成員 | 描述 |
| ---- | ------ | ----------- |
| `method` | `static buildMailBoxConfig(Config $config): array` | 建構 MailBox 的設定陣列。 |
| `method` | `static buildWebklexConfig(array $settings): array` | 將 MeowBase 設定轉換為 Webklex ClientManager 設定。 |
| `method` | `static createFromConfig(Config $config): MailBox` | 使用全域 Config 建立 MailBox 實例。 |
| `method` | `static registerContainerBindings(Container $container): void` | 在 DI 容器中註冊預設的 MailBox 綁定。 |
| `method` | `static getDefinitionsFromContainer(): array` | 回傳 MailBox 的 DI 容器定義。 |

## Config Reference

Mail 元件依賴於 `meowbase-data/config/Mail/000-Mail.php` 檔案。

> **警告：** `MailerFactory` 與 `MailBoxFactory` 皆從 `Log` 頂層設定鍵（`getConfigByName('Log')`）讀取日誌設定，**而非** `SysLog`。如果你希望郵件工廠自動採用日誌路徑，請確保將其定義在 `Log` 之下。

### `000-Mail.php`

**`Mailer` 區塊**

| 鍵名 | 類型 | 預設值 | 用途 |
| :--- | :--- | :--- | :--- |
| `mode` | string | `'smtp'` | 郵件發送模式 (`mail`, `smtp`, `sendmail`, `qmail`)。 |
| `host` | string | `'smtp.example.com'` | SMTP 伺服器主機。 |
| `port` | int | `587` | SMTP 伺服器通訊埠。 |
| `username` | string | `'user'` | SMTP 使用者名稱。 |
| `password` | string | `'pass'` | SMTP 密碼。 |
| `encryption` | string | `'tls'` | 加密方式 (`tls`, `ssl`, 或留空)。 |
| `auth` | bool | `true` | 是否使用 SMTP 驗證。 |
| `helo` | string | `''` | SMTP HELO 訊息。 |
| `debug` | int | `0` | SMTP 偵錯等級 (0 為關閉)。 |
| `autoTLS` | bool | `true` | 是否自動啟用 TLS 加密。 |
| `timeout` | int | `300` | SMTP 伺服器連線逾時秒數。 |
| `keepalive` | bool | `false` | 是否在發送每封郵件後保持 SMTP 連線。 |
| `checkDNS` | bool | `false` | 在驗證電子郵件地址時，是否一併檢查 DNS MX 紀錄。 |
| `exceptions` | bool | `false` | 發生錯誤時是否拋出例外。 |
| `async` | bool | `false` | 若為 true，`send()` 透過 Queue enqueue `mail.send`（需 `QueueDispatcher`）。 |
| `spoolPath` | string | `MEOWBASE_DATA_PATH . '/spool'` | 舊版工廠預設；非同步發送不再使用（保留以相容舊設定）。 |
| `logPath` | string | `Log['path']` | (工廠預設) Mailer 日誌的目錄。 |
| `logPrefix` | string | `''` | Mailer 日誌檔案的前綴。 |

**`MailBox` 區塊**

| 鍵名 | 類型 | 預設值 | 用途 |
| :--- | :--- | :--- | :--- |
| `default` | string | `'default'` | 要使用的預設帳號名稱。 |
| `account` | string | `'default'` | `default` 的別名。 |
| `accounts` | array | `[]` | 多個帳號的設定。鍵名為帳號名稱，值為該帳號的設定陣列。 |
| `autoConnect` | bool | `false` | 實例化時是否自動連線。 |
| `exceptions` | bool | `false` | 發生 IMAP 錯誤時是否拋出例外。 |
| `host` | string | `'imap.example.com'` | IMAP 伺服器主機。 |
| `port` | int | `993` | IMAP 伺服器通訊埠。 |
| `protocol` | string | `'imap'` | 使用的通訊協定。 |
| `encryption` | string | `'ssl'` | 加密方式。 |
| `validate_cert` | bool | `true` | 是否驗證 SSL 憑證。 |
| `username` | string | `'user@example.com'` | IMAP 使用者名稱。 |
| `password` | string | `''` | IMAP 密碼。 |
| `authentication` | string | `null` | 驗證方式。 |
| `timeout` | int | `30` | 連線逾時秒數。 |
| `rfc` | string | `'RFC2822'` | 標準 RFC 格式。 |
| `proxy` | array | `[]` | 代理伺服器設定。 |
| `extensions` | array | `[]` | 要啟用的 IMAP 擴充功能。 |
| `ssl_options` | array | `[]` | SSL context 設定選項。 |
| `client` | array | `[]` | 直接傳遞給 Webklex `ClientManager` 的完整設定陣列。 |
| `date_format` | string | `null` | 全域 Webklex 日期格式設定。 |
| `security` | array | `null` | 全域 Webklex 安全性設定。 |
| `options` | array | `[...]` | 額外的 Webklex 客戶端選項 (例如 `fetch`, `debug`)。 |
| `decoding` | array | `null` | 全域 Webklex 訊息解碼選項。 |
| `flags` | array | `null` | 全域 Webklex 訊息旗標設定。 |
| `events` | array | `null` | 全域 Webklex 事件監聽器設定。 |
| `masks` | array | `null` | 全域 Webklex 預設遮罩設定。 |
| `logPath` | string | `Log['path']` | (工廠預設) MailBox 日誌的目錄。 |
| `logPrefix` | string | `'mailbox_'` | (工廠預設) MailBox 日誌檔案的前綴。 |
