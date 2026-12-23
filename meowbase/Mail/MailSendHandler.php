<?php
/**
 * MailSendHandler.php - Queue handler for mail.send jobs
 *
 * Implements QueueEnvelopeHandlerInterface. Expects envelope data.email array,
 * builds a Mailer from MeowBase config (synchronous send), and calls
 * sendFromPayload(). Register in Config Queue.handler (type mail.send) so
 * bin/queue.php workers can deliver async mail without code changes. Returns
 * ['sent' => true] on success; throws via ErrorCtrl on invalid payload or send
 * failure.
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2\Mail
 */
declare(strict_types=1);

namespace Paheon\MeowBase2\Mail;

use Paheon\MeowBase2\MeowBase;
use Paheon\MeowBase2\Queue\QueueEnvelope;
use Paheon\MeowBase2\Queue\QueueEnvelopeHandlerInterface;
use Paheon\MeowBase2\SysLog\SysLog;
use Paheon\MeowBase2\Trait\ErrorCtrl;
use InvalidArgumentException;
use RuntimeException;

class MailSendHandler implements QueueEnvelopeHandlerInterface {

    use ErrorCtrl;

    public const ERR_PAYLOAD = 1;
    public const ERR_SEND = 2;

    /**
     * Stores MeowBase for config and logging, and enables exceptions for handler failures.
     */
    public function __construct(protected MeowBase $meow) {
        $this->useException = true;
    }

    /**
     * Delivers a mail.send envelope by loading data.email into a Mailer and sending synchronously.
     * Returns ['sent' => true] on success. Throws on invalid payload or send failure; logs each stage.
     */
    public function handle(QueueEnvelope $envelope): ?array {
        $log = $this->meow->log;
        $startedAt = microtime(true);
        $baseContext = $this->baseEnvelopeContext($envelope);

        $emailData = $envelope->getDataValue('email');
        if (!is_array($emailData)) {
            $this->lastError = 'mail.send requires data.email array';
            $log->sysLogContext(__METHOD__." - MailSendHandler mail.send rejected: invalid payload", array_merge($baseContext, [
                'action' => 'reject',
                'sent' => false,
                'reason' => $this->lastError,
            ]), SysLog::ERROR);
            $this->exceptionClass = InvalidArgumentException::class;
            $this->throwException($this->lastError, self::ERR_PAYLOAD);
            return null;
        }

        $mailContext = $this->mailContextFromPayload($emailData);
        $log->sysLogContext(__METHOD__." - MailSendHandler received mail.send envelope", array_merge(
            $baseContext,
            $mailContext,
            ['action' => 'received']
        ), SysLog::INFO);

        $mailer = $this->createMailer();
        $deliveryContext = array_merge(
            $baseContext,
            $mailContext,
            ['smtp' => $this->smtpEndpointFromConfig()]
        );

        $log->sysLogContext(__METHOD__." - MailSendHandler delivering mail.send via SMTP", array_merge(
            $deliveryContext,
            ['action' => 'deliver']
        ), SysLog::INFO);

        if (!$mailer->sendFromPayload($emailData)) {
            $this->lastError = $mailer->lastError ?: 'Mail send failed';
            $log->sysLogContext(__METHOD__." - MailSendHandler mail.send failed: email not delivered", array_merge(
                $deliveryContext,
                [
                    'action' => 'failed',
                    'sent' => false,
                    'error' => $this->lastError,
                    'durationMs' => $this->durationMs($startedAt),
                ]
            ), SysLog::ERROR);
            $this->exceptionClass = RuntimeException::class;
            $this->throwException($this->lastError, self::ERR_SEND);
            return null;
        }

        $log->sysLogContext(__METHOD__." - MailSendHandler mail.send succeeded: email delivered", array_merge(
            $deliveryContext,
            [
                'action' => 'succeeded',
                'sent' => true,
                'durationMs' => $this->durationMs($startedAt),
            ]
        ), SysLog::INFO);

        return ['sent' => true];
    }

    /**
     * Builds a Mailer from MeowBase config without attaching a queue dispatcher, so send stays synchronous.
     */
    protected function createMailer(): Mailer {
        return MailerFactory::createFromConfig($this->meow->config);
    }

    /**
     * Returns envelope id, type, and service for structured log context.
     *
     * @return array{envelopeId: string, type: string, service: string}
     */
    protected function baseEnvelopeContext(QueueEnvelope $envelope): array {
        return [
            'envelopeId' => $envelope->id,
            'type' => $envelope->type,
            'service' => $envelope->service,
        ];
    }

    /**
     * Builds log fields from a mail payload: formatted To/From, subject, and the raw address maps.
     *
     * @param array<string, mixed> $emailData
     * @return array{to: string, from: string, subject: string, toList: array<string, string>, fromList: array<string, string>}
     */
    protected function mailContextFromPayload(array $emailData): array {
        $to = is_array($emailData['to'] ?? null) ? $emailData['to'] : [];
        $from = is_array($emailData['from'] ?? null) ? $emailData['from'] : [];
        $subject = (string)($emailData['subject'] ?? '');

        return [
            'to' => $this->formatAddressList($to),
            'from' => $this->formatAddressList($from),
            'subject' => $subject,
            'toList' => $to,
            'fromList' => $from,
        ];
    }

    /**
     * Returns mail mode, host, port, and a log-friendly endpoint (host:port for SMTP, otherwise the mode name).
     * Does not include credentials.
     *
     * @return array{mode: string, host: string, port: int|null, endpoint: string}
     */
    protected function smtpEndpointFromConfig(): array {
        $settings = MailerFactory::buildMailerConfig($this->meow->config);
        $mode = (string)($settings['mode'] ?? Mailer::MODE_MAIL);
        $host = (string)($settings['host'] ?? '');
        $port = isset($settings['port']) ? (int)$settings['port'] : null;
        $endpoint = $mode === Mailer::MODE_SMTP && $host !== ''
            ? $host . ($port !== null ? ':' . $port : '')
            : $mode;

        return [
            'mode' => $mode,
            'host' => $host,
            'port' => $port,
            'endpoint' => $endpoint,
        ];
    }

    /**
     * Formats an email => name map as a comma-separated list for logs. Empty maps become "(empty)".
     *
     * @param array<string, string> $addresses
     */
    protected function formatAddressList(array $addresses): string {
        if ($addresses === []) {
            return '(empty)';
        }

        $parts = [];
        foreach ($addresses as $email => $name) {
            $email = (string)$email;
            $name = is_string($name) ? trim($name) : '';
            $parts[] = $name !== '' ? "{$name} <{$email}>" : $email;
        }

        return implode(', ', $parts);
    }

    /**
     * Returns elapsed milliseconds since $startedAt (a microtime(true) value), rounded to one decimal.
     */
    protected function durationMs(float $startedAt): float {
        return round((microtime(true) - $startedAt) * 1000, 1);
    }
}
