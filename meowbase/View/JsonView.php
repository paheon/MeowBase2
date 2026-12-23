<?php
/**
 * JsonView.php - JSON view
 *
 * assign() stores values. render() JSON-encodes the merged data and returns
 * that string. The template name is unused. encode flags from the constructor
 * are passed to json_encode(). Use Controller::json() when the response type
 * should also become JSON.
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2\View
 */
namespace Paheon\MeowBase2\View;

use InvalidArgumentException;
use Paheon\MeowBase2\MeowBase;
use Paheon\MeowBase2\Trait\ErrorCtrl;
use Paheon\MeowBase2\Trait\PropertyCtrl;

class JsonView implements ViewInterface {

    use PropertyCtrl;
    use ErrorCtrl;

    public const ERR_TEMPLATE = 1;
    public const ERR_DIRECTORY = 2;
    public const ERR_NOT_FOUND = 3;

    protected MeowBase $meow;

    /** @var array<string, mixed> */
    protected array $data = [];
    protected int $encodeFlags = 0;

    /**
     * Stores MeowBase and the json_encode flags used by render().
     * Write-protects meow and uses InvalidArgumentException for ErrorCtrl.
     *
     * @param MeowBase $meow Framework hub used for events.
     * @param int $encodeFlags Flags passed to json_encode().
     */
    public function __construct(MeowBase $meow, int $encodeFlags = 0) {
        $this->denyWrite = array_merge($this->denyWrite, ['meow']);
        $this->meow = $meow;
        $this->encodeFlags = $encodeFlags;
        $this->exceptionClass = InvalidArgumentException::class;
    }

    /**
     * Stores values for later renders. An array merges keys; a string sets one key.
     *
     * @param string|array<string, mixed> $key Field name, or a map of fields.
     * @param mixed $value Value used when $key is a string.
     */
    public function assign(string|array $key, mixed $value = null): void {
        if (is_array($key)) {
            $this->data = array_merge($this->data, $key);
            return;
        }
        $this->data[$key] = $value;
    }

    /**
     * JSON-encodes the assigned data merged with $data and fires onViewRenderEnd.
     * $template is ignored. Returns null when json_encode fails.
     *
     * @param array<string, mixed> $data Values merged over the assigned data.
     * @param string|null $template Unused. JSON output does not load a template.
     * @return string|null JSON text, or null when encoding fails.
     */
    public function render(array $data = [], ?string $template = null): ?string {
        $payload = array_merge($this->data, $data);
        $json = json_encode($payload, $this->encodeFlags);
        $this->meow->triggerEvent('onViewRenderEnd', $this);
        return $json === false ? null : $json;
    }
}
