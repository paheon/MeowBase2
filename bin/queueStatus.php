<?php
/**
 * queueStatus.php - Live / one-shot MeowBase2 queue status monitor
 *
 * Read-only CLI: shows Config Queue settings, OS processes matching queue.php /
 * queue.php, and per-driver reachability + depth (file counts, keyed lists,
 * socket ping + optional persist snapshot). Does not claim or consume jobs.
 *
 * Usage:
 *   php bin/queueStatus.php
 *   php bin/queueStatus.php --once
 *   php bin/queueStatus.php --type=socket --interval=1
 *   php bin/queueStatus.php --json --once
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2
 */
declare(strict_types=1);

use Paheon\MeowBase2\Container;
use Paheon\MeowBase2\MeowBase;
use Paheon\MeowBase2\Queue\QueueStatusMonitor;
use Paheon\MeowBase2\SysLog\SysLog;

require_once dirname(__DIR__) . '/vendor/autoload.php';

$container = new Container();
$meow = $container->get(MeowBase::class);
$meow->log->setThreshold(SysLog::WARNING);

if ($meow->webAccess) {
    fwrite(STDERR, "queueStatus.php must be run from the CLI\n");
    exit(1);
}

$opts = getopt('', ['once', 'json', 'type::', 'interval::', 'recentFailed::', 'help']);
if ($opts === false || isset($opts['help'])) {
    fwrite(STDOUT, <<<TXT
Usage: php bin/queueStatus.php [--once] [--json] [--type=driver] [--interval=SEC] [--recentFailed=N]

  (default)   Live refresh every --interval seconds (default 2)
  --once      Print one snapshot and exit
  --json      JSON output instead of text
  --type=     Limit to one driver (file|socket|redis|memcached|shm|memory)
  --interval= Refresh seconds for live mode (default 2)
  --recentFailed=  How many failed job summaries to include (default 5)

TXT);
    exit(isset($opts['help']) ? 0 : 1);
}

$once = array_key_exists('once', $opts);
$asJson = array_key_exists('json', $opts);
$interval = isset($opts['interval']) ? (float)$opts['interval'] : QueueStatusMonitor::DEFAULT_INTERVAL_SEC;
if ($interval < 0.2) {
    $interval = 0.2;
}

$monitor = new QueueStatusMonitor();
$collectOpts = [];
if (isset($opts['type']) && (string)$opts['type'] !== '') {
    $collectOpts['type'] = (string)$opts['type'];
}
if (isset($opts['recentFailed'])) {
    $collectOpts['recentFailed'] = (int)$opts['recentFailed'];
}

if ($once) {
    $report = $monitor->collect($meow, $collectOpts);
    fwrite(STDOUT, ($asJson ? $monitor->formatJson($report) : $monitor->formatText($report)) . PHP_EOL);
    exit(0);
}

$first = true;
while (true) {
    $report = $monitor->collect($meow, $collectOpts);
    $out = $asJson ? $monitor->formatJson($report) : $monitor->formatText($report);
    $isTty = function_exists('stream_isatty') && @stream_isatty(STDOUT);
    if (!$first && !$asJson && $isTty) {
        fwrite(STDOUT, "\033[H\033[2J");
    }
    $first = false;
    fwrite(STDOUT, $out . PHP_EOL);
    if (!$asJson) {
        fwrite(STDOUT, "(Ctrl+C to stop; refresh every {$interval}s)\n");
    }
    usleep((int)($interval * 1_000_000));
}
