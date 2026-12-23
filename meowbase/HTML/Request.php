<?php
/**
 * Request.php - Normalize the current HTTP request
 *
 * Builds an $info array from getallheaders() and $_SERVER (scheme, host, method,
 * protocol, URI, query, client IP, etc.). Remote-Ip starts as REMOTE_ADDR.
 * applyTrustedProxies() may replace it when the peer is trusted. getRawBody(),
 * getJson(), getPost(), getFiles(), and input() read the request body.
 * getPath() / getURL() / getQuery() feed Router and application code.
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2\HTML
 */
namespace Paheon\MeowBase2\HTML;

use Paheon\MeowBase2\Trait\PropertyCtrl;
use Paheon\MeowBase2\Tools\Url;


class Request {

    use PropertyCtrl;

    // Data //
    protected	array	$info = [];
    protected   ?string $url = null;
    protected   ?string $urlWithQuery = null;

    protected   ?array  $queryList = null;
    protected   ?string $rawBody = null;
    /** @var array<string, mixed>|null */
    protected   ?array  $jsonBody = null;
    protected   bool    $jsonParsed = false;

    // Constructor //
    /**
     * Builds $info from getallheaders() and $_SERVER, including scheme, host, method, URI, and query.
     * Remote-Ip is REMOTE_ADDR, or 0.0.0.0 when that address is empty. Forwarded headers stay in $info
     * and are applied later by applyTrustedProxies().
     */
    public function __construct() {

        // Load header //
        if (function_exists('getallheaders')) {
            $this->info = getallheaders();
        }

        // Load request //
        $serverPair = [
            'Scheme'            => 'REQUEST_SCHEME',        // http/https/...
            'Host'              => 'HTTP_HOST',             // www.website.com
            'Method'            => 'REQUEST_METHOD',        // GET/POST/...
            'Protocol'          => 'SERVER_PROTOCOL',       // HTTP/1.1
            'Uri'               => 'REQUEST_URI',           // /test/a.php?abc=rst&xyz=123, /test/?abc=rst&xyz=123, /test?abc=rst&xyz=123
            'Query'             => 'QUERY_STRING',          // abc=rst&xyz=123
            'Remote-Ip'         => 'REMOTE_ADDR',           // 123.123.123.123
            'Remote-Port'       => 'REMOTE_PORT',           // 12345
            'User-Agent'        => 'HTTP_USER_AGENT',       // Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/94.0.4606.71 Safari/537.36
            'Server-Ip'	        => 'SERVER_ADDR',           // 123.123.123.123
            'Server-Port'       => 'SERVER_PORT',           // 443
            'Server-Software'   => 'SERVER_SOFTWARE',       // Apache
            'Server-Admin'      => 'SERVER_ADMIN',          // The value given to the SERVER_ADMIN (for Apache) directive in the web server configuration file
            'Document-Root'     => 'DOCUMENT_ROOT',         // /var/www/html
            'Request-Time-Int'  => 'REQUEST_TIME',          // 1234567890.1234
            'Request-Time-Float'=> 'REQUEST_TIME_FLOAT',    // 1234567890
            'Cgi'               => 'CGI_INTERFACE',         
            'User'              => 'REMOTE_USER',           // The authenticated user
            'Redirect-User'     => 'REDIRECT_REMOTE_USER',  // The authenticated user if the request is internally redirected.
            'Auth-User'         => 'PHP_AUTH_USER',         // When doing HTTP authentication this variable is set to the username provided by the user.
            'Auth-Pw'           => 'PHP_AUTH_PW',           // When doing HTTP authentication this variable is set to the password provided by the user.
            'Auth-Type'         => 'AUTH_TYPE',             // The authentication method used.
            'Path'              => 'PATH_INFO',             // TContains any client-provided pathname information trailing the actual script filename but preceding the query string, if available.
            'Accept'            => 'HTTP_ACCEPT',           // The Accept header from the request.
        ];        
        foreach ($serverPair as $varName => $paramName) {
            if (!isset($this->info[$varName])) {
                if ($varName == 'Remote-Ip') {
                    $remote = trim((string) ($_SERVER['REMOTE_ADDR'] ?? ''));
                    $this->info[$varName] = $remote !== '' ? $remote : '0.0.0.0';
                } else {
                    $this->info[$varName] = $_SERVER[$paramName] ?? "";
                }
            }
        }
    }

    /**
     * Resets Remote-Ip to REMOTE_ADDR, then replaces it with a forwarded client IP only when REMOTE_ADDR is in $trusted.
     * Uses the first address from Cloudflare, X-Forwarded-For, Client-IP, or X-Real-IP headers. Mutates $this->info.
     *
     * @param list<string> $trusted
     */
    public function applyTrustedProxies(array $trusted): void {
        $remote = trim((string) ($_SERVER['REMOTE_ADDR'] ?? ''));
        $this->info['Remote-Ip'] = $remote !== '' ? $remote : '0.0.0.0';
        if ($remote === '' || !in_array($remote, $trusted, true)) {
            return;
        }
        $candidates = [
            (string) ($this->info['cf-connecting-ip'] ?? ''),
            (string) ($_SERVER['HTTP_CF_CONNECTING_IP'] ?? ''),
            (string) ($this->info['x-forwarded-for'] ?? ''),
            (string) ($_SERVER['HTTP_X_FORWARDED_FOR'] ?? ''),
            (string) ($_SERVER['HTTP_CLIENT_IP'] ?? ''),
            (string) ($this->info['x-real-ip'] ?? ''),
        ];
        foreach ($candidates as $candidate) {
            $candidate = trim($candidate);
            if ($candidate === '') {
                continue;
            }
            $first = trim(explode(',', $candidate)[0]);
            if ($first !== '') {
                $this->info['Remote-Ip'] = $first;
                return;
            }
        }
    }

