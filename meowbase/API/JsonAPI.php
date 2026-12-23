<?php
/**
 * JsonAPI.php - cURL client and JSON HTTP helper
 *
 * Thin wrapper around PHP cURL for calling HTTP JSON APIs and for serving JSON
 * when MeowBase2 is the provider. Builds URL, method, headers, timeouts, and SSL
 * options; splits raw body from response headers. response() sets
 * Content-Type: application/json. Optional getUserApiKey() / compareApiKey() match
 * incoming keys without a separate auth stack. Uses ErrorCtrl and PropertyCtrl.
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2\API
 */
namespace Paheon\MeowBase2\API;
use Paheon\MeowBase2\Tools\Url;
use Paheon\MeowBase2\SysLog\SysLog;
use Paheon\MeowBase2\Trait\ErrorCtrl;
use Paheon\MeowBase2\Trait\PropertyCtrl;

class JsonAPI {

    use ErrorCtrl;
    use PropertyCtrl;


    public const ERR_CURL = 1;

    // Method List //
    const METHOD_GET = "GET";
    const METHOD_POST = "POST";
    const METHOD_PUT = "PUT";
    const METHOD_DELETE = "DELETE";
    const METHOD_PATCH = "PATCH";
    const METHOD_OPTIONS = "OPTIONS";
    const METHOD_HEAD = "HEAD";
    const METHOD_CONNECT = "CONNECT";
    const METHOD_TRACE = "TRACE";
    const METHOD_MERGE = "MERGE";

    const DEFAULT_API_KEY_HEADER = 'x-api-key';

    const TYPE_JSON = "application/json";
    const TYPE_XML = "application/xml";
    const TYPE_HTML = "text/html";
    const TYPE_TEXT = "text/plain";
    const TYPE_CSV = "text/csv";
    const TYPE_PDF = "application/pdf";
    const TYPE_DOC = "application/msword";
    const TYPE_DOCX = "application/vnd.openxmlformats-officedocument.wordprocessingml.document";
    const TYPE_XLS = "application/vnd.ms-excel";
    const TYPE_XLSX = "application/vnd.openxmlformats-officedocument.spreadsheetml.sheet";
    const TYPE_PPT = "application/vnd.ms-powerpoint";
    const TYPE_PPTX = "application/vnd.openxmlformats-officedocument.presentationml.presentation";
    const TYPE_ZIP = "application/zip";
    const TYPE_RAR = "application/x-rar-compressed";
    const TYPE_7Z = "application/x-7z-compressed";
    const TYPE_TAR = "application/x-tar";
    const TYPE_GZ = "application/gzip";
    const TYPE_BZ2 = "application/x-bzip2";
    const TYPE_TGZ = "application/x-compressed";
    const TYPE_XZ = "application/x-xz";
    const TYPE_TSV = "text/tab-separated-values";
    const TYPE_RSS = "application/rss+xml";
    const TYPE_ATOM = "application/atom+xml";
    const TYPE_ATOM_FEED = "application/atom+xml;type=feed";
    const TYPE_ATOM_ENTRY = "application/atom+xml;type=entry";
    const TYPE_FORM_URLENCODED = "application/x-www-form-urlencoded";
    const TYPE_FORM_MULTIPART = "multipart/form-data";
    const TYPE_FORM_DATA = "application/x-www-form-urlencoded";
    
    protected   SysLog    $log;

    protected   string    $apiHost;
    protected   ?Url      $apiURL = null;
    protected   ?string   $apiKey = null;
    protected   string    $apiKeyHeader = '';
    protected   ?string   $userAgent = null;
    protected   int       $timeout;
    protected   int       $maxRetry;
    protected   string    $encoding;
    protected   bool      $followLocation;
    protected   int       $httpVersion;
    protected   bool      $sslVerifyPeer;
    protected   bool      $sslVerifyHost;

