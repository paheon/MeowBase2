<?php
/**
 * Response.php - Prepare and send the HTTP response
 *
 * Sets status, headers, and body for HTML, JSON, file download, or redirect,
 * then send() delivers them. setContentType() picks the MIME type from
 * outputType. The $contentType constructor argument is not used. Created by
 * MeowBase in web mode.
 * MeowBase::webRun() calls send() after the controller action. Uses PropertyCtrl
 * and ErrorCtrl.
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2\HTML
 */
namespace Paheon\MeowBase2\HTML;

use Psr\Log\LogLevel;
use Paheon\MeowBase2\MeowBase;
use Paheon\MeowBase2\SysLog\SysLog;
use Paheon\MeowBase2\Trait\PropertyCtrl;
use Paheon\MeowBase2\Trait\ErrorCtrl;

class Response {

    use PropertyCtrl;
    use ErrorCtrl;


    public const ERR_OUTPUT = 1;
    public const ERR_MIME = 2;
    public const ERR_FILE_NOT_FOUND = 3;

    // Response Type //
    public      const   TYPE_HTML = 'html';
    public      const   TYPE_JSON = 'json';
    public      const   TYPE_JSON_ENCODE = 'json/encoded';
    public      const   TYPE_REDIRECT = 'redirect';
    public      const   TYPE_FILE = 'file';
    public      const   TYPE_RAW = 'raw';

    // Status Code //
    public      const   STATUS_NOT_DEFINED = 0;

    // Cache Control //
    public      const   CACHE_MAX_AGE = 31536000;

    // Objects //
    protected   MeowBase $meow;

    // Response Contents //
    protected   string  $outputType;
    protected   array   $header;
    protected   mixed   $content = null;
    protected   ?string $fileName = null;
    protected   bool    $forceDownload = false;
    protected   bool    $readFromFile = false;
    protected   ?string $contentType = null;
    protected   ?string  $charset;
    protected   int     $statusCode = 200;
    protected   ?string $statusCodeMessage = null;
    protected   bool    $sendOut = false;

    // Send Out Content //
    /**
     * Stores MeowBase, output type, and charset, then copies default HTML headers from config.
     * Sets Content-Type from $outputType. The $contentType argument is accepted but not used.
     *
     * @param MeowBase $meow Framework hub used for config, logging, and events.
     * @param string $outputType One of the TYPE_* constants; defaults to HTML.
     * @param string|null $contentType Unused.
     * @param string|null $charset Character set appended to Content-Type when filters run.
     */
    public function __construct(MeowBase $meow, string $outputType = self::TYPE_HTML, ?string $contentType = null, ?string $charset = 'utf-8') {
        $this->denyWrite = array_merge($this->denyWrite, [ 'meow' ]);
        $this->meow = $meow;
        $this->outputType = $outputType;
        $this->charset = $charset;

        // Default headers //
        $defHeaders = $this->meow->config->data['MeowBase']['htmlHeaders']['default'];
        $this->header = (is_array($defHeaders) && $defHeaders) ? $defHeaders : [];

        // setContentType() writes the property. It returns void, so do not assign the call.
        $this->setContentType($outputType);
    }

    /**
     * Maps an output-type constant to a MIME type and stores it on $this->contentType.
     * JSON types become application/json, HTML and redirect become text/html, file becomes
     * application/octet-stream, and raw or unknown types store null.
     *
     * @param string $contentType Output type constant, not a raw MIME string.
     */
    public function setContentType(string $contentType): void {
        $this->contentType = match ($contentType) {
            self::TYPE_JSON => 'application/json',
            self::TYPE_JSON_ENCODE => 'application/json',
            self::TYPE_HTML => 'text/html',
            self::TYPE_FILE => 'application/octet-stream',
            self::TYPE_REDIRECT => 'text/html',
            self::TYPE_RAW => null,
            default => null,
        };
    }

    /**
     * Merges configured raw-response headers in front of the current header list.
     * Does not set Content-Type. Always returns true.
     *
     * @return bool True after headers are prepared.
     */
    protected function filterRaw(): bool {
        $extraHeader = $this->meow->config->data['MeowBase']['htmlHeaders'][self::TYPE_RAW] ?? [];
        if ($extraHeader && is_array($extraHeader)) {
            $this->header = array_merge($extraHeader, $this->header);
        }
        return true;
    }