    /**
     * Returns the path component of the current request URL.
     * When $withQuery is true, the URL used for parsing still includes the query string, but the return value is the path only.
     *
     * @param bool $withQuery Passed through to getURL(); does not append the query to the returned path.
     * @return string Path, or an empty string when parse_url finds none.
     */
    public function getPath(bool $withQuery = false):string {
        $url = $this->getURL($withQuery);
        $path = parse_url($url, PHP_URL_PATH);
        return ($path) ? $path : "";
    }

    /**
     * Builds and caches the absolute request URL from scheme, host, port, and URI.
     * $withQuery true keeps the query string; false composes the URL without it. Each form is computed once.
     *
     * @param bool $withQuery True to include the query string.
     * @return string Absolute URL.
     */
    public function getURL(bool $withQuery = false):string {
        if ($withQuery) {
            if (is_null($this->urlWithQuery)) {
                $this->urlWithQuery = Url::composeUrl($this->info['Scheme'] ?? "", $this->info['Host'] ?? "", $this->urlPort(), $this->info['Uri'], "");
            }
            return $this->urlWithQuery;
        } else {
            if (is_null($this->url)) {
                $this->url = Url::composeUrl($this->info['Scheme'] ?? "", $this->info['Host'] ?? "", $this->urlPort(), $this->info['Uri'], []);
            }
            return $this->url;
        }
    }

    /**
     * Returns the server port for URL composition, or null when Host already includes a port.
     * A Host value such as 127.0.0.1:8080 must not get SERVER_PORT appended again.
     *
     * @return int|null Port to append, or null to leave Host unchanged.
     */
    private function urlPort(): ?int {
        $host = (string) ($this->info['Host'] ?? '');
        if ($host !== '' && preg_match('/:\d+$/', $host) === 1) {
            return null;
        }
        $port = $this->info['Server-Port'] ?? null;
        return $port !== '' && $port !== null ? (int) $port : null;
    }

    /**
     * Parses QUERY_STRING into an array and caches the result on this request.
     *
     * @return array Query parameters; empty when there is no query string.
     */
    public function getQuery():array {
        if (is_null($this->queryList)) {
            $this->queryList = [];
            $query = $this->info['Query'] ?? "";
            if ($query != "") {
                parse_str($query, $this->queryList);
            }
        }
        return $this->queryList;
    }

    /**
     * Returns the raw request body. php://input is read once and cached.
     * A test or a CLI caller may replace the cache with setRawBody().
     *
     * @return string Raw body, or an empty string when there is no body.
     */
    public function getRawBody(): string {
        if ($this->rawBody === null) {
            $raw = file_get_contents('php://input');
            $this->rawBody = is_string($raw) ? $raw : '';
        }
        return $this->rawBody;
    }

    /**
     * Replaces the cached raw body and clears any parsed JSON.
     * Use this when the body was already read, or when a test supplies one.
     *
     * @param string $body Raw body text.
     */
    public function setRawBody(string $body): void {
        $this->rawBody = $body;
        $this->jsonBody = null;
        $this->jsonParsed = false;
    }

    /**
     * Decodes the raw body as a JSON object or array.
     * Returns null when the body is empty or is not a JSON array or object.
     *
     * @return array<string, mixed>|null Decoded JSON, or null.
     */
    public function getJson(): ?array {
        if (!$this->jsonParsed) {
            $this->jsonParsed = true;
            $decoded = json_decode($this->getRawBody(), true);
            $this->jsonBody = is_array($decoded) ? $decoded : null;
        }
        return $this->jsonBody;
    }

    /**
     * Returns one POST field, or the whole $_POST array when $name is null.
     *
     * @param string|null $name Field name, or null for every field.
     * @param mixed $default Value returned when the named field is absent.
     * @return mixed Field value, the POST array, or $default.
     */
    public function getPost(?string $name = null, mixed $default = null): mixed {
        if ($name === null) {
            return $_POST;
        }
        return $_POST[$name] ?? $default;
    }

    /**
     * Returns the PHP upload map from $_FILES.
     *
     * @return array<string, mixed> Uploaded files keyed by field name.
     */
    public function getFiles(): array {
        return $_FILES;
    }

    /**
     * Returns one input value, searching query, then POST, then JSON body.
     *
     * @param string $name Field name.
     * @param mixed $default Value returned when the name is absent.
     * @return mixed The first matching value, or $default.
     */
    public function input(string $name, mixed $default = null): mixed {
        $query = $this->getQuery();
        if (array_key_exists($name, $query)) {
            return $query[$name];
        }
        if (array_key_exists($name, $_POST)) {
            return $_POST[$name];
        }
        $json = $this->getJson();
        if (is_array($json) && array_key_exists($name, $json)) {
            return $json[$name];
        }
        return $default;
    }

    /**
     * Returns the request $info map as pretty-printed JSON.
     *
     * @return string JSON representation of the collected request fields.
     */
    public function __toString():string {
        return json_encode($this->info, JSON_PRETTY_PRINT);
    }

}