    /**
     * Stores the logger and base URL, then applies timeout, retry, encoding, SSL, and API-key settings from $config.
     * The API key, when present, is stored as a SHA-256 hash. Defaults: timeout 30s, maxRetry 10, follow redirects,
     * SSL peer/host verification off, and x-api-key as the key header.
     *
     * @param Url $url Base URL helper for later request() calls.
     * @param SysLog $log Logger used when cURL fails.
     * @param array<string, mixed> $config Optional host, key, timeout, and transport settings.
     */
    public function __construct(Url $url, SysLog $log, array $config = []) {
        $this->log = $log;
        $this->apiURL = $url;

        $this->denyWrite = array_merge($this->denyWrite, ['apiURL']);
        
        $this->setApiHost($config['apiHost'] ?? '');
        $this->setApiKey($config['apiKey'] ?? null);
        $this->userAgent = $config['userAgent'] ?? null;
        $this->timeout = intval($config['timeout'] ?? 30);
        $this->maxRetry = intval($config['maxRetry'] ?? 10);
        $this->encoding = $config['encoding'] ?? '';
        $this->followLocation = boolval($config['followLocation'] ?? true);
        $defaultHttpVersion = defined('\\CURL_HTTP_VERSION_1_1') ? \CURL_HTTP_VERSION_1_1 : 2;
        $this->httpVersion = (int) ($config['httpVersion'] ?? $defaultHttpVersion);
        $this->sslVerifyPeer = boolval($config['sslVerifyPeer'] ?? false);
        $this->sslVerifyHost = boolval($config['sslVerifyHost'] ?? false);
        $this->apiKeyHeader = $config['apiKeyHeader'] ?? self::DEFAULT_API_KEY_HEADER;
    }

    // Set API host //
    /**
     * Sets the API host and rebuilds the Url helper from that host string.
     *
     * @param string $apiHost Base host or URL used for later requests.
     */
    public function setApiHost(string $apiHost): void {
        $this->apiHost = $apiHost;
        $this->apiURL = new Url($this->apiHost, true);
    }

    // Simple setter for API key operations (e.g. encryption, etc.)//
    /**
     * Stores the API key as a SHA-256 hash, or null to clear it.
     * If the key header name is empty, resets it to x-api-key.
     *
     * @param string|null $apiKey Raw key to hash, or null to clear the stored key.
     */
    public function setApiKey(?string $apiKey): void {
        if (!is_null($apiKey)) {
            $apiKey = hash('sha256', $apiKey);
        }
        $this->apiKey = $apiKey;
        if (!$this->apiKeyHeader) {
            $this->apiKeyHeader = self::DEFAULT_API_KEY_HEADER;
        }
    }

    // Compare API key with user's API key //
    /**
     * Compares the stored SHA-256 hash with the raw value from the incoming request header.
     * Returns false when the header is missing. The header value is not hashed before the comparison.
     *
     * @return bool True when a header key is present and equals the stored hash.
     */
    public function compareApiKey(): bool {
        $apiKey = $this->getUserApiKey();
        return ($apiKey) ? $this->apiKey === $apiKey : false;
    }

    // Get user's API key from headers //
    /**
     * Reads the configured API-key header from getallheaders() and returns its value.
     *
     * @return string|null Header value, or null when the header is absent.
     */
    public function getUserApiKey(): ?string {
        $headerList = getallheaders();
        return $headerList[$this->apiKeyHeader] ?? null;
    }

    // Convert header to array //
    /**
     * Splits a raw HTTP header block into lines, and optionally parses those lines into a map.
     * When $decode is true, "Name: value" lines become keys, the status line becomes http-protocol /
     * http-respond-code / http-respond-message, and other lines are kept under numeric indexes.
     * When $decode is false, returns the exploded lines unchanged.
     *
     * @param string $header Raw header text, typically from a cURL response.
     * @param bool $decode True to parse into an associative array.
     * @return array Parsed map, or the raw line list when $decode is false.
     */
    public static function headerToArray(string $header, bool $decode = true): array {
        $lines = explode("\n", $header);
        if ($decode) {
            $result = [];
            foreach ($lines as $lineNum => $line) {
                if (empty(trim($line))) continue;
                if (strpos($line, ': ') !== false) {
                    $parts = explode(': ', $line);
                    $result[$parts[0]] = $parts[1];
                } else {
                    $parts = explode(' ', $line);
                    if (count($parts) >= 1 && substr($parts[0], 0, 4) == 'HTTP') {
                        $result['http-protocol'] = $parts[0] ?? "";
                        $result['http-respond-code'] = $parts[1] ?? "";
                        $result['http-respond-message'] = implode(' ', array_slice($parts, 2));
                    } else {
                        $result[$lineNum] = $line;
                    }
                }
            }
            return $result;
        }
        return $lines;
    }

