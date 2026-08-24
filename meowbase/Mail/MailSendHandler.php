<?php
/**
 * MailSendHandler.php - Queue handler for mail.send jobs
 *
 * Implements QueueEnvelopeHandlerInterface. Expects envelope data.email array,
 * builds a Mailer from Config (synchronous send), and calls sendFromPayload().
 * Registered by QueueFactory::createWorker so bin/smtpQueue.php and generic
 * queue workers can deliver async mail. Returns ['sent' => true] on success;
 * throws via ErrorCtrl on invalid payload or send failure.
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2\Mail
 */
declare(strict_types=1);

namespace Paheon\MeowBase2\Mail;

use Paheon\MeowBase2\Config;
use Paheon\MeowBase2\Queue\QueueEnvelope;
use Paheon\MeowBase2\Queue\QueueEnvelopeHandlerInterface;
use Paheon\MeowBase2\Trait\ErrorCtrl;
use InvalidArgumentException;
use RuntimeException;

class MailSendHandler implements QueueEnvelopeHandlerInterface {

    use ErrorCtrl;

    public function __construct(protected Config $config) {
        $this->useException = true;
    }

    public function handle(QueueEnvelope $envelope): ?array {
        $emailData = $envelope->getDataValue('email');
        if (!is_array($emailData)) {
            $this->lastError = 'mail.send requires data.email array';
            $this->exceptionClass = InvalidArgumentException::class;
            $this->throwException($this->lastError, 1);
            return null;
        }

        $mailer = $this->createMailer();
        if (!$mailer->sendFromPayload($emailData)) {
            $this->lastError = $mailer->lastError ?: 'Mail send failed';
            $this->exceptionClass = RuntimeException::class;
            $this->throwException($this->lastError, 2);
            return null;
        }

        return ['sent' => true];
    }

    protected function createMailer(): Mailer {
        return MailerFactory::createFromConfig($this->config);
    }
}
