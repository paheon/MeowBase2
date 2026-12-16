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

class View implements ViewInterface {

    use PropertyCtrl;
    use ErrorCtrl;

    public const ERR_TEMPLATE = 1;
    public const ERR_DIRECTORY = 2;
    public const ERR_NOT_FOUND = 3;

    protected MeowBase $meow;

    /** @var array<string, mixed> */
    protected array $data = [];
    protected string $directory = '';
    protected string $template = '';
    protected string $layout = '';

    public function __construct(MeowBase $meow, ?string $directory = null) {
        $this->denyWrite = array_merge($this->denyWrite, ['meow', 'directory']);
        $this->meow = $meow;
        $this->exceptionClass = InvalidArgumentException::class;
        $this->useException = true;
        if ($directory === null) {
            $directory = defined('MEOWBASE_APP_PATH') ? MEOWBASE_APP_PATH . '/view' : '';
        }
        $this->directory = $directory;
    }

    /**
     * Keep data for later renders. An array replaces keys; a string sets one key.
     *
     * @param string|array<string, mixed> $key
     */
    public function assign(string|array $key, mixed $value = null): void {
        if (is_array($key)) {
            $this->data = array_merge($this->data, $key);
            return;
        }
        $this->data[$key] = $value;
    }

    public function e(mixed $value): string {
        return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /**
     * Render a template
     * @param array<string, mixed> $data
     */
    public function render(array $data = [], ?string $template = null): ?string {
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

    /**
     * @param array<string, mixed> $vars
     */
    private function capture(string $file, array $vars): string {
        $include = function (string $file, array $vars): void {
            extract($vars, EXTR_SKIP);
            include $file;
        };
        $include = $include->bindTo($this, $this);
        ob_start();
        $include($file, $vars);
        return (string) ob_get_clean();
    }

    private function resolve(string $name): string {
        $name = str_replace('\\', '/', trim($name));
        if ($name === '' || str_contains($name, "\0") || str_contains($name, '..') || str_starts_with($name, '/')) {
            $this->lastError = 'View template name is not valid.';
            $this->throwException($this->lastError, self::ERR_TEMPLATE);
            throw new RuntimeException($this->lastError, self::ERR_TEMPLATE);
        }
        if (!str_ends_with(strtolower($name), '.php')) {
            $name .= '.php';
        }
        if ($this->directory === '' || !is_dir($this->directory)) {
            $this->lastError = 'View directory is missing.';
            $this->throwException($this->lastError, self::ERR_DIRECTORY);
            throw new RuntimeException($this->lastError, self::ERR_DIRECTORY);
        }
        $path = $this->directory . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $name);
        $real = realpath($path);
        if ($real === false || !is_file($real)) {
            $this->lastError = 'View template was not found.';
            $this->throwException($this->lastError, self::ERR_NOT_FOUND);
            throw new RuntimeException($this->lastError, self::ERR_NOT_FOUND);
        }
        return $real;
    }
}
