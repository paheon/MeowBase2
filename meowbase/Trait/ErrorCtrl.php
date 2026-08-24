<?php
/**
 * ErrorCtrl.php - MeowBase2 Component Error Control Trait
 * 
 * This trait is used to manage the error and exception control for other classes.
 * 
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2\Class
 */
namespace Paheon\MeowBase2\Trait;

trait ErrorCtrl {

    // Constants //
    protected	string	$lastError = "";                // Last error message
    protected	bool	$useException = false;          // Enable exception
    public      string  $exceptionClass = "\Exception"; // Name of exception class
     
    // Throw exception //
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

