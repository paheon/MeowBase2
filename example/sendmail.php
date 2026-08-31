<?php
/**
 * sendmail.php - Queue a mail.send envelope (producer only)
 *
 * Dual-mode example (CLI and web). This script only builds the email payload,
 * wraps it in a mail.send QueueEnvelope, and fireAndForget()s via QueueDispatcher.
 * It never opens SMTP or uses Mailer::send().
 *
 * Delivery runs in bin/queue.php: QueueReceiver -> MailSendHandler ->
 * Mailer::sendFromPayload() -> SMTP.
 *
 * Producer (this file) and consumer (queue) MUST use the same Queue.driver
 * (file, shm, memcached, redis, socket, or memory). Socket also needs a broker:
 *   php bin/queue.php --type=socket --broker
 *
 * Usage:
 *   php example/sendmail.php --to=you@example.com
 *   php example/sendmail.php --to=you@example.com --from=me@example.com --deliver
 *   php example/sendmail.php --to=you@example.com --driver=file --start-worker
 *   php -S 127.0.0.1:8080 -t example
 *   http://127.0.0.1:8080/sendmail.php
 *
 *   php bin/queue.php
 *   php bin/queue.php --type=file
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.1.0
 * @license MIT
 * @package Paheon\MeowBase2
 */
use Paheon\MeowBase2\Container;
use Paheon\MeowBase2\HTML\Response;
use Paheon\MeowBase2\Mail\Mailer;
use Paheon\MeowBase2\MeowBase;
use Paheon\MeowBase2\Queue\QueueFactory;
use Paheon\MeowBase2\SysLog\SysLog;
use PHPMailer\PHPMailer\PHPMailer;

$prgStartTime = microtime(true);

// Autoloader is resolved from the project root.
$meowDocRoot = __DIR__;
if (file_exists("PathConfig.php")) {
    $dirConfig = @include("PathConfig.php");
    if (is_array($dirConfig)) {
        if (isset($dirConfig["meowDocRoot"])) {
            $meowDocRoot = $dirConfig["meowDocRoot"];
        }
    }
}
require_once $meowDocRoot . '/vendor/autoload.php';

// Config, SysLog, Profiler, Queue, Mailer factories (MeowBase webAccess follows SAPI).
$container = new Container();
$meow = $container->get(MeowBase::class);
$config = $meow->config;

// CLI mode detection //
$isCli = !$meow->webAccess;

/**
 * Read the same fields from getopt (CLI) or GET/POST (web).
 *
 * @return array{to: string, from: string, subject: string, body: string, driver: string, startWorker: bool, deliver: bool, help: bool, json: bool, submitted: bool}
 */
function parseSendmailInput(bool $isCli, array $argv): array {
    $defaults = [
        'to' => '',
        'from' => '',
        'subject' => 'MeowBase2 queue mail example',
        'body' => '',
        'driver' => '',
        'startWorker' => false,
        'deliver' => false,
        'help' => false,
        'json' => false,
        'submitted' => false,
    ];

    if ($isCli) {
        // Getopt expects a space-separated list of options. --form is a --from typo alias.
        $opts = getopt('', ['to:', 'from:', 'form:', 'subject:', 'body:', 'driver:', 'start-worker', 'deliver', 'help', 'json']) ?: [];
        $from = isset($opts['from']) ? (string)$opts['from'] : (isset($opts['form']) ? (string)$opts['form'] : '');

        return [
            'to' => isset($opts['to']) ? (string)$opts['to'] : '',
            'from' => $from,
            'subject' => isset($opts['subject']) ? (string)$opts['subject'] : $defaults['subject'],
            'body' => isset($opts['body']) ? (string)$opts['body'] : '',
            'driver' => isset($opts['driver']) ? strtolower(trim((string)$opts['driver'])) : '',
            'startWorker' => array_key_exists('start-worker', $opts),
            'deliver' => array_key_exists('deliver', $opts),
            'help' => array_key_exists('help', $opts),
            'json' => array_key_exists('json', $opts),
            'submitted' => isset($opts['to']),
        ];
    }

    // POST overrides GET so a form submit wins over a query string.
    $method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    $to = isset($_REQUEST['to']) ? trim((string)$_REQUEST['to']) : '';
    $accept = (string)($_SERVER['HTTP_ACCEPT'] ?? '');
    $format = isset($_REQUEST['format']) ? strtolower(trim((string)$_REQUEST['format'])) : '';
    $json = $format === 'json'
        || array_key_exists('json', $_REQUEST)
        || str_contains($accept, 'application/json');

    return [
        'to' => $to,
        'from' => isset($_REQUEST['from']) ? trim((string)$_REQUEST['from']) : '',
        'subject' => isset($_REQUEST['subject']) && (string)$_REQUEST['subject'] !== ''
            ? (string)$_REQUEST['subject']
            : $defaults['subject'],
        'body' => isset($_REQUEST['body']) ? (string)$_REQUEST['body'] : '',
        'driver' => isset($_REQUEST['driver']) ? strtolower(trim((string)$_REQUEST['driver'])) : '',
        'startWorker' => !empty($_REQUEST['start-worker']) || !empty($_REQUEST['start_worker']),
        'deliver' => !empty($_REQUEST['deliver']),
        'help' => false,
        'json' => $json,
        // GET with ?to=… also sends, so a bookmarkable URL works like CLI --to.
        'submitted' => $method === 'POST' || $to !== '',
    ];
}

