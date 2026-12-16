<?php
/**
 * Request.php - Normalize the current HTTP request
 *
 * Builds an $info array from getallheaders() and $_SERVER (scheme, host, method,
 * protocol, URI, query, client IP, etc.). getPath() / getURL() / getQuery() feed
 * Router and application code. Created by MeowBase when webAccess is on. Uses
 * PropertyCtrl for controlled property access.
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

    // Constructor //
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
                    // Get IP from proxy and cloudflare //
                    $ipList = [
                        $this->info["cf-connecting-ip"] ?? "",
                        $_SERVER["HTTP_CF_CONNECTING_IP"] ?? "",
                        $this->info["x-forwarded-for"] ?? "",
                        $_SERVER["HTTP_X_FORWARDED_FOR"] ?? "",
                        $_SERVER['HTTP_CLIENT_IP'] ?? "",
                        $_SERVER['REMOTE_ADDR'] ?? "",
                        $this->info["x-real-ip"] ?? "",
                    ];
                    $ip = "";
                    foreach($ipList as $ipAddr) {
                        if (trim($ipAddr) == "") continue;
                        $ip = $ipAddr;
                        break;
                    }
                    $proxyList = explode(",", $ip);
                    $this->info[$varName] = trim(reset($proxyList));	
                } else {    
                    $this->info[$varName] = $_SERVER[$paramName] ?? "";
                }
            }
        }
    }

    /** @param list<string> $trusted */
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

    public function getPath(bool $withQuery = false):string {
        $url = $this->getURL($withQuery);
        $path = parse_url($url, PHP_URL_PATH);
        return ($path) ? $path : "";
    }

    public function getURL(bool $withQuery = false):string {
        if ($withQuery) {
            if (is_null($this->urlWithQuery)) {
                $port = $this->info['Server-Port'] ?? null;
                $this->urlWithQuery = Url::composeUrl($this->info['Scheme'] ?? "", $this->info['Host'] ?? "", $port !== '' && $port !== null ? (int)$port : null, $this->info['Uri'], "");
            }
            return $this->urlWithQuery;
        } else {
            if (is_null($this->url)) {
                $port = $this->info['Server-Port'] ?? null;
                $this->url = Url::composeUrl($this->info['Scheme'] ?? "", $this->info['Host'] ?? "", $port !== '' && $port !== null ? (int)$port : null, $this->info['Uri'], []);
            }
            return $this->url;
        }
    }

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

    public function __toString():string {
        return json_encode($this->info, JSON_PRETTY_PRINT);
    }

}