    /**
     * Prepares HTML headers: optional charset override, configured HTML extra headers, then Content-Type.
     * Always returns true.
     *
     * @param string|null $charset When set, replaces the stored charset.
     * @return bool True after headers are prepared.
     */
    protected function filterHTML(?string $charset = null): bool {
        if ($charset) {
            $this->charset = $charset;
        }
        $extraHeader = $this->meow->config->data['MeowBase']['htmlHeaders'][self::TYPE_HTML] ?? [];
        if (is_array($extraHeader) && $extraHeader) {
            $this->header = array_merge($extraHeader, $this->header);
        }
        $this->header['Content-Type'] = $this->contentType . (($this->charset) ? "; charset=".$this->charset : "");
        return true;
    }

    /**
     * Prepares JSON headers and, when $encode is true, replaces $content with json_encode($content).
     * Always returns true.
     *
     * @param bool $encode True to JSON-encode the body.
     * @param string|null $charset When set, replaces the stored charset.
     * @return bool True after headers and optional encoding.
     */
    protected function filterJSON(bool $encode = false, ?string $charset = null): bool {
        if ($charset) {
            $this->charset = $charset;
        }
        $extraHeader = $this->meow->config->data['MeowBase']['htmlHeaders'][self::TYPE_JSON] ?? [];
        if (is_array($extraHeader) && $extraHeader) {
            $this->header = array_merge($extraHeader, $this->header);
        }
        $this->header['Content-Type'] = $this->contentType . (($this->charset) ? "; charset=".$this->charset : "");
        if ($encode) {
            $this->content = json_encode($this->content);
        }    
        return true;
    }

    /**
     * Prepares file-download headers from $fileName, including MIME type, length, and optional attachment disposition.
     * Paths that start with / are prefixed with .; other paths are prefixed with ./. When $readFromFile is false, the file must exist on disk.
     * Missing name, missing file, or missing MIME type sets lastError, logs, may throw, and returns false.
     * The $download argument is unused; forceDownload on the object controls attachment headers.
     *
     * @param bool $download Unused.
     * @return bool True when file headers were prepared; false on error.
     */
    protected function filterFile(bool $download = false): bool {

        $this->lastError = "";
        // A file response needs a path. An empty name stops before the disk check.
        if (!$this->fileName) {
            $this->lastError = "Missing file name";
            $this->meow->log->sysLog(__METHOD__." - ".$this->lastError, SysLog::ERROR);
            $this->throwException($this->lastError, self::ERR_OUTPUT);
            return false;
        }

        // Set file //
        $file = $this->fileName;
        if (substr($file, 0, 1) == "/") {
            $file = "." . $file;
        } else {
            $file = "./" . $file;   
        }
        $baseFile = addcslashes(basename($file), '"\\');
        $quotedFile = sprintf('"%s"', $baseFile);
        if (!$this->readFromFile) {
            if (!file_exists($file)) {
                $this->lastError = "File '$file' not found";
                $this->meow->log->sysLog(__METHOD__." - ".$this->lastError, LogLevel::ERROR);
                $this->throwException($this->lastError, self::ERR_FILE_NOT_FOUND);
                return false;
            }
            $size = filesize($file);
            $this->contentType = mime_content_type($file);
        } else {
            $size = strlen($file);
        }

        // Check mime type //
        if (!$this->contentType) {
            $this->lastError = "Missing mime type";
            $this->meow->log->sysLog(__METHOD__." - ".$this->lastError, LogLevel::ERROR);
            $this->throwException($this->lastError, self::ERR_MIME);
            return false;
        }

        // check download method //
        if ($this->forceDownload) {
            $header = [ 
                "Content-Description"   => "File Transfer",
                "Content-Type"          => "application/octet-stream",
                "Content-Disposition"   => "attachment; filename=$quotedFile; filename*=UTF-8''" . urlencode($baseFile),
            ];
        } else {
            $header = [
                'Content-Type' => $this->contentType .'; name=' . $quotedFile . (($this->charset) ? "; charset=".$this->charset : ""),
            ];   
        }
        $header['Content-Transfer-Encoding'] = "binary";
        $header['Content-Length'] = $size;

        $extraHeader = $this->meow->config->data['MeowBase']['htmlHeaders'][self::TYPE_FILE] ?? [];
        if (is_array($extraHeader) && $extraHeader) {
            $this->header = array_merge($extraHeader, $header, $this->header);
        }
        return true;
    }