    // Send API Response //
    /**
     * Sends HTTP headers, echoes $data (JSON-encoding arrays), and by default ends the script with die(0).
     * A string header is sent as-is; an array of header lines is sent one by one. Passing a falsy $header skips headers.
     *
     * @param string|array $data Body to echo; arrays are json_encode()'d.
     * @param string|array $header Header line or list of header lines.
     * @param bool $die True to terminate the request after echoing.
     */
    public function response(string|array $data = [], string|array $header = 'Content-Type: application/json', bool $die = true): void {
        if ($header) {
            if (is_array($header)) {
                foreach ($header as $value) {
                    header($value);
                }    
            } else {
                header($header);
            }
        }
        if (is_array($data)) {
            $data = json_encode($data);
        }
        echo $data;
        if ($die) die(0);
    }
    // Get Page Content by URL //
    /**
     * Performs a cURL HTTP request against the configured API host and returns the raw header and body.
     * GET and HEAD append query parameters to the URL; other methods send them as the POST body.
     * Adds the stored API-key header when a key is set. On cURL failure, logs the error, records lastError,
     * may throw via ErrorCtrl, and returns null.
     *
     * @param string $path Path appended to the base URL.
     * @param string $method HTTP method.
     * @param string|array $params Query or body fields.
     * @param string|array $headers Extra request headers.
     * @param bool $useRawParams True to send $params without http_build_query.
     * @return array{header: string, body: string}|null Raw response parts, or null on cURL error.
     */
    public function request(string $path = '', 
                            string $method = self::METHOD_GET, 
                            string|array $params = "", 
                            string|array $headers = [], 
                            bool $useRawParams = false): ?array {
        // Get API configuration //
        $url = $this->apiURL->genUrl($path);
        if (is_array($params) && !$useRawParams) {
            $fieldList = http_build_query($params);
        } else {
            $fieldList = $params;
        }
        $postField = false;
        if ($method == self::METHOD_GET || $method == self::METHOD_HEAD) {
            $url = $url . "?" . $fieldList;
        } else {
            $postField = true;
        }
        $curlOptList = [
            CURLOPT_URL            => $url,
            CURLOPT_RETURNTRANSFER => true,             // Return the response as a string
            CURLOPT_HEADER         => true,             // Get header information
            CURLOPT_ENCODING       => $this->encoding,
            CURLOPT_MAXREDIRS      => $this->maxRetry,
            CURLOPT_TIMEOUT        => $this->timeout,
            CURLOPT_FOLLOWLOCATION => $this->followLocation,
            CURLOPT_HTTP_VERSION   => $this->httpVersion,
            CURLOPT_CUSTOMREQUEST  => $method,
            CURLOPT_SSL_VERIFYPEER => $this->sslVerifyPeer,
            CURLOPT_SSL_VERIFYHOST => $this->sslVerifyHost,
        ];
        if ($postField) {
            $curlOptList[CURLOPT_POST] = true;
            $curlOptList[CURLOPT_POSTFIELDS] = $fieldList;
        }

        if ($this->userAgent) {
            $curlOptList[CURLOPT_USERAGENT] = $this->userAgent;
        }
        if ($headers) {
            if (is_array($headers)) {
                $headerList = [];
                foreach ($headers as $key => $value) {
                    $intKey = intval($key);
                    if ($key == $intKey) {
                        $headerList[] = $value;
                    } else {
                        $headerList[] = $key.': '.$value;
                    }
                }
                $headers = $headerList;
            } else {
                $headers = [$headers];
            }

        }
        if ($this->apiKey && $this->apiKeyHeader) {
            $headers[] = $this->apiKeyHeader.': '.$this->apiKey;
        }
        if ($headers) {
            $curlOptList[CURLOPT_HTTPHEADER] = $headers;
        }

        // Initialize curl //
        $ch = curl_init();
        curl_setopt_array($ch, $curlOptList);

        // By default, these are true and should remain so for security:
        $response = curl_exec($ch);
        $curlError = curl_errno($ch);
        $curlMsg   = curl_error($ch);
        $header_size = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        curl_close($ch);

        // Check if curl error occurred //
        if ($curlError) {
            $this->lastError = "Curl Error: $curlMsg($curlError)";
            $this->log->sysLog(__METHOD__." - ".$this->lastError, SysLog::ERROR);
            $this->throwException($this->lastError, self::ERR_CURL);
            return null;
        } 

        // Get response header and body //
        $header = substr($response, 0, $header_size);
        $body = substr($response, $header_size);

        return [ "header" => $header, "body" => $body ];
    }
}   