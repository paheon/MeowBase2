# Mail — Email sending and IMAP mailbox wrapper

[正體中文](../zh-Hant/Mail.md)

## Design Philosophy

The Mail component provides a robust, unified interface for both sending emails and reading from IMAP mailboxes. It wraps popular, battle-tested libraries (`PHPMailer` for sending, `Webklex/PHPIMAP` for reading) and integrates them seamlessly into the MeowBase2 ecosystem. By utilizing factories and the dependency injection container, it ensures that mail services are easily configurable, testable, and decoupled from global state. When `async` is enabled, `Mailer` queues outbound mail via the Queue subsystem (`mail.send` fire-and-forget jobs), so web requests return quickly while CLI or pool workers deliver messages in the background.

## How it works & when to use

- **Mailer**: A wrapper around `PHPMailer`. It handles address validation, MIME message construction, attachments, and embedded images. It supports direct sending via SMTP/Sendmail/Mail or asynchronous delivery via Queue (`QueueDispatcher::fireAndForget('mail.send', …)`).
- **MailerFactory**: Resolves the `Mailer` instance from the DI container, injecting configuration from `Mail/Mailer` and mapping logging settings.
- **MailBox**: A wrapper around `Webklex/PHPIMAP`. It manages IMAP connections, account switching, and folder retrieval. It supports multiple account configurations and allows on-the-fly switching using `setAccount()`.
- **MailBoxFactory**: Resolves the `MailBox` instance, converting flat MeowBase configuration into the nested structure expected by the Webklex client manager.

**When to use:**
- Use `Mailer` when you need to send transactional emails, newsletters, or notifications. Use its `async` mode to offload sending to a Queue worker (`MailSendHandler` is registered automatically when you create a worker via `QueueFactory`).
- Use `MailBox` when your application needs to read, parse, or process incoming emails (e.g., a support ticketing system or automated bounce handling).

## Lifecycle

Two paths: **send** (`Mailer`) and **read** (`MailBox`). Config lives under `meowbase-data/config/Mail/000-Mail.php` (`Mailer` / `MailBox` sections).

```text
Send (Mailer)                              Read (MailBox)
─────────────                              ──────────────
1. MailerFactory::createFromConfig
   or $container->get(Mailer::class)
2. compose:
   addAddress / setSubject / setBody
   [addAttachment / addEmbeddedImage]
3a. async=false → send()  → SMTP / mail
3b. async=true  → send()  → Queue fire-and-forget (mail.send)
4. (CLI / worker) `MailSendHandler` via `php bin/smtpQueue.php`
   → sendFromPayload() → real SMTP send
                                               1. MailBoxFactory::createFromConfig
                                                  or $container->get(MailBox::class)
                                               2. setAccount() (optional)
                                               3. connect()
                                               4. getFolder / listFolderNames
                                                  → Webklex messages()->…->get()
                                               5. disconnect()
```

| Step | Who | What |
|------|-----|------|
| Resolve | `MailerFactory` / `MailBoxFactory` | Build from `Config` (`Mail/Mailer`, `Mail/MailBox`); inject `QueueDispatcher` when available; fill `logPath` defaults |
| Compose | `Mailer` | Addresses, subject, HTML/plain body, attachments |
| Send now | `Mailer::send()` | When `async` is false: PHPMailer sends immediately |
| Queue | `Mailer::send()` | When `async` is true: `fireAndForget('mail.send', …)` with serialized email payload (requires `setDispatcher()` or container wiring) |
| Deliver | `MailSendHandler` | Worker loads payload via `sendFromPayload()` and sends synchronously |
| Connect | `MailBox::connect()` | Open IMAP for default or named account |
| Fetch | `getFolder` + Webklex | List/fetch messages on the Folder API |
| Close | `MailBox::disconnect()` | Drop the IMAP session |

Factories also read logging paths from the top-level `Log` config key (not `SysLog`).

## Usage

**Sending an Email (Mailer)**