    /**
     * Clears or starts the output buffer and replaces headers with a Location pointing at $content.
     * Null content becomes an empty string. Always returns true.
     *
     * @return bool True after the redirect headers are set.
     */
    protected function filterRedirect(): bool {
        // Force to enable output buffer //
        if (ob_get_level() > 0) {
            ob_clean(); // Clean output buffer //
        } else {
            ob_start();
        }
        $this->header = ["Location" => $this->content ];
        $this->content = $this->content ?? "";
        return true;
    }

    // Send Out Content //
    /**
     * Prepares headers and body for the current output type, writes them to the client, and marks the response as sent.
     * Optional arguments merge extra headers, replace content, and set the status. Fires onResponseSendBegin,
     * onResponseSendAfterPrepare, and onResponseSendEnd. Redirects omit the body. Unknown types or filter failure
     * log, may throw, and return false. Successful send flushes the output buffer and returns true.
     *
     * @param array $header Extra headers merged onto the current list.
     * @param mixed $content When not null, replaces the stored body.
     * @param int $statusCode HTTP status; STATUS_NOT_DEFINED leaves the current code.
     * @param string|null $statusCodeMessage Optional reason phrase used in a custom status line.
     * @return bool True when the response was sent; false when preparation failed.
     */
    public function send(array $header = [], mixed $content = null, int $statusCode = self::STATUS_NOT_DEFINED, ?string $statusCodeMessage = null) {
        $lastError = "";

        // Trigger Send Begin Event //
        $this->meow->triggerEvent("onResponseSendBegin", $this->meow, [ 'response' => $this ]);

        // Prepare content and header //
        if ($header) {
            $this->header = array_merge($this->header, $header);
        }

        // Set status code //
        if ($statusCode != self::STATUS_NOT_DEFINED) {
            $this->statusCode = $statusCode;
            if (!is_null($statusCodeMessage)) {
                $this->statusCodeMessage = $statusCodeMessage;
            }
        }

        // Set content //
        if (!is_null($content)) {
            $this->content = $content;
        }

        // Content type follows the current output type, including changes made after construction.
        $this->setContentType($this->outputType);

        // Content Filter //
        $prepare = match ($this->outputType) {
            self::TYPE_HTML => $this->filterHTML(),
            self::TYPE_REDIRECT => $this->filterRedirect(),
            self::TYPE_JSON => $this->filterJSON(false),
            self::TYPE_JSON_ENCODE => $this->filterJSON(true),
            self::TYPE_FILE => $this->filterFile(),
            self::TYPE_RAW => $this->filterRaw(),
            default => null,
        };

        // Error handling //
        if (is_null($prepare)) {
            $lastError = "Response type $this->type is not supported";
            $this->meow->log->sysLog(__METHOD__." - ".$lastError, LogLevel::ERROR);
            $this->throwException($lastError, self::ERR_OUTPUT);
            return false;
        }

        if ($prepare === false) {
            return false;
        }

        // Trigger Send After Prepare Event //
        $this->meow->triggerEvent("onResponseSendAfterPrepare", $this->meow, [ 'response' => $this ]);

        // Set header //
        foreach ($this->header as $key => $value) {
            if (substr($key, 0, 1) === "#") {
                header($value, true);
            } else {    
                header("$key: $value", true);
            }
        }

        // Set Response code //
        $customStatus = ($this->statusCodeMessage);
        if (!$customStatus) {
            $respCode = http_response_code($this->statusCode); 
            if (is_bool($respCode)) {            
                $customStatus = true;
            }
        }
        if ($customStatus) {
            $protocol = 'HTTP/1.1';
            if ($this->meow->request !== null) {
                $protocol = (string) ($this->meow->request->info['Protocol'] ?? 'HTTP/1.1');
            }
            header($protocol . " " . $this->statusCode . " " . $this->statusCodeMessage);
        }

        // Skip send content for Redirect //
        if ($this->outputType != self::TYPE_REDIRECT) {
            // Flush output buffer after header is set //
            $headerFlush = $this->meow->config->data['MeowBase']['htmlHeaderFlush'] ?? true;
            if ($headerFlush && ob_get_level() > 0) {
                ob_flush();
            }
            // Set content //
            echo $this->content ?? '';
        }    

        // End output buffer //
        if (ob_get_level() > 0) {
            ob_end_flush();
        }
        $this->sendOut = true;

        // Trigger Send End Event //
        $this->meow->triggerEvent("onResponseSendEnd", $this);

        return true;
    }

}