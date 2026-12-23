<?php
/**
 * SysLog.php - PSR-3 logger with optional backtraces
 *
 * Katzgrau KLogger plus sysLog / sysLogContext / log that can prepend or append
 * stack data (backTrace / fullStack config). Standard emergency...debug methods log
 * without a trace. setThreshold() keeps noise off disk. Live instance is
 * $meow->log after bootstrap.
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2\SysLog
 */
namespace Paheon\MeowBase2\SysLog;

use Psr\Log\LogLevel;
use Katzgrau\KLogger\Logger;
use Paheon\MeowBase2\Trait\PropertyCtrl;

class SysLog extends Logger {

    use PropertyCtrl;

    const DEBUG = LogLevel::DEBUG;
    const INFO = LogLevel::INFO;
    const WARNING = LogLevel::WARNING;
    const ERROR = LogLevel::ERROR;
    const CRITICAL = LogLevel::CRITICAL;
    const ALERT = LogLevel::ALERT;
    const EMERGENCY = LogLevel::EMERGENCY;

    // Properties //
    public	bool	$enable = true;     // Enable Log by default
    public	bool	$fullStack	= false;	// Show full tracking stack
    public	int		$depth = 0;		// Tracking stack depth
    public  bool    $backTrace = true;	// Show backtrace
    public  bool    $msgFirst = false;	// Show message first
    public  bool    $lineBreak = false;	// Line break between tracking information and log message
    
    // Constructor //
    /**
     * Constructs the KLogger backend for $logDirectory at $logLevelThreshold with $options.
     * Marks logger internals as write-denied.
     */
    public function __construct(string $logDirectory, string $logLevelThreshold = self::DEBUG, array $options = []) {
        parent::__construct($logDirectory, $logLevelThreshold, $options);
        $this->denyWrite = array_merge($this->denyWrite, [ 'logLevelThreshold', 'options', 'logFilePath', 'logLevels' ]);
    }
    
    // Log message with tracking //
    /**
     * Writes $msg at $level after attaching backtrace info. No-ops when logging is disabled or $level is unknown.
     */
    public function sysLog(string $msg, string $level = LogLevel::DEBUG): void {
        if (!$this->enable || !isset($this->logLevels[$level])) {
            return;
        }
        parent::log($level, $this->addTraceInfo($msg), []);
    }

    // Log message and variables with tracking //
    /**
     * Writes $msg at $level with optional $context after attaching backtrace info.
     * No-ops when logging is disabled or $level is unknown. A null context is treated as empty.
     */
    public function sysLogContext(string $msg, ?array $context = null, string $level = LogLevel::DEBUG): void {
        if (!$this->enable || !isset($this->logLevels[$level])) {
            return;
        }
        parent::log($level, $this->addTraceInfo($msg), $context ?? []);
    }

    /**
     * Writes an emergency-level log entry without adding a backtrace.
     */
    public function emergency($msg, array $context = []):void {
        if (!$this->enable) {
            return;
        }
        parent::emergency($msg, $context ?? []);
    }

    /**
     * Writes an alert-level log entry without adding a backtrace.
     */
    public function alert($msg, array $context = []):void {
        if (!$this->enable) {
            return;
        }
        parent::alert($msg, $context ?? []);
    }
    
    /**
     * Writes a critical-level log entry without adding a backtrace.
     */
    public function critical($msg, array $context = []):void {
        if (!$this->enable) {
            return;
        }
        parent::critical($msg, $context ?? []);
    }
    
    /**
     * Writes an error-level log entry without adding a backtrace.
     */
    public function error($msg, array $context = []):void {
        if (!$this->enable) {
            return;
        }
        parent::error($msg, $context ?? []);
    }
    
    /**
     * Writes a warning-level log entry without adding a backtrace.
     */
    public function warning($msg, array $context = []):void {
        if (!$this->enable) {
            return;
        }
        parent::warning($msg, $context ?? []);
    }
    
    /**
     * Writes a notice-level log entry without adding a backtrace.
     */
    public function notice($msg, array $context = []):void {
        if (!$this->enable) {
            return;
        }
        parent::notice($msg, $context ?? []);
    }
    
    /**
     * Writes an info-level log entry without adding a backtrace.
     */
    public function info($msg, array $context = []):void {
        if (!$this->enable) {
            return;
        }
        parent::info($msg, $context ?? []);
    }
    
    /**
     * Writes a debug-level log entry without adding a backtrace.
     */
    public function debug($msg, array $context = []):void {
        if (!$this->enable) {
            return;
        }
        parent::debug($msg, $context ?? []);
    }
    
