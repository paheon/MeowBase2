<?php
/**
 * LatteView.php - Latte 3.1 template renderer
 *
 * assign() keeps data for later renders. render() runs a .latte template from
 * the view directory through Latte\Engine and returns the HTML. Layouts and
 * includes are Latte tags ({layout}, {include}, {block}). Compiled templates
 * are stored in the cache directory. engine() returns the same Latte\Engine
 * so filters and functions can be added before render().
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2\View
 */
namespace Paheon\MeowBase2\View;

use InvalidArgumentException;
use RuntimeException;
use Throwable;
use Latte\Engine;
use Latte\Loaders\FileLoader;
use Paheon\MeowBase2\MeowBase;
use Paheon\MeowBase2\Trait\ErrorCtrl;
use Paheon\MeowBase2\Trait\PropertyCtrl;

class LatteView implements ViewInterface {

    use PropertyCtrl;
    use ErrorCtrl;

    public const ERR_TEMPLATE = 1;
    public const ERR_DIRECTORY = 2;
    public const ERR_NOT_FOUND = 3;
    public const ERR_RENDER = 4;
    public const ERR_CACHE = 5;

    protected MeowBase $meow;
    protected string $directory = '';
    protected string $cacheDirectory = '';
    protected string $template = '';

    /** @var array<string, mixed> */
    protected array $data = [];

    protected ?Engine $engine = null;

    /**
     * Binds MeowBase, the Latte template directory, and the compiled-template cache directory.
     * Defaults: MEOWBASE_APP_PATH/view, and MEOWBASE_DATA_PATH/tmp/latte or a temp-dir fallback.
     * Enables exceptions. The Latte engine is created later by engine().
     *
     * @param MeowBase $meow Framework hub used for events.
     * @param string|null $directory Template directory; null uses the app view path.
     * @param string|null $cacheDirectory Compiled cache directory; null uses the data tmp path.
     */
    public function __construct(MeowBase $meow, ?string $directory = null, ?string $cacheDirectory = null) {
        $this->denyWrite = array_merge($this->denyWrite, ['meow', 'directory', 'cacheDirectory', 'engine']);
        $this->meow = $meow;
        $this->exceptionClass = InvalidArgumentException::class;
        $this->useException = true;

        if ($directory === null) {
            $directory = defined('MEOWBASE_APP_PATH') ? MEOWBASE_APP_PATH . '/view' : '';
        }
        $this->directory = $directory;

        if ($cacheDirectory === null) {
            $cacheDirectory = defined('MEOWBASE_DATA_PATH')
                ? MEOWBASE_DATA_PATH . '/tmp/latte'
                : sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'meow-latte';
        }
        $this->cacheDirectory = $cacheDirectory;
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
     * Latte engine for this view. The first call creates it and the cache directory.
     */
    public function engine(): Engine {
        if ($this->engine instanceof Engine) {
            return $this->engine;
        }
        if ($this->directory === '' || !is_dir($this->directory)) {
            $this->fail('Latte view directory is missing.', self::ERR_DIRECTORY);
        }
        if (!is_dir($this->cacheDirectory) && !@mkdir($this->cacheDirectory, 0777, true) && !is_dir($this->cacheDirectory)) {
            $this->fail('Latte cache directory cannot be created.', self::ERR_CACHE);
        }
        $engine = new Engine();
        $engine->setLoader(new FileLoader($this->directory));
        $engine->setCacheDirectory($this->cacheDirectory);
        $this->engine = $engine;
        return $engine;
    }

    /**
     * Render a Latte template. A name without .latte gets that extension.
     * No name and no template property returns null.
     *
     * @param array<string, mixed> $data
     */
    public function render(array $data = [], ?string $template = null): ?string {
        $this->meow->triggerEvent('onViewRenderBegin', $this);
        $name = $template ?? ($this->template !== '' ? $this->template : null);
        if ($name === null || $name === '') {
            $this->meow->triggerEvent('onViewRenderEnd', $this);
            return null;
        }
        $file = $this->resolve($name);
        $body = $this->capture($file, array_merge($this->data, $data));
        $this->meow->triggerEvent('onViewRenderEnd', $this);
        return $body;
    }

    /**
     * Renders a resolved Latte template to a string through the shared engine.
     * On any Throwable, calls fail() with ERR_RENDER and does not return.
     *
     * @param array<string, mixed> $data
     */
    private function capture(string $file, array $data): string {
        $engine = $this->engine();
        try {
            return $engine->renderToString($file, $data);
        } catch (Throwable $e) {
            $this->fail($e->getMessage(), self::ERR_RENDER, $e);
        }
    }

    /**
     * Validates a Latte template name and confirms the file exists under the view directory.
     * Rejects empty names, NUL, "..", absolute paths, Windows drives, and phar: prefixes.
     * Appends .latte when missing. Returns the relative name Latte's FileLoader expects, not a realpath.
     * Calls fail() when the name is invalid, the directory is missing, the file is missing, or the path escapes the view root.
     *
     * @param string $name Template name relative to the view directory.
     * @return string Validated relative template name, with .latte suffix.
     */
    private function resolve(string $name): string {
        $name = str_replace('\\', '/', trim($name));
        if (
            $name === ''
            || str_contains($name, "\0")
            || str_contains($name, '..')
            || str_starts_with($name, '/')
            || preg_match('#^[a-zA-Z]:|phar:#i', $name) === 1
        ) {
            $this->fail('Latte template name is not valid.', self::ERR_TEMPLATE);
        }
        if (!str_ends_with(strtolower($name), '.latte')) {
            $name .= '.latte';
        }
        if ($this->directory === '' || !is_dir($this->directory)) {
            $this->fail('Latte view directory is missing.', self::ERR_DIRECTORY);
        }
        $root = realpath($this->directory);
        $path = realpath($this->directory . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $name));
        if ($root === false || $path === false || !is_file($path)) {
            $this->fail('Latte template was not found.', self::ERR_NOT_FOUND);
        }
        $prefix = rtrim(str_replace('\\', '/', $root), '/');
        $actual = str_replace('\\', '/', $path);
        if (PHP_OS_FAMILY === 'Windows') {
            $prefix = strtolower($prefix);
            $actual = strtolower($actual);
        }
        if ($actual !== $prefix && !str_starts_with($actual, $prefix . '/')) {
            $this->fail('Latte template name is not valid.', self::ERR_TEMPLATE);
        }
        return $name;
    }

    /**
     * Records the error through ErrorCtrl, then throws RuntimeException. Never returns.
     *
     * @param string $message Error text.
     * @param int $code One of the ERR_* constants.
     * @param Throwable|null $previous Optional previous exception, used for render failures.
     */
    private function fail(string $message, int $code, ?Throwable $previous = null): never {
        $this->throwException($message, $code, $previous);
        throw new RuntimeException($message, $code, $previous);
    }
}
