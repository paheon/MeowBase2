<?php
/**
 * ApcuQueueTransport.php - APCu-backed cross-process queue (driver: shm)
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

    /** @param array{prefix?: string} $config */
    public function __construct(array $config = []) {
        $this->exceptionClass = RuntimeException::class;
        $this->useException = true;
        if (!extension_loaded('apcu') || !ini_get('apc.enabled')) {
            $this->exceptionClass = InvalidArgumentException::class;
            $this->lastError = 'APCu extension (ext-apcu) with apc.enabled is required for shm queue driver';
            $this->throwException($this->lastError);
        }
        $prefix = (string)($config['prefix'] ?? 'meowbase:queue');
        parent::__construct(new ApcuQueueStore(), $prefix);
    }
}
