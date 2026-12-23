<?php
/**
 * PHPTools.php - PHP environment introspection
 *
 * CLI vs web detection, disabled functions, session info, and class dump
 * helpers. Used by bootstrap and diagnostics instead of ad-hoc sapi checks.
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2\Tools
 */
namespace Paheon\MeowBase2\Tools;

// PHPTools Class //
class PHPTools {

    // Check if a function is disabled //
    // Return 0 if function is exists, 1 if function not exists, 2 if function exists but disabled //
    /**
     * Returns 0 when $funcName exists, otherwise 1.
     * When the function is missing, also inspects disable_functions; a listed name still returns 1. This method never returns 2.
     */
    public static function chkDisabledFunction(string $funcName):int {
        $allowExec = function_exists($funcName) ? 0 : 1;
        if ($allowExec && function_exists('ini_get')) {
            $disFuncStr = ini_get('disable_functions') ?? "";
            $disFuncArr = explode(',', $disFuncStr);
            if (in_array($funcName, $disFuncArr)) $allowExec = 1;
        }
        return $allowExec; 
    }

    // The code below aims for ≤ 350 milliseconds stretching time, which is an appropriate delay for systems handling interactive logins.
    /**
     * Finds a bcrypt cost whose password_hash time first meets or exceeds $timeTarget seconds.
     * Returns that cost minus one as a string, so the chosen hash stays at or under the target on this machine.
     */
    public static function checkPwdHashCost(float $timeTarget = 0.350):string {
        $cost = 11;
        do {
            $cost++;
            $start = microtime(true);
            password_hash("test", PASSWORD_BCRYPT, ["cost" => $cost]);
            $end = microtime(true);
        } while (($end - $start) < $timeTarget);
        return $cost - 1;
    }

	// Set display PHP Error Message //
	/**
	 * Turns PHP error display on (E_ALL) or off via display_errors, display_startup_errors, and error_reporting.
	 */
	public static function showPHPError(bool $show = false):void {
	    $report = ($show) ? E_ALL : 0;
	    $flag = ($show) ? 1: 0;
	    ini_set('display_errors', $flag);
        ini_set('display_startup_errors', $flag);
        error_reporting($report);
	}

    /**
     * Returns a debug string describing $value's type and a printable representation.
     * Objects are labeled callable, iterable, countable, or object plus class name. On exception, returns an error message.
     */
    public static function valueType(mixed $value):string {        
        $out = "[unknown]";
        $type = gettype($value);
        try {
            if ($type == "object") {
                if (is_callable($value)) {
                    $out = "[callable]";
                } else if (is_iterable($value)) {
                    $out = "[iterable]";
                } else if (is_countable($value)) {
                    $out = "[countable]";
                } else {
                    $out = "[object]";
                }
                $out .= " ".get_class($value);
            } else if ($type == "boolean") {
                $out = "[bool] ".($value ? "true" : "false");
            } else if ($type == "array") {
                if (count($value) > 0) {
                    $out = "[array] ".print_r($value, true);
                } else {
                    $out = "[array] Array()";
                }    
            } else if ($type == "string") {
                $out = "[string] \"".$value."\"";
            } else if ($type == "integer") {
                $out = "[int] ".$value;
            } else if ($type == "double") {
                $out = "[float] ".$value;
            } else if ($type == "NULL") {
                $out = "[null]";
            } else if ($type == "resource") {
                $out = "[resource] ".get_resource_type($value)."(".get_resource_id($value).")";
            }
        } catch (\Exception $ex) {
            // return error message //
            $errMsg = __METHOD__." - Error, Code=".$ex->getCode().", Message=".$ex->getMessage();
            return $errMsg;
        }
        return $out;
    }