/**
 * Mailer::setTo / setFrom expect [email => displayName].
 *
 * @return array<string, string> email => name
 */
function parseMailbox(string $raw, string $fallbackName = ''): array {
    $raw = trim($raw);
    if ($raw === '') {
        return [];
    }
    if (preg_match('/^(.*)<([^>]+)>$/', $raw, $match) === 1) {
        $email = trim($match[2]);
        $name = trim($match[1], " \t\"'");

        return [$email => $name];
    }

    return [$raw => $fallbackName];
}

function printSendmailHelp(): void {
    fwrite(STDOUT, <<<TXT
Queue a mail.send envelope (fire-and-forget). This process never opens SMTP.
SMTP delivery is handled by bin/queue.php -> MailSendHandler -> Mailer.

How it works:
  sendmail.php  --build payload + dispatch-->  Queue (mail.send envelope)
  bin/queue.php --MailSendHandler------------>  Mailer::sendFromPayload() -> SMTP

CLI:
  php example/sendmail.php --to=you@example.com [options]

Web:
  php -S 127.0.0.1:8080 -t example
  http://127.0.0.1:8080/sendmail.php
  http://127.0.0.1:8080/sendmail.php?to=you@example.com&format=json

Options (CLI flags / form fields):
  --to=ADDR          Recipient (required to send). you@example.com or "Name <you@example.com>"
  --from=ADDR        Sender; default is Mail config SMTP username when it looks like an email
  --subject=TEXT     Subject line
  --body=HTML        HTML body (a short demo body is used if omitted)
  --driver=TYPE      Override Config Queue.driver for this process only
                     (file|shm|apcu|memcached|redis|socket|memory)
  --deliver          After enqueue, run queue --once --single and wait for SMTP
  --start-worker     Detach php bin/queue.php --type=DRIVER (does not wait for SMTP)
  --json / format=json   Machine-readable result
  --help             Show this help (CLI)

Worker (other terminal, same driver as this script):
  php bin/queue.php
  php bin/queue.php --type=file
  php bin/queue.php --type=socket --broker   (required first when driver is socket)

Set SMTP in meowbase-data/config/Mail (000-Mail.php or myconfig.php / smtpconfig.php).

TXT);
}

function isValidEmail(string $email): bool {
    return PHPMailer::validateAddress($email);
}

/**
 * Build data.email for a mail.send envelope (MailSendHandler / Mailer::loadFromPayload).
 *
 * @param array<string, string> $to
 * @param array<string, string> $from
 * @return array<string, mixed>
 */
function buildMailEnvelopePayload(array $to, array $from, string $subject, string $body, string $altBody = ''): array {
    return [
        'from' => $from,
        'to' => $to,
        'cc' => [],
        'bcc' => [],
        'replyTo' => [],
        'subject' => $subject,
        'body' => $body,
        'altBody' => $altBody,
        'timestamp' => time(),
        'headers' => [],
        'useHTML' => true,
        'attachments' => [],
        'embeddedImages' => [],
        'stringAttachments' => [],
    ];
}