```php
use Paheon\MeowBase2\Mail\Mailer;

// Assuming $container is your DI container
$mailer = $container->get(Mailer::class);

$mailer->addAddress('to', ['recipient@example.com' => 'Recipient Name']);
$mailer->addAddress('from', ['sender@example.com' => 'Sender Name']);
$mailer->setSubject('Hello from MeowBase2');
$mailer->setBody('<h1>Hello!</h1><p>This is a test email.</p>', true, 'Hello! This is a test email.');

if ($mailer->send()) {
    echo "Email sent successfully!";
}
```

**Reading Emails (MailBox)**

```php
use Paheon\MeowBase2\Mail\MailBox;

$mailbox = $container->get(MailBox::class);

// Connect to the default account
if ($mailbox->connect()) {
    $inbox = $mailbox->getFolder('INBOX');
    if ($inbox) {
        // Fetch messages (using Webklex API)
        $messages = $inbox->messages()->all()->limit(10)->get();
        foreach ($messages as $message) {
            echo $message->getSubject() . "\n";
        }
    }
    $mailbox->disconnect();
}
```

## Examples

### 1. Send HTML mail (compose → send)

```php
use Paheon\MeowBase2\Mail\Mailer;

$mailer = $container->get(Mailer::class);

$mailer->addAddress('from', ['noreply@example.com' => 'MeowBase']);
$mailer->addAddress('to', ['user@example.com' => 'User']);
$mailer->setSubject('Order confirmed');
$mailer->setBody(
    '<h1>Thanks</h1><p>Your order <b>#42</b> is confirmed.</p>',
    true,
    'Thanks. Your order #42 is confirmed.'
);
$mailer->addAttachment('/path/to/invoice.pdf', 'invoice.pdf');

if ($mailer->send()) {
    echo "sent\n";
} else {
    echo $mailer->lastError;
}
$mailer->reset(); // clear recipients/body for the next message
```

### 2. Async queue: web enqueues, worker delivers

```php
// Web / request: queue only (container injects QueueDispatcher into Mailer)
$mailer = $container->get(Mailer::class);
$mailer->async = true;
$mailer->addAddress('to', ['user@example.com' => 'User']);
$mailer->setSubject('Welcome!');
$mailer->setBody('<p>Welcome to our platform.</p>');
$mailer->send(); // fireAndForget mail.send — returns immediately
```

```bash
# CLI worker for async mail (MailSendHandler registered automatically)
php bin/smtpQueue.php --type=file --workers=2
# Or omit --type to use Config Queue.driver; --single --once for batch drain
```

### 3. MailBox: connect, list folders, fetch INBOX

Requires a reachable IMAP account in `000-Mail.php` (or ad-hoc config).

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

### 4. Factory from Config (`Mail/` section)

```php
use Paheon\MeowBase2\Config;
use Paheon\MeowBase2\Mail\MailerFactory;
use Paheon\MeowBase2\Mail\MailBoxFactory;

$config = $container->get(Config::class);
// Config already merged meowbase-data/config/Mail/000-Mail.php

$mailer = MailerFactory::createFromConfig($config);
$mailbox = MailBoxFactory::createFromConfig($config);

// Or DI (factories register bindings):
// $mailer = $container->get(\Paheon\MeowBase2\Mail\Mailer::class);
```

### 5. Switch IMAP accounts (MailBox)

Define multiple accounts in MailBox config (`accounts` + `default`):

