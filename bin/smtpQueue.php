<?php
/**
 * smtpQueue.php - Background worker for Mailer mail.send jobs
 *
 * Usage:
 *   php bin/smtpQueue.php                  # type from Config Queue.driver
 *   php bin/smtpQueue.php --type=file
 *   php bin/smtpQueue.php --workers=2 --once
 *
 * Requires Mailer async → fireAndForget(mail.send); MailSendHandler is
 * registered by QueueFactory::createWorker.
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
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

QueueCliRunner::run($meow, '', __FILE__, 'SmtpQueue', true);
