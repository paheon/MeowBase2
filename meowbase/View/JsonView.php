<?php
/**
 * View.php - PHP template renderer
 *
 * assign() keeps data for later renders. render() includes a PHP template from
 * the view directory and returns the captured HTML. A template may call
 * layout() to wrap itself, partial() to include another template, and e() to
 * escape text. Missing templates and names that leave the view directory fail.
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2\View
 */
namespace Paheon\MeowBase2\View;

use InvalidArgumentException;
use RuntimeException;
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
    protected array  $data = [];
    protected int    $encodeFlats = 0;

    public function __construct(MeowBase $meow, int $encodeFlats = 0) {
        $this->denyWrite = array_merge($this->denyWrite, ['meow']);
        $this->meow = $meow;
        $this->encodeFlats = $encodeFlats;
        $this->exceptionClass = InvalidArgumentException::class;
    }

    /**
     * Render a template
     * @param array<string, mixed> $data
     */
    public function render(array $data = [], ?string $template = null): ?string {
        // No Plain template
        if (!$template) {
            
            $this->code = json_encode($template);
        } 
        $name = $template ?? ($this->template !== '' ? $this->template : null);
        if ($name === null || $name === '') {
            $this->meow->triggerEvent('onViewRenderEnd', $this);
            return null;
        }
        $vars = array_merge($this->data, $data);
        $body = $this->capture($this->resolve($name), $vars);
        if ($this->layout !== '') {
            $layout = $this->layout;
            $this->layout = '';
            $body = $this->capture($this->resolve($layout), array_merge($vars, ['content' => $body]));
        }
        return $body;
    }
}
