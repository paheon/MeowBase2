<?php
/**
 * View.php - PHP template renderer
 *
 * assign() stores values. render() includes a .php file from the view directory
 * and returns the captured HTML. e() escapes text. A template may call
 * layout() to wrap itself and partial() to include another template. A name
 * that is empty, absolute, or contains ".." fails. A missing file fails.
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

    /**
     * Binds MeowBase and the template directory, defaulting to MEOWBASE_APP_PATH/view when defined.
     * Enables exceptions and uses InvalidArgumentException for ErrorCtrl. Directory is write-protected.
     *
     * @param MeowBase $meow Framework hub used for events.
     * @param string|null $directory Absolute or relative view directory; null uses the app view path.
     */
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

    /**
     * Escapes $value for HTML output using htmlspecialchars with quotes and UTF-8.
     *
     * @param mixed $value Value cast to string before escaping.
     * @return string Escaped text safe to print in a template.
     */
    public function e(mixed $value): string {
        return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /**
     * Render a template
     * @param array<string, mixed> $data
     */
    public function render(array $data = [], ?string $template = null): ?string {
        $this->meow->triggerEvent('onViewRenderBegin', $this);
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
        $this->meow->triggerEvent('onViewRenderEnd', $this);
        return $body;
    }

    /**
     * Sets the layout template that render() wraps around the next body.
     * The layout receives that body as $content.
     *
     * @param string $name Layout template name under the view directory.
     */
    public function layout(string $name): void {
        $this->layout = $name;
    }

    /**
     * Renders another template and returns its HTML for inclusion in the current template.
     *
     * @param string $name Partial template name.
     * @param array<string, mixed> $data Values merged over the view data for this partial.
     * @return string Captured partial HTML.
     */
    public function partial(string $name, array $data = []): string {
        return $this->capture($this->resolve($name), array_merge($this->data, $data));
    }

    /**
     * Includes a PHP template with $vars extracted into local scope and returns the captured output.
     * The include runs bound to this View so templates can call $this->e() and read view properties.
     *
     * @param array<string, mixed> $vars
     */
    private function capture(string $file, array $vars): string {
        /**
         * Extracts $vars into local scope and includes the template file. Bound to this View before it runs.
         *
         * @param string $file Canonical template path.
         * @param array<string, mixed> $vars Template variables.
         */
        $include = function (string $file, array $vars): void {
            extract($vars, EXTR_SKIP);
            include $file;
        };
        $include = $include->bindTo($this, $this);
        ob_start();
        $include($file, $vars);
        return (string) ob_get_clean();
    }

    /**
     * Turns a template name into a real filesystem path under the view directory.
     * Rejects empty names, NUL bytes, "..", and absolute paths. Appends .php when missing.
     * Throws RuntimeException when the name is invalid, the directory is missing, or the file is not found.
     *
     * @param string $name Template name relative to the view directory.
     * @return string Canonical path of an existing template file.
     */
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