/**
 * Launch queue in the background. Does not wait for SMTP delivery.
 *
 * @param list<string> $cmd
 */
function startDetachedWorker(array $cmd): bool {
    if ($cmd === []) {
        return false;
    }
    $quoted = implode(' ', array_map('escapeshellarg', $cmd));
    if (PHP_OS_FAMILY === 'Windows') {
        $handle = popen('start /B "" ' . $quoted, 'r');
        if (!is_resource($handle)) {
            return false;
        }
        pclose($handle);

        return true;
    }

    exec($quoted . ' > /dev/null 2>&1 &');

    return true;
}

/**
 * Run queue in the foreground until it exits (--once --single).
 *
 * @param list<string> $cmd
 * @return array{ok: bool, exitCode: int, stdout: string, stderr: string}
 */
function runForegroundWorker(array $cmd): array {
    $quoted = implode(' ', array_map('escapeshellarg', $cmd));
    $descriptors = [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];
    $proc = proc_open($quoted, $descriptors, $pipes);
    if (!is_resource($proc)) {
        return ['ok' => false, 'exitCode' => -1, 'stdout' => '', 'stderr' => 'Failed to start worker process'];
    }
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]) ?: '';
    $stderr = stream_get_contents($pipes[2]) ?: '';
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exitCode = proc_close($proc);

    return [
        'ok' => $exitCode === 0,
        'exitCode' => $exitCode,
        'stdout' => trim($stdout),
        'stderr' => trim($stderr),
    ];
}

