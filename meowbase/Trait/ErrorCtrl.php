<?php
/**
 * ErrorCtrl.php - lastError plus optional throwException
 *
 * Stores lastError, optional useException, and exceptionClass. throwException()
 * throws only when useException is true, using the configured class. Queue, Mail,
 * Router, and UserCtrl use this instead of ad-hoc throws.
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2\Trait
 */
namespace Paheon\MeowBase2\Trait;

trait ErrorCtrl {

    // Constants //
    protected	string	$lastError = "";                // Last error message
    protected	bool	$useException = false;          // Enable exception
    public      string  $exceptionClass = "\Exception"; // Name of exception class
     
    // Throw exception //
    /**
     * Throws exceptionClass with $message, $code, and optional $previous when useException is true.
     * Rewrites the exception file and line to the caller. If the class does not exist, stores lastError and returns without throwing.
     */
    public function throwException(string $message = "", int $code = 0, ?\Throwable $previous = null):void {
        if ($this->useException) {
            if (!class_exists($this->exceptionClass)) {
                $this->lastError = "Exception class '$this->exceptionClass' not exist!";
                return;
            }
            
            // Get caller information
            $backtrace = debug_backtrace(DEBUG_BACKTRACE_PROVIDE_OBJECT, 2);
            $caller = $backtrace[0];
            
            // Create exception with caller's context
            $exception = new $this->exceptionClass($message, $code, $previous);
            
            // Set file and line to match the caller
            $reflection = new \ReflectionObject($exception);
            
            if ($reflection->hasProperty('file')) {
                $prop = $reflection->getProperty('file');
                $prop->setAccessible(true);
                $prop->setValue($exception, $caller['file']);
            }
            
            if ($reflection->hasProperty('line')) {
                $prop = $reflection->getProperty('line');
                $prop->setAccessible(true);
                $prop->setValue($exception, $caller['line']);
            }
            
            throw $exception;
        }
    }
}

