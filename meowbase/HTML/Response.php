<?php
/**
 * Response.php - Prepare and send the HTTP response
 *
 * Sets status, content type, headers, and body for HTML, JSON, file download, or
 * redirect, then send() delivers them. Created by MeowBase in web mode.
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

    protected function filterRaw(): bool {
        $extraHeader = $this->meow->config->data['MeowBase']['htmlHeaders'][self::TYPE_RAW] ?? [];
        if ($extraHeader && is_array($extraHeader)) {
            $this->header = array_merge($extraHeader, $this->header);
        }
        return true;
    }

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
            $this->content = json_encode($data ?? $this->content);
        }    
        return true;
    }

    protected function filterFile(bool $download = false): bool {

        $this->lastError = "";
        if ($this->fileName) {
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
            header($this->meow->request->info['Protocol'] . " " . $this->statusCode . " " . $this->statusCodeMessage);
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