    // Dump class / object information //
    /**
     * Reflects $class (name or instance) and returns a text or HTML dump of attributes, methods, constants, and properties.
     * Instance property values are included when readable. On exception, returns an error message.
     */
    public static function classDump(object|string $class, bool $html = false):string {
        $errMsg = "";
        // HTML format //
        $hlStart = $html ? "<strong>" : "";
        $hlEnd = $html ? "</strong>" : "";
        $out = "";
        if ($html) {
            $out = "<pre class=\"class-dump\">\n<code>\n";
        }

        try {
            $reflection = new \ReflectionClass($class);

            // Class name, namespace and parent //
            $classAttrList = [ 
                "abstract" => $reflection->isAbstract(),
                "anonymous" => $reflection->isAnonymous(),
                "cloneable" => $reflection->isCloneable(),
                "enum" => $reflection->isEnum(),
                "final" => $reflection->isFinal(),
                "instantiable" => $reflection->isInstantiable(),
                "interface" => $reflection->isInterface(),
                "trait" => $reflection->isTrait(),
                "iterable" => $reflection->isIterable(),
                "readOnly" => $reflection->isReadOnly(),
                "userDefined" => $reflection->isUserDefined(),
            ];            
            $attributeList = [];
            foreach($classAttrList as $attr => $hasAttr) {
                if ($hasAttr) $attributeList[] = $attr;
            }

            // Class name, namespace and parent //
            $out .= $hlStart."Class:".$hlEnd." ".$reflection->getShortName()."\n";
            if (count($attributeList) > 0) $out .= $hlStart."Class Attribute(s):".$hlEnd."\n  ".implode("\n  ", $attributeList)."\n";
            $namespace = $reflection->getNamespaceName();
            if ($namespace)     $out .= $hlStart."Namespace:".$hlEnd."\n  ".$namespace."\n";
            $parentClass = $reflection->getParentClass();
            if ($parentClass)   $out .= $hlStart."Parent:".$hlEnd."\n  ".$parentClass->getName()."\n";

            // Interfaces //
            $interfaceList = $reflection->getInterfaceNames();
            if (count($interfaceList) > 0)  $out .= $hlStart."Interfaces:".$hlEnd."\n  ".implode("\n  ", $interfaceList)."\n";

            // Traits //
            $traitList = $reflection->getTraitNames();
            if (count($traitList) > 0)  $out .= $hlStart."Trait List:".$hlEnd."\n  ".implode("\n  ", $traitList)."\n";

            // Method Modifiers //
            $methodModList = [
                "static"    => \ReflectionMethod::IS_STATIC, 
                "public"    => \ReflectionMethod::IS_PUBLIC, 
                "protected" => \ReflectionMethod::IS_PROTECTED, 
                "private"   => \ReflectionMethod::IS_PRIVATE, 
                "abstract"  => \ReflectionMethod::IS_ABSTRACT,
                "final"     => \ReflectionMethod::IS_FINAL,
            ];

            // Methods //
            $methodList = $reflection->getMethods();
            if (count($methodList) > 0) {
                $out .= $hlStart."Methods:".$hlEnd."\n";
                foreach ($methodList as $method) {
                    $methodName = $method->getName();
                    $methodModifierList = [];
                    // Check method modifiers //
                    $methodModifiers = $method->getModifiers();
                    foreach ($methodModList as $modifierName => $modifierValue) {
                        if ($methodModifiers & $modifierValue) {
                            $methodModifierList[] = $modifierName;
                        }
                    }
                    $out .= "  " . (count($methodModifierList) > 0 ? implode(" ", $methodModifierList) . " " : "") . $methodName . "()" . "\n";
                }
            }

            // Constants //
            $constantList = $reflection->getConstants();
            if (count($constantList) > 0) {
                $out .= $hlStart."Constants:".$hlEnd."\n";    
                foreach ($constantList as $constantName => $constantValue) {
                    $out .= "  " . $constantName . " = " . self::valueType($constantValue) . "\n";
                }
            } 

            // Properties Modifiers //
            $propModList = [];
            if (phpversion() >= "8.4.0") {
                $propModList += [
                    "final"     => \ReflectionProperty::IS_FINAL,
                    "abstract"  => \ReflectionProperty::IS_ABSTRACT,
                    "virtual"   => \ReflectionProperty::IS_VIRTUAL,
                    "protectedSet" => \ReflectionProperty::IS_PROTECTED_SET,
                    "privateSet"   => \ReflectionProperty::IS_PRIVATE_SET,
                ];
            } 
            if (phpversion() >= "8.1.0") {
                $propModList += [
                    "readOnly"  => \ReflectionProperty::IS_READONLY,
                ];
            }
            $propModList += [
                "static"    => \ReflectionProperty::IS_STATIC, 
                "public"    => \ReflectionProperty::IS_PUBLIC, 
                "protected" => \ReflectionProperty::IS_PROTECTED, 
                "private"   => \ReflectionProperty::IS_PRIVATE, 
            ];
            
            // Properties //
            $staticPropList = $reflection->getStaticProperties();
            $propList = $reflection->getProperties();
            if (count($propList) > 0) {
                $out .= $hlStart."Properties:".$hlEnd."\n";
                foreach ($propList as $propItem) {
                    $propName = $propItem->getName();
                    $propModifierList = [];
                    $propModifiers = $propItem->getModifiers();
                    $propValue = "";
                    $showValue = false;
                    $propType = $propItem->getType() ? $propItem->getType()->getName() : "";
                    if (isset($staticPropList[$propName])) {
                        $propValue = $staticPropList[$propName];
                        $showValue = true;
                    } else if (is_object($class)) {
                        if (isset($class->$propName)) {
                            $propValue = $propItem->getValue($class);
                            $showValue = true;
                        } else if (method_exists($class, "__get")) {
                            $propValue = $class->__get($propName);
                            $showValue = true;
                        } else {    
                            $propValue = "(* non-accessable *)";
                            $showValue = true;
                        }   
                    }
                    foreach($propModList as $modifierName => $modifierValue) {
                        if ($propModifiers & $modifierValue) {
                            $propModifierList[] = $modifierName;
                        }
                    }
                    $out .= "  " . (count($propModifierList) > 0 ? implode(" ", $propModifierList) . " " : "") . $propType . " \$" . $propName . ($showValue ? " = " . self::valueType($propValue) : ""). "\n";
                }
            }
        } catch (\Exception $ex) {
            // return error message //
            $errMsg = __METHOD__." - Error, Code=".$ex->getCode().", Message=".$ex->getMessage();
            return $errMsg;
        }
        $out .= $html ? "</code>\n</pre>\n" : "";
        return $out;    
    }

