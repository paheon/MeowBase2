<?php
/**
 * QueueReceiver.php - Consume request envelopes and optionally reply
 *
 * receive() / receiveById() from the request channel, then ack / nack / fail.
 * After QueueWorker runs a handler, respondEnvelope() writes the response channel
 * unless expectResponse is false (fire-and-forget).
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2\Queue
 */
declare(strict_types=1);

namespace Paheon\MeowBase2\Queue;

use Paheon\MeowBase2\Queue\Transport\QueueTransportInterface;
use Paheon\MeowBase2\Trait\PropertyCtrl;

class QueueReceiver {

    use PropertyCtrl;

    protected QueueTransportInterface $transport;

    protected QueueWorker $worker;

    /**
     * Bind the transport and worker. Both properties are write-denied after construction.
     */
    public function __construct(QueueTransportInterface $transport, QueueWorker $worker) {
        $this->denyWrite = array_merge($this->denyWrite, ['transport', 'worker']);
        $this->transport = $transport;
        $this->worker = $worker;
    }

    /**
     * Forward handler registration to the bound QueueWorker.
     *
     * @param QueueEnvelopeHandlerInterface|callable(QueueEnvelope):(?array) $handler
     */
    public function registerHandler(string $type, QueueEnvelopeHandlerInterface|callable $handler): void {
        $this->worker->registerHandler($type, $handler);
    }

    /**
     * Process request jobs until empty or $maxJobs reached (0 = until empty).
     *
     * @return int Number of jobs processed (attempted)
     */
    public function run(int $maxJobs = 0, ?float $timeoutSec = null): int {
        $processed = 0;
        $reqCh = QueueTransportInterface::CHANNEL_REQUEST;
        $resCh = QueueTransportInterface::CHANNEL_RESPONSE;

        while ($maxJobs === 0 || $processed < $maxJobs) {
            $request = $this->transport->receive($reqCh, $timeoutSec);
            if ($request === null) {
                break;
            }

            $payload = $this->worker->processEnvelope($request);
            if ($payload === null) {
                $processed++;
                continue;
            }

            if ($this->expectsResponse($request)) {
                $response = $this->buildResponse($request, $payload);
                $this->transport->dispatch($response, $resCh);
            }
            $this->transport->ack($request, $reqCh);
            $processed++;
        }

        return $processed;
    }

    /**
     * Return true when the request should produce a response envelope.
     * Missing expectResponse stamp defaults to true.
     */
    protected function expectsResponse(QueueEnvelope $request): bool {
        if (!$request->hasStamp('expectResponse')) {
            return true;
        }
        return (bool)$request->stamps['expectResponse'];
    }

    /**
     * Build a response envelope with replyTo set to the request id. When the
     * request has a correlationId, the response gets a new UUID and copies that
     * stamp; otherwise the response reuses the request id.
     *
     * @param array<string, mixed> $payload
     */
    protected function buildResponse(QueueEnvelope $request, array $payload): QueueEnvelope {
        $stamps = ['replyTo' => $request->id];
        if ($request->hasStamp('correlationId')) {
            $stamps['correlationId'] = $request->stamps['correlationId'];
            $id = $this->genID();
        } else {
            $id = $request->id;
        }

        return new QueueEnvelope($id, $request->type, $request->service, $payload, $stamps);
    }

    /** Generate an RFC 4122 version 4 UUID. */
    protected function genID(): string {
        $data = random_bytes(16);
        $data[6] = chr((ord($data[6]) & 0x0f) | 0x40);
        $data[8] = chr((ord($data[8]) & 0x3f) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($data), 4));
    }
}
