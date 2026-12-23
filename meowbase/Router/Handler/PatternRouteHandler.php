<?php
/**
 * PatternRouteHandler.php - {name} and {name:regex} path patterns
 *
 * Compiles hookPath once. {id} → [^/]+, {id:\d+} uses the custom regex,
 * {file:.*} may span slashes. Named captures only.
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2\Router\Handler
 */
namespace Paheon\MeowBase2\Router\Handler;

use Paheon\MeowBase2\MeowBase;
use Paheon\MeowBase2\Router\MiddlewareInterface;
use Paheon\MeowBase2\Router\RouteHandler;
use Paheon\MeowBase2\Router\RouteHandlerInterface;

class PatternRouteHandler extends RouteHandler {

    public const ERR_INVALID_PATTERN = 1;

    protected string $compiled = '';

    /**
     * Builds a RouteHandler and compiles hookPath into a named-capture regular expression.
     * Invalid patterns fail during construction. compiled is write-protected.
     *
     * @param MeowBase $meow Framework hub.
     * @param string $hookPath Pattern such as /user/{id} or /file/{name:.*}.
     * @param RouteHandlerInterface|MiddlewareInterface|array|null $link Next hops after a match.
     * @param string|array $methods '*' or HTTP method names.
     */
    public function __construct(
        MeowBase $meow,
        string $hookPath,
        RouteHandlerInterface|MiddlewareInterface|array|null $link = null,
        string|array $methods = '*'
    ) {
        parent::__construct($meow, $hookPath, $link, $methods);
        $this->denyWrite = array_merge($this->denyWrite, ['compiled']);
        $this->compiled = $this->compile($this->hookPath);
    }

    /**
     * Matches $path against the compiled pattern and returns named captures as strings.
     *
     * @param string $path Normalized path to test.
     * @return array<string, string>|null Named parameters, or null when the pattern does not match.
     */
    public function match(string $path): ?array {
        $m = [];
        if (preg_match($this->compiled, $path, $m) !== 1) {
            return null;
        }
        $params = [];
        foreach ($m as $k => $v) {
            if (is_string($k)) {
                $params[$k] = (string) $v;
            }
        }
        return $params;
    }

    /**
     * Compiles a hook path with {name} and {name:regex} tokens into an anchored PCRE pattern.
     * Bare {name} becomes [^/]+. Duplicate or invalid names, empty regex bodies, stray braces, and invalid PCRE call failPattern().
     *
     * @param string $hookPath Pattern path to compile.
     * @return string Anchored regular expression with # delimiters.
     */
    private function compile(string $hookPath): string {
        $regex = '';
        $names = [];
        $offset = 0;
        $len = strlen($hookPath);
        while ($offset < $len) {
            $pos = strpos($hookPath, '{', $offset);
            if ($pos === false) {
                $literal = substr($hookPath, $offset);
                $this->assertNoBrace($literal);
                $regex .= preg_quote($literal, '#');
                break;
            }
            $literal = substr($hookPath, $offset, $pos - $offset);
            $this->assertNoBrace($literal);
            $regex .= preg_quote($literal, '#');
            $end = strpos($hookPath, '}', $pos);
            if ($end === false) {
                $this->failPattern($hookPath);
            }
            $token = substr($hookPath, $pos + 1, $end - $pos - 1);
            $colon = strpos($token, ':');
            if ($colon === false) {
                $name = $token;
                $body = '[^/]+';
            } else {
                $name = substr($token, 0, $colon);
                $body = substr($token, $colon + 1);
                if ($body === '') {
                    $this->failPattern($hookPath);
                }
            }
            if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $name) !== 1) {
                $this->failPattern($hookPath);
            }
            if (isset($names[$name])) {
                $this->failPattern($hookPath);
            }
            $names[$name] = true;
            $regex .= '(?P<' . $name . '>' . $body . ')';
            $offset = $end + 1;
        }
        $compiled = '#^' . $regex . '$#';
        $probe = @preg_match($compiled, '');
        if ($probe === false) {
            $this->failPattern($hookPath);
        }
        return $compiled;
    }

    /**
     * Fails the pattern when a literal segment still contains { or }.
     *
     * @param string $literal Path text outside a {token}.
     */
    private function assertNoBrace(string $literal): void {
        if (str_contains($literal, '{') || str_contains($literal, '}')) {
            $this->failPattern($this->hookPath);
        }
    }

    /**
     * Records an invalid-pattern error and throws through ErrorCtrl using RuntimeException.
     *
     * @param string $hookPath Pattern that failed to compile.
     */
    private function failPattern(string $hookPath): void {
        $this->lastError = 'PatternRouteHandler: invalid pattern: ' . $hookPath;
        $this->exceptionClass = \RuntimeException::class;
        $this->throwException($this->lastError, self::ERR_INVALID_PATTERN);
    }
}
