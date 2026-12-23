<?php
/**
 * ApcuQueueTransport.php - Queue transport over APCu (driver shm)
 *
 * AbstractKeyedQueueTransport + ApcuQueueStore. Config driver is shm; CLI alias
 * --type=apcu is accepted by QueueFactory::resolveDriverType().
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2\Queue\Transport
 */
declare(strict_types=1);

namespace Paheon\MeowBase2\Queue\Transport;

use Paheon\MeowBase2\Trait\ErrorCtrl;
use InvalidArgumentException;
use RuntimeException;

class ApcuQueueTransport extends AbstractKeyedQueueTransport {

    use ErrorCtrl;

    public const ERR_EXTENSION = 1;

    /**
     * Require APCu with apc.enabled, then construct the keyed transport with
     * an ApcuQueueStore and optional key prefix. Throws when APCu is unavailable.
     *
     * @param array{prefix?: string} $config
     */
    public function __construct(array $config = []) {
        $this->exceptionClass = RuntimeException::class;
        $this->useException = true;
        if (!extension_loaded('apcu') || !ini_get('apc.enabled')) {
            $this->exceptionClass = InvalidArgumentException::class;
            $this->lastError = 'APCu extension (ext-apcu) with apc.enabled is required for shm queue driver';
            $this->throwException($this->lastError, self::ERR_EXTENSION);
        }
        $prefix = (string)($config['prefix'] ?? 'meowbase:queue');
        parent::__construct(new ApcuQueueStore(), $prefix);
    }
}