    /**
     * Writes $msg at $level after attaching backtrace info. No-ops when logging is disabled.
     */
    public function log($level, $msg, array $context = []):void {
        if (!$this->enable) {
            return;
        }
        parent::log($level, $this->addTraceInfo($msg), $context ?? []);
    }

    // Add trace information to log message //
    /**
     * Prepends or appends caller file/line (and optional stack frames) to $msg when backTrace is enabled.
     * Skips SysLog and PSR logger frames. fullStack, depth, msgFirst, and lineBreak control the layout.
     */
    private function addTraceInfo(string $msg): string {
        if (!$this->backTrace) {
            return $msg;
        }
        // Get caller info //
        $out = "";
        $funcList = [
            'Paheon\\MeowBase2\\SysLog\\SysLog::addTraceInfo',
            'Paheon\\MeowBase2\\SysLog\\SysLog::sysLog',
            'Paheon\\MeowBase2\\SysLog\\SysLog::sysLogContext',
            'Paheon\\MeowBase2\\SysLog\\SysLog::emergency',
            'Paheon\\MeowBase2\\SysLog\\SysLog::alert',
            'Paheon\\MeowBase2\\SysLog\\SysLog::critical',
            'Paheon\\MeowBase2\\SysLog\\SysLog::error',
            'Paheon\\MeowBase2\\SysLog\\SysLog::warning',
            'Paheon\\MeowBase2\\SysLog\\SysLog::notice',
            'Paheon\\MeowBase2\\SysLog\\SysLog::info',
            'Paheon\\MeowBase2\\SysLog\\SysLog::debug',
            'Paheon\\MeowBase2\\SysLog\\SysLog::log',
            'Psr\\Log\\AbstractLogger::emergency',
            'Psr\\Log\\AbstractLogger::alert',
            'Psr\\Log\\AbstractLogger::critical',
            'Psr\\Log\\AbstractLogger::error',
            'Psr\\Log\\AbstractLogger::warning',
            'Psr\\Log\\AbstractLogger::notice',
            'Psr\\Log\\AbstractLogger::info',
            'Psr\\Log\\AbstractLogger::debug',
            'Psr\\Log\\AbstractLogger::log',
        ];
        $lineBreak = ($this->lineBreak) ? "\n" : "";
        $trace = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 0);        
        $startTrace = false;
        $stackNum = 0;
        $fileInfo = "";
        $lineFile = "";
        $prevLineFile = "";
        $finalLine = "";
        foreach ($trace as $idx => $caller) {
            $func  = $caller['function'] ?? "";
            $line  = $caller['line'] ?? "";
            $file  = $caller['file'] ?? "";
            $lineFile = "Line: $line (File: '$file') ";
            $class = ($caller['class'] ?? null) ? $caller['class'] . "::" : "";
            if (!$startTrace) {
                if (!in_array($class . $func, $funcList)) {
                    $fileInfo = $class . $func . ($func !== "{closure}" ? "() " : " ") . $prevLineFile;
                    $startTrace = true;
                    if (!$this->fullStack) {
                        break;
                    }
                } else {
                    // startTrace is false but reached the last caller, show last caller info
                    if ($idx == count($trace) - 1) {
                        $fileInfo = $lineFile;
                        break;
                    }
                }
            } else if ($startTrace) {
                if ($this->depth == 0 || $stackNum < $this->depth) {
                    $fileInfo .=  $lineBreak ."#" . (++$stackNum) . " " . $class . $func . ($func !== "{closure}" ? "() " : " ") . $prevLineFile;
                } else {
                    break;
                }
            }
            $prevLineFile = $lineFile;
        }
        if ($this->fullStack && ($this->depth == 0 || $stackNum < $this->depth)) {
            $finalLine =  $lineBreak . "#" . ($stackNum + 1) . " " . $lineFile;
        }
        if ($this->msgFirst) {
            $out = $msg . ($this->lineBreak ? "\n" : " ") . $fileInfo . $finalLine;
        } else {
            $out = $fileInfo . $finalLine . $lineBreak . $msg;
        }
        return $out;
    }

    // Set log threshold level //
    /**
     * Sets the minimum log level when $level is a known PSR-3 level. Unknown levels are ignored.
     */
    public function setThreshold(string $level): void {
        if (isset($this->logLevels[$level])) {
            $this->logLevelThreshold = $level;
        }
    }

    // Get log threshold level //
    /**
     * Returns the current minimum log level.
     */
    public function getThreshold(): string {
        return $this->logLevelThreshold;
    }

}