```php
// Structure expected after MailBoxFactory::buildWebklexConfig()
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

## Common members (concise)

- **Mailer**: `send()`, `setDispatcher()`, `sendFromPayload()`, `addAddress()`, `setSubject()`, `setBody()`, `addAttachment()`, `reset()`
- **MailBox**: `connect()`, `disconnect()`, `setAccount()`, `getFolder()`, `listFolderNames()`
- **MailSendHandler**: Queue handler for `mail.send`
- **MailerFactory**: `createFromConfig()`, `buildMailerConfig()`, `registerQueueHandlers()`
- **MailBoxFactory**: `createFromConfig()`, `buildWebklexConfig()`

## Public API Reference

### `Paheon\MeowBase2\Mail\Mailer`

| Type | Member | Description |
| ---- | ------ | ----------- |
| `const` | `MODE_MAIL`, `MODE_SMTP`, `MODE_SENDMAIL`, `MODE_QMAIL` | Mailer mode identifiers. |
| `const` | `QUEUE_TYPE_SEND` | Queue job type for async mail (`mail.send`). |
| `method` | `__construct(array $config = [])` | Initializes the mailer and logger. |
| `method` | `reset(bool $keepFrom = false, bool $keepSubject = false, bool $keepBody = false, bool $keepAttachments = false): void` | Clears addresses, subject, body, and attachments. |
| `method` | `setConfig(array $setting = []): void` | Applies configuration settings. |
| `method` | `setMode(string $mode): bool` | Sets the mailing mode (e.g., SMTP). |
| `method` | `setTo(array $address): void` | Sets the To address. |
| `method` | `setCC(array $address): void` | Sets the CC address. |
| `method` | `setBCC(array $address): void` | Sets the BCC address. |
| `method` | `setReplyTo(array $address): void` | Sets the Reply-To address. |
| `method` | `setFrom(array $address): void` | Sets the From address. |
| `method` | `setSubject(string $subject = ""): void` | Sets the email subject. |
| `method` | `setBody(string $body, bool $isHtml = true, string $altBody = ""): void` | Sets the email body and format. |
| `method` | `setAltBody(string $altBody): void` | Sets the plain-text alternative body. |
| `method` | `addAddress(string $type, array $address, bool $add = true): bool` | Adds addresses of a specific type (`to`, `cc`, `bcc`, `from`, `replyto`). |
| `method` | `addAttachment(string $path, string $name = '', string $encoding = 'base64', string $type = '', string $disposition = 'attachment'): bool` | Adds a file attachment. |
| `method` | `addStringAttachment(string $string, string $filename, string $encoding = 'base64', string $type = '', string $disposition = 'attachment'): bool` | Adds an attachment from a string. |
| `method` | `addEmbeddedImage(string $path, string $cid, string $name = '', string $encoding = 'base64', string $type = '', string $disposition = 'inline'): bool` | Adds an embedded image. |
| `method` | `getTo(): array` | Returns To addresses. |
| `method` | `getCC(): array` | Returns CC addresses. |
| `method` | `getBCC(): array` | Returns BCC addresses. |
| `method` | `getReplyTo(): array` | Returns Reply-To addresses. |
| `method` | `getFrom(): array` | Returns the From address. |
| `method` | `getSubject(): string` | Returns the subject. |
| `method` | `getBody(): string` | Returns the body. |
| `method` | `getAltBody(): string` | Returns the alternative body. |
| `method` | `getAttachments(): array` | Returns the attachments array. |
| `method` | `getHeaders(): string` | Returns the MIME headers. |
| `method` | `getSMTP(): array` | Returns the SMTP configuration. |
| `method` | `emailValidate(string $email, bool $checkDNS = false): bool` | Validates an email address format and optionally its DNS MX record. |
| `method` | `getValidAddr(array\|string $address, string $name = "", bool $checkDNS = false): array` | Filters and returns valid email addresses. |
| `method` | `setDispatcher(?QueueDispatcher $dispatcher): void` | Sets the queue dispatcher used when `async` is true. |
| `method` | `loadFromPayload(array $emailData): void` | Restores addresses, body, and attachments from a queued payload. |
| `method` | `sendFromPayload(array $emailData): bool` | Loads payload and sends synchronously (used by `MailSendHandler`). |
| `method` | `send(): bool` | Sends immediately, or enqueues `mail.send` when `async` is true. |

#### Inherited from traits (see [`Trait.md`](Trait.md))

| Trait | Inherited Members |
| :--- | :--- |
| `PropertyCtrl` | `__get(string $prop): mixed`<br>`__set(string $prop, mixed $value): void`<br>`massGetter(array $propList): mixed`<br>`massSetter(array $propList): array`<br>`getElemByPath(string $prop, string $path = ""): mixed`<br>`setElemByPath(string $prop, string $path, mixed $value): bool`<br>`isTrue(mixed $value, mixed $matchValue = null): bool` |
| `ErrorCtrl` | `throwException(string $message = "", int $code = 0, ?\Throwable $previous = null): void`<br>`$exceptionClass` (string) |

> **Note on Error Handling:** The `$lastError` property provided by `ErrorCtrl` is accessed dynamically via `PropertyCtrl` (e.g. `$instance->lastError`). There is **no** dedicated getter method.

### `Paheon\MeowBase2\Mail\MailerFactory`

| Type | Member | Description |
| ---- | ------ | ----------- |
| `method` | `static buildMailerConfig(Config $config): array` | Builds the configuration array for Mailer. |
| `method` | `static createFromConfig(Config $config, ?QueueDispatcher $dispatcher = null): Mailer` | Creates a Mailer instance using the global Config. |
| `method` | `static registerQueueHandlers(QueueWorker $worker, ContainerInterface $container): void` | Registers `mail.send` handler on a queue worker. |
| `method` | `static registerContainerBindings(Container $container): void` | Registers default Mailer bindings in the DI container. |
| `method` | `static getDefinitionsFromContainer(): array` | Returns DI container definitions for Mailer. |

### `Paheon\MeowBase2\Mail\MailBox`

| Type | Member | Description |
| ---- | ------ | ----------- |
| `method` | `__construct(array $config = [])` | Initializes the mailbox manager and client. |
| `method` | `setConfig(array $setting = []): void` | Applies configuration settings. |
| `method` | `setAccount(string $account): bool` | Switches the active IMAP account. |
| `method` | `getAccount(): string` | Returns the active account name. |
| `method` | `connect(?string $account = null): bool` | Connects to the IMAP server. |
| `method` | `disconnect(): bool` | Disconnects from the IMAP server. |
| `method` | `reconnect(): bool` | Reconnects to the IMAP server. |
| `method` | `isConnected(): bool` | Checks if the client is currently connected. |
| `method` | `getClient(): ?Client` | Returns the underlying Webklex client instance. |
| `method` | `getManager(): ?ClientManager` | Returns the underlying Webklex client manager instance. |
| `method` | `getClientConfig(): array` | Returns the full client configuration array. |
| `method` | `getAccountConfig(): array` | Returns the configuration for the active account. |
| `method` | `makeClient(array $accountConfig): ?Client` | Creates a standalone client from ad-hoc settings. |
| `method` | `getFolder(string $folderName, ?string $delimiter = null, bool $utf7 = false): ?Folder` | Retrieves a specific folder. |
| `method` | `getFolders(bool $hierarchical = true, ?string $parentFolder = null, bool $softFail = false): ?FolderCollection` | Retrieves all folders. |
| `method` | `listFolderNames(bool $hierarchical = false): array` | Returns a list of folder paths. |

#### Inherited from traits (see [`Trait.md`](Trait.md))

| Trait | Inherited Members |
| :--- | :--- |
| `PropertyCtrl` | `__get(string $prop): mixed`<br>`__set(string $prop, mixed $value): void`<br>`massGetter(array $propList): mixed`<br>`massSetter(array $propList): array`<br>`getElemByPath(string $prop, string $path = ""): mixed`<br>`setElemByPath(string $prop, string $path, mixed $value): bool`<br>`isTrue(mixed $value, mixed $matchValue = null): bool` |
| `ErrorCtrl` | `throwException(string $message = "", int $code = 0, ?\Throwable $previous = null): void`<br>`$exceptionClass` (string) |

> **Note on Error Handling:** The `$lastError` property provided by `ErrorCtrl` is accessed dynamically via `PropertyCtrl` (e.g. `$instance->lastError`). There is **no** dedicated getter method.

### `Paheon\MeowBase2\Mail\MailBoxFactory`

| Type | Member | Description |
| ---- | ------ | ----------- |
| `method` | `static buildMailBoxConfig(Config $config): array` | Builds the configuration array for MailBox. |
| `method` | `static buildWebklexConfig(array $settings): array` | Converts MeowBase settings to a Webklex ClientManager config. |
| `method` | `static createFromConfig(Config $config): MailBox` | Creates a MailBox instance using the global Config. |
| `method` | `static registerContainerBindings(Container $container): void` | Registers default MailBox bindings in the DI container. |
| `method` | `static getDefinitionsFromContainer(): array` | Returns DI container definitions for MailBox. |

## Config Reference

The Mail component relies on the `meowbase-data/config/Mail/000-Mail.php` file.

> **WARNING:** Both `MailerFactory` and `MailBoxFactory` read logging configuration from the `Log` top-level configuration key (`getConfigByName('Log')`), **not** `SysLog`. Ensure your logging path is defined under `Log` if you want it automatically picked up by the mail factories.

### `000-Mail.php`

**`Mailer` Section**

| Key | Type | Default | Purpose |
| :--- | :--- | :--- | :--- |
| `mode` | string | `'smtp'` | The mailing mode (`mail`, `smtp`, `sendmail`, `qmail`). |
| `host` | string | `'smtp.example.com'` | The SMTP server host. |
| `port` | int | `587` | The SMTP server port. |
| `username` | string | `'user'` | The SMTP username. |
| `password` | string | `'pass'` | The SMTP password. |
| `encryption` | string | `'tls'` | The encryption method (`tls`, `ssl`, or empty). |
| `auth` | bool | `true` | Whether to use SMTP authentication. |
| `helo` | string | `''` | SMTP HELO of the message. |
| `debug` | int | `0` | SMTP debug level (0 for off). |
| `autoTLS` | bool | `true` | Whether to enable TLS encryption automatically. |
| `timeout` | int | `300` | SMTP server timeout in seconds. |
| `keepalive` | bool | `false` | Whether to keep SMTP connection open after each message. |
| `checkDNS` | bool | `false` | Whether to validate DNS MX records when checking emails. |
| `exceptions` | bool | `false` | Whether to throw exceptions on errors. |
| `async` | bool | `false` | If true, `send()` enqueues `mail.send` via Queue (requires `QueueDispatcher`). |
| `spoolPath` | string | `MEOWBASE_DATA_PATH . '/spool'` | Legacy factory default; not used for async delivery (kept for backward-compatible config). |
| `logPath` | string | `Log['path']` | (Factory default) Directory for mailer logs. |
| `logPrefix` | string | `''` | Prefix for mailer log files. |

**`MailBox` Section**

| Key | Type | Default | Purpose |
| :--- | :--- | :--- | :--- |
| `default` | string | `'default'` | The default account name to use. |
| `account` | string | `'default'` | Alias for `default`. |
| `accounts` | array | `[]` | Multiple account configurations. Keys are account names, values are account settings. |
| `autoConnect` | bool | `false` | Whether to connect automatically on instantiation. |
| `exceptions` | bool | `false` | Whether to throw exceptions on IMAP errors. |
| `host` | string | `'imap.example.com'` | The IMAP server host. |
| `port` | int | `993` | The IMAP server port. |
| `protocol` | string | `'imap'` | The protocol to use. |
| `encryption` | string | `'ssl'` | The encryption method. |
| `validate_cert` | bool | `true` | Whether to validate the SSL certificate. |
| `username` | string | `'user@example.com'` | The IMAP username. |
| `password` | string | `''` | The IMAP password. |
| `authentication` | string | `null` | The authentication method. |
| `timeout` | int | `30` | Connection timeout in seconds. |
| `rfc` | string | `'RFC2822'` | Standard RFC format. |
| `proxy` | array | `[]` | Proxy settings. |
| `extensions` | array | `[]` | IMAP extensions to enable. |
| `ssl_options` | array | `[]` | SSL context options. |
| `client` | array | `[]` | Passthrough for full Webklex `ClientManager` config array. |
| `date_format` | string | `null` | Global Webklex setting for date formatting. |
| `security` | array | `null` | Global Webklex setting for security configuration. |
| `options` | array | `[...]` | Additional Webklex client options (e.g., `fetch`, `debug`). |
| `decoding` | array | `null` | Global Webklex setting for message decoding options. |
| `flags` | array | `null` | Global Webklex setting for message flags. |
| `events` | array | `null` | Global Webklex setting for event listeners. |
| `masks` | array | `null` | Global Webklex setting for default masks. |
| `logPath` | string | `Log['path']` | (Factory default) Directory for mailbox logs. |
| `logPrefix` | string | `'mailbox_'` | (Factory default) Prefix for mailbox log files. |