function h(string $value): string {
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/**
 * HTML form plus optional enqueue result. Copy is English-only.
 *
 * @param array<string, mixed> $args
 * @param array<string, mixed>|null $result
 */
function renderSendmailPage(array $args, ?array $result, ?string $error, string $configDriver): string {
    $drivers = ['', 'file', 'shm', 'memcached', 'redis', 'socket', 'memory'];
    $driver = (string)$args['driver'];
    $status = '';
    if ($error !== null) {
        $status = '<p class="err">' . h($error) . '</p>';
    } elseif ($result !== null) {
        $status = '<p class="ok">Queued mail.send. This request did not open SMTP; a worker will send later.</p><dl>'
            . '<dt>job id</dt><dd>' . h((string)($result['jobId'] ?? '')) . '</dd>'
            . '<dt>driver</dt><dd>' . h((string)$result['driver']) . '</dd>'
            . '<dt>smtp host</dt><dd>' . h((string)$result['smtpHost']) . '</dd>'
            . '<dt>from</dt><dd>' . h((string)$result['from']) . '</dd>'
            . '<dt>to</dt><dd>' . h((string)$result['to']) . '</dd>'
            . '<dt>subject</dt><dd>' . h((string)$result['subject']) . '</dd>'
            . '<dt>enqueue ms</dt><dd>' . h((string)$result['enqueueMs']) . '</dd>'
            . '<dt>type</dt><dd>' . h((string)$result['type']) . '</dd>'
            . '</dl>';
        if (!empty($result['socketHint'])) {
            $status .= '<p>Socket driver: start the broker first with <code>php bin/queue.php --type=socket --broker</code></p>';
        }
        if (!empty($result['delivered'])) {
            $status .= '<p class="ok">Worker ran MailSendHandler and opened SMTP (exit '
                . h((string)$result['deliverExit']) . ').</p>';
        } elseif (array_key_exists('deliverExit', $result) && $result['deliverExit'] !== null) {
            $status .= '<p class="err">Worker ran but SMTP may have failed (exit '
                . h((string)$result['deliverExit']) . '). Check the log for MailSendHandler / Email sent.</p>';
        } elseif (!empty($result['workerStarted'])) {
            $status .= '<p>Started a detached worker (still non-blocking for SMTP): <code>' . h((string)$result['workerCmd']) . '</code></p>';
        } else {
            $status .= '<p>Queued only — SMTP has not run. Deliver with <code>--deliver</code> or in another terminal:<br>'
                . '<code>' . h((string)$result['workerCmd']) . '</code><br>'
                . '<code>php bin/queue.php --once --single</code></p>';
        }
    }

    $options = '';
    foreach ($drivers as $value) {
        $label = $value === '' ? 'config default (' . $configDriver . ')' : $value;
        $sel = $driver === $value ? ' selected' : '';
        $options .= '<option value="' . h($value) . '"' . $sel . '>' . h($label) . '</option>';
    }

    $checked = !empty($args['startWorker']) ? ' checked' : '';
    $deliverChecked = !empty($args['deliver']) ? ' checked' : '';
    $toVal = h((string)$args['to']);
    $fromVal = h((string)$args['from']);
    $subjectVal = h((string)$args['subject']);
    $bodyVal = h((string)$args['body']);

    return <<<HTML
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>MeowBase2 sendmail (queue)</title>
<style>
body{font-family:system-ui,sans-serif;max-width:40rem;margin:2rem auto;padding:0 1rem;line-height:1.4}
label,dt{font-weight:600} input,textarea,select{width:100%;box-sizing:border-box;margin:.25rem 0 1rem;padding:.4rem}
textarea{min-height:8rem} .row-check{display:flex;align-items:center;gap:.5rem;margin-bottom:1rem}
.row-check input{width:auto;margin:0} .ok{color:#0a6} .err{color:#c00} code,dd{word-break:break-all}
.hint{color:#444;font-size:.95rem}
</style>
</head>
<body>
<h1>Queue mail.send envelope</h1>
<p>This page builds a <code>mail.send</code> payload and dispatches it to the Queue. It does not connect to SMTP.</p>
<p class="hint">Flow: form/CLI → <code>QueueDispatcher::fireAndForget()</code> → Queue → <code>bin/queue.php</code> → <code>MailSendHandler</code> → <code>Mailer::sendFromPayload()</code> → SMTP.</p>
<p class="hint">Producer and worker must share the same Queue driver. Set SMTP under <code>meowbase-data/config/Mail</code>.</p>
{$status}
<form method="post" action="">
<label for="to">To</label>
<input id="to" name="to" type="text" required value="{$toVal}" placeholder="you@example.com">
<label for="from">From (optional)</label>
<input id="from" name="from" type="text" value="{$fromVal}" placeholder="me@example.com">
<label for="subject">Subject</label>
<input id="subject" name="subject" type="text" value="{$subjectVal}">
<label for="body">HTML body (optional)</label>
<textarea id="body" name="body">{$bodyVal}</textarea>
<label for="driver">Queue driver</label>
<select id="driver" name="driver">{$options}</select>
<div class="row-check">
<input id="deliver" name="deliver" type="checkbox" value="1"{$deliverChecked}>
<label for="deliver">Deliver now (run queue --once --single and wait for SMTP)</label>
</div>
<div class="row-check">
<input id="start-worker" name="start-worker" type="checkbox" value="1"{$checked}>
<label for="start-worker">Start a detached queue worker (does not wait for SMTP)</label>
</div>
<button type="submit">Queue email</button>
</form>
<p>CLI: <code>php example/sendmail.php --to=you@example.com</code></p>
</body>
</html>
HTML;
}

/**
 * Print CLI text, JSON, or the HTML form. Never dumps SMTP passwords.
 */
function emitSendmailOutput(bool $isCli, bool $json, MeowBase $meow, array $args, ?array $result, ?string $error, int $status, string $configDriver): void {
    if ($json) {
        $payload = [
            'ok' => $error === null && $result !== null,
            'error' => $error,
            'result' => $result,
        ];
        $body = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($isCli) {
            fwrite($payload['ok'] ? STDOUT : STDERR, $body . PHP_EOL);
            exit($payload['ok'] ? 0 : 1);
        }
        $response = new Response($meow, Response::TYPE_JSON);
        $response->send([], $body, $status);

        return;
    }

    if ($isCli) {
        if ($error !== null) {
            fwrite(STDERR, $error . PHP_EOL);
            exit(1);
        }
        echo "Queued mail.send only (this process did not open SMTP).\n";
        echo "SMTP runs in bin/queue.php -> MailSendHandler -> Mailer::sendFromPayload().\n";
        echo '  job id     : ' . ($result['jobId'] ?? '') . "\n";
        echo '  driver     : ' . $result['driver'] . "\n";
        echo '  smtp host  : ' . $result['smtpHost'] . "\n";
        echo '  from       : ' . $result['from'] . "\n";
        echo '  to         : ' . $result['to'] . "\n";
        echo '  subject    : ' . $result['subject'] . "\n";
        echo '  enqueue ms : ' . $result['enqueueMs'] . "\n";
        echo '  type       : ' . $result['type'] . "\n\n";
        if (!empty($result['socketHint'])) {
            echo "Socket driver: start the broker first:\n  php bin/queue.php --type=socket --broker\n";
        }
        if (!empty($result['delivered'])) {
            echo "SMTP: worker MailSendHandler completed (exit " . $result['deliverExit'] . "). Check log for 'Email sent successfully'.\n";
        } elseif (array_key_exists('deliverExit', $result) && $result['deliverExit'] !== null) {
            echo "SMTP: worker exited " . $result['deliverExit'] . " — mail may not have been sent.\n";
            if (!empty($result['deliverStderr'])) {
                echo $result['deliverStderr'] . "\n";
            }
        } elseif (!empty($result['workerStarted'])) {
            echo 'Started detached worker: ' . $result['workerCmd'] . "\n";
        } else {
            echo "SMTP has not run yet. Deliver now:\n  " . $result['workerCmd'] . " --once --single\n";
            echo "  php bin/queue.php --once --single\n";
        }
        echo "\n";

        return;
    }

    $html = renderSendmailPage($args, $result, $error, $configDriver);
    $response = new Response($meow, Response::TYPE_HTML);
    $response->send([], $html, $status);
}

// Parse command line arguments or HTTP request parameters //
$args = parseSendmailInput($isCli, $argv ?? []);
if ($isCli && ($args['help'] || !$args['submitted'])) {
    printSendmailHelp();
    exit($args['help'] ? 0 : 1);
}

$configDriver = QueueFactory::resolveDriverType((string)(($config->data['Queue']['driver'] ?? QueueFactory::DRIVER_MEMORY)));

// Browser GET with an empty form: show the page, do not enqueue.
if (!$isCli && !$args['submitted']) {
    emitSendmailOutput($isCli, $args['json'], $meow, $args, null, null, 200, $configDriver);
    exit(0);
}

$queueConfig = $config->data['Queue'] ?? [];
if (!is_array($queueConfig)) {
    $queueConfig = [];
}
if ($args['driver'] !== '') {
    try {
        // Override applies to this process only (queue still reads Config unless --type= is passed).
        $queueConfig['driver'] = QueueFactory::resolveDriverType($args['driver']);
        $config->data['Queue'] = $queueConfig;
    } catch (Throwable $e) {
        emitSendmailOutput($isCli, $args['json'], $meow, $args, null, 'Invalid --driver / driver: ' . $e->getMessage(), 400, $configDriver);
        exit(1);
    }
}

$driver = QueueFactory::resolveDriverType((string)($queueConfig['driver'] ?? QueueFactory::DRIVER_MEMORY));

try {
    $dispatcher = QueueFactory::createDispatcher($queueConfig);
} catch (Throwable $e) {
    $hint = $driver === QueueFactory::DRIVER_SOCKET
        ? " Socket driver needs a broker first:\n  php bin/queue.php --type=socket --broker"
        : '';
    emitSendmailOutput($isCli, $args['json'], $meow, $args, null, 'Queue dispatcher failed: ' . $e->getMessage() . $hint, 503, $configDriver);
    exit(1);
}

$mailCfg = $config->getConfigByPath('Mail/Mailer') ?? [];
if (!is_array($mailCfg)) {
    $mailCfg = [];
}

$fromRaw = $args['from'];
if ($fromRaw === '') {
    $user = (string)($mailCfg['username'] ?? '');
    $fromRaw = isValidEmail($user) ? $user : '';
}

$to = parseMailbox($args['to']);
$from = parseMailbox($fromRaw, 'MeowBase2');
$toEmail = (string)array_key_first($to);
$fromEmail = (string)array_key_first($from);
if ($toEmail === '' || !isValidEmail($toEmail)) {
    emitSendmailOutput($isCli, $args['json'], $meow, $args, null, 'Invalid --to / to address: ' . $args['to'], 400, $configDriver);
    exit(1);
}
if ($fromEmail === '' || !isValidEmail($fromEmail)) {
    emitSendmailOutput(
        $isCli,
        $args['json'],
        $meow,
        $args,
        null,
        'Invalid From address. Pass --from=you@example.com (SMTP username in Mail config is not a valid From).',
        400,
        $configDriver
    );
    exit(1);
}

$body = $args['body'] !== ''
    ? $args['body']
    : '<p>Queued by <code>example/sendmail.php</code> via <code>QueueDispatcher</code> '
        . '(<code>mail.send</code> fire-and-forget).</p>'
        . '<p>Delivered later by <code>bin/queue.php</code> → '
        . '<code>MailSendHandler</code> → <code>Mailer::sendFromPayload()</code> → SMTP.</p>';

$altBody = 'Queued by example/sendmail.php; delivered by bin/queue.php.';
$emailData = buildMailEnvelopePayload($to, $from, $args['subject'], $body, $altBody);

$queuedAt = microtime(true);
$jobId = '';
$dispatchError = '';
try {
    $jobId = $dispatcher->fireAndForget(
        Mailer::QUEUE_TYPE_SEND,
        'mailer',
        ['email' => $emailData]
    );
    $ok = true;
} catch (Throwable $e) {
    $ok = false;
    $dispatchError = $e->getMessage();
}
$elapsedMs = (microtime(true) - $queuedAt) * 1000;

if (!$ok) {
    $msg = 'Queue enqueue failed: ' . ($dispatchError !== '' ? $dispatchError : 'unknown error');
    if ($driver === QueueFactory::DRIVER_SOCKET) {
        $msg .= "\nSocket driver needs a broker first:\n  php bin/queue.php --type=socket --broker";
    }
    emitSendmailOutput($isCli, $args['json'], $meow, $args, null, $msg, 502, $configDriver);
    exit(1);
}

$meow->log->sysLogContext('sendmail.php queued mail.send envelope', [
    'jobId' => $jobId,
    'driver' => $driver,
    'to' => $toEmail,
    'from' => $fromEmail,
    'subject' => $args['subject'],
], SysLog::INFO);

$docRoot = realpath((string)$meowDocRoot);
if ($docRoot === false) {
    $docRoot = (string)$meowDocRoot;
}
$workerCmdList = [PHP_BINARY, $docRoot . DIRECTORY_SEPARATOR . 'bin' . DIRECTORY_SEPARATOR . 'queue.php', '--type=' . $driver];
$workerCmd = implode(' ', array_map('escapeshellarg', $workerCmdList));
$started = false;
$deliverExit = null;
$deliverStderr = '';
$delivered = false;
if ($args['deliver']) {
    $deliverCmd = array_merge($workerCmdList, ['--once', '--single']);
    $deliverResult = runForegroundWorker($deliverCmd);
    $deliverExit = $deliverResult['exitCode'];
    $deliverStderr = $deliverResult['stderr'];
    $delivered = $deliverResult['ok'];
    if (!$delivered && $deliverStderr === '') {
        $deliverStderr = $deliverResult['stdout'];
    }
} elseif ($args['startWorker']) {
    $started = startDetachedWorker($workerCmdList);
}

$result = [
    'jobId' => $jobId,
    'driver' => $driver,
    'smtpHost' => (string)($mailCfg['host'] ?? '') . ':' . (string)($mailCfg['port'] ?? ''),
    'from' => $fromEmail,
    'to' => $toEmail,
    'subject' => $args['subject'],
    'enqueueMs' => sprintf('%.1f', $elapsedMs),
    'type' => Mailer::QUEUE_TYPE_SEND,
    'socketHint' => $driver === QueueFactory::DRIVER_SOCKET && !$delivered,
    'workerStarted' => $started,
    'workerCmd' => $workerCmd,
    'delivered' => $delivered,
    'deliverExit' => $deliverExit,
    'deliverStderr' => $deliverStderr,
];

emitSendmailOutput($isCli, $args['json'], $meow, $args, $result, null, 200, $configDriver);