    // CLI Session Support //
    /**
     * Starts a file-backed session in CLI, optionally creating $savePath and using $sessionID.
     * Returns the session id, or false when not running in CLI or on exception.
     */
    public static function startCLISession(?string $sessionID = null, ?string $savePath = null):string|false {
        try {
            // Check if running in CLI environment
            if (php_sapi_name() !== 'cli') {
                return false;
            }
            
            // Set Session storage path
            if ($savePath) {
                if (!is_dir($savePath)) {
                    mkdir($savePath, 0755, true);
                }
                ini_set('session.save_path', $savePath);
            }
            
            // Set Session handler and name
            ini_set('session.save_handler', 'files');
            ini_set('session.name', 'CLI_SESSION_ID');
            
            // Set Session ID
            if ($sessionID) {
                $newSessionID = session_id($sessionID);
            } else {
                // Generate a unique Session ID
                $sessionID = 'cli_' . uniqid() . '_' . getmypid();
                $newSessionID = session_id($sessionID);
            }
            
            // 启动 Session
            session_start();
            
            return $newSessionID;
        } catch (\Exception $ex) {
            return false;
        }
    }
    
    // Check if running in CLI //
    /**
     * Returns true when the current SAPI is cli.
     */
    public static function isCLI():bool {
        return php_sapi_name() === 'cli';
    }

    /**
     * Returns true when the current SAPI is not cli.
     */
    public static function isWeb():bool {
        return php_sapi_name() !== 'cli';
    }

    // Get CLI Session info //
    /**
     * Returns CLI/SAPI, process id, and session settings. Includes $_SESSION when a session is active.
     */
    public static function getSessionInfo():array {
        $info = [
            'cli' => self::isCLI(),
            'pid' => getmypid(),
            'php_sapi' => php_sapi_name(),
            'session_status' => session_status(),
            'session_id' => session_id(),
            'session_name' => session_name(),       // ini_get('session.name'),
            'session_save_path' => session_save_path(), // ini_get('session.save_path'),
            'session_save_handler' => ini_get('session.save_handler'),
        ];
        
        if (session_status() === PHP_SESSION_ACTIVE) {
            $info['session_data'] = $_SESSION;
        }
        
        return $info;
    }

}
