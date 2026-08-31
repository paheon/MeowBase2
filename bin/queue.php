<?php
/**
 * queue.php - Unified MeowBase2 queue CLI
 *
 * Boots Container + MeowBase in CLI mode and delegates to QueueCliRunner.
 * Supports every QueueFactory driver (memory, file, shm/apcu, memcached, redis,
 * socket). Modes include a single worker loop (--single / --once / --max / --sleep),
 * an OS-agnostic ProcessPool (--workers / --workerMax), and a socket broker
 * (--type=socket --broker). Omit --type to use Config Queue.driver. Workers
 * register handlers from Config Queue.handler (class or Container service id).
 *
 * Usage:
 *   php bin/queue.php [--type=file] [--workers=N|--single|--once|--max=N|--sleep=N]
 *   php bin/queue.php --type=socket --broker
 *   php bin/queue.php --type=apcu|shm|memcached|redis|memory|file|socket ...
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.1.0
 * @license MIT
 * @package Paheon\MeowBase2
 */
declare(strict_types=1);

use Paheon\MeowBase2\Container;
use Paheon\MeowBase2\MeowBase;
use Paheon\MeowBase2\SysLog\SysLog;
use Paheon\MeowBase2\Queue\QueueCliRunner;

$prgStartTime = microtime(true);

require_once dirname(__DIR__) . '/vendor/autoload.php';

$container = new Container();
$meow = $container->get(MeowBase::class);
$meow->log->setThreshold(SysLog::INFO);

QueueCliRunner::run($meow, '', __FILE__, 'Queue', true);
