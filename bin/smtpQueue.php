<?php
/**
 * smtpQueue.php - Background worker for Mailer mail.send jobs
 *
 * Same QueueCliRunner path as bin/queue.php, but allowConfigDriverDefault is true
 * so --type may be omitted and Config Queue.driver is used. Mailer async send()
 * enqueues fire-and-forget mail.send envelopes; QueueFactory::createWorker registers
 * MailSendHandler so workers deliver via SMTP/Sendmail/mail(). Use this process
 * (or a ProcessPool of it) whenever Mailer.async is enabled.
 *
 * Usage:
 *   php bin/smtpQueue.php                  # type from Config Queue.driver
 *   php bin/smtpQueue.php --type=file
 *   php bin/smtpQueue.php --workers=2 --once
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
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

QueueCliRunner::run($meow, '', __FILE__, 'SmtpQueue', true);
