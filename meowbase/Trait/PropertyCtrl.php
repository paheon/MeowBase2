<?php
/**
 * PropertyCtrl.php - Controlled __get/__set, mass get/set, slash paths
 *
 * denyRead / denyWrite lists, varMap remapping, opSuccess flag for massGetter /
 * massSetter, and slash-path access into nested arrays. Used across MeowBase
 * services so properties stay explicit without a deep inheritance tree.
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2\Trait
 */
namespace Paheon\MeowBase2\Trait;

trait PropertyCtrl {

    // Properties //
    protected	bool	$opSuccess = false;             // Operation success flag
    protected	array	$denyRead  = [];                // Read deny list
    protected	array	$denyWrite = ["denyRead", "denyWrite", "opSuccess"];     // Write deny list
    protected	array	$varMap    = [];                // Variable Mapping [ "srcProp" => "destProp" ]

    // Get Property //
    /**
     * Reads $prop after varMap remapping. Returns null when the name is in denyRead or is unknown.
     * Prefers a getXxx() method; for arrays, $elem selects one key. Sets opSuccess when a value is found.
     */
	private function _getProperty(string $prop, string $elem = ""):mixed {
        // Reset operation success flag //
        $this->opSuccess = false;        
        // Field Mapping //
        if (isset($this->varMap[$prop])) $prop = $this->varMap[$prop]; 
        // Deny read //
        if (in_array($prop, $this->denyRead)) {
            return null;
        }
        // Get property data //
        $method = "get".ucfirst($prop);
        if (method_exists($this, $method)) {
            $this->opSuccess = true;
            return $this->$method();
        } else if (property_exists($this, $prop)) {
	        if (is_array($this->$prop) && $elem != "") {
	            if (isset($this->$prop[$elem])) {
                    $this->opSuccess = true;
	                return $this->$prop[$elem];
	            } else {
                   return null;
	            }    
	        }
            $this->opSuccess = true;
	        return $this->$prop;
	    }
	    return null;
	}

    // Set Property //
    /**
     * Writes $value to $prop after varMap remapping. Returns false when the name is denied, unknown, or the type cannot be coerced.
     * Prefers a setXxx() method. Arrays accept arrays or JSON strings; bools use isTrue; ints and floats accept several scalar types.
     */
    private function _setProperty(string $prop, mixed $value):bool {
        // Reset operation success flag //
        $this->opSuccess = false;
        // Field Mapping //
        if (isset($this->varMap[$prop])) $prop = $this->varMap[$prop]; 
        // Deny write //
        if (in_array($prop, $this->denyWrite)) {
            return false;
        }
        // Set data //
        $method = "set".ucfirst($prop);
        if (method_exists($this, $method)) {
            $this->$method($value);
        } else if (property_exists($this, $prop)) {
            if (is_array($this->$prop)) {
                if (is_array($value)) {
                    $this->$prop = $value;
                    $this->opSuccess = true;
                    return true;
                } else if (is_string($value)) {    
                    $arrayVal = json_decode($value, true);
                    if (is_array($arrayVal)) {
                        $this->$prop = $arrayVal;
                    } else {
                        return false;
                    }
                } 
            } else if (is_bool($this->$prop)) {
                $this->$prop = $this->isTrue($value);
            } else {
                $propType = gettype($this->$prop);
                $valType  = gettype($value);
                if ($propType == "NULL" || $propType == $valType) {
                    $this->$prop = $value;
                } else if (is_int($this->$prop)) {
                    $valType  = gettype($value);
                    if ($valType == "integer" || $valType == "string" || $valType == "double" || $valType == "array" || $valType == "boolean") {
                        $this->$prop = (int)$value;
                    } else {
                        return false;
                    }
                } else if (is_float($this->$prop)) {
                    $valType  = gettype($value);
                    if ($valType == "integer" || $valType == "string" || $valType == "double" || $valType == "array" || $valType == "boolean") {
                        $this->$prop = (float)$value;
                    } else {
                        return false;
                    }
                } else {
                    return false;
                }
            }	
        } else {
            return false;
        }
        $this->opSuccess = true;
        return true;
    }

    // Getter //
    /**
     * Magic getter that reads $prop through _getProperty.
     */
	public function __get(string $prop):mixed {
        return $this->_getProperty($prop);
    }

	// Setter //
    /**
     * Magic setter that writes $value through _setProperty. The boolean result is discarded.
     */
	public function __set(string $prop, mixed $value):void {
        $this->_setProperty($prop, $value);
    }

    // Get properties by array //
    /**
     * Reads each key in $propList and replaces the value when the read succeeds.
     * Failed reads leave the original default in place. Returns the updated array.
     */
    public function massGetter(array $propList):mixed {
        foreach($propList as $prop => $def) {
            $elem = $this->_getProperty($prop);
            if ($this->opSuccess) {
                $propList[$prop] = $elem;
            }
        }
        return $propList;
    }

    // Set properties from array //
    /**
     * Writes each key/value in $propList. Returns the entries that failed to set.
     */
	public function massSetter(array $propList):array {
		$unsetList = [];
		foreach($propList as $prop => $value) {
            $this->_setProperty($prop, $value);
            if (!$this->opSuccess) {
                $unsetList[$prop] = $value;
            }
        }
        return $unsetList;
    }            

    // Get array element by path //
    /**
     * Walks a slash-separated $path inside array property $prop and returns the leaf value.
     * Returns null when the property is missing, not an array, denied for read, or the path does not exist.
     */
    public function getElemByPath(string $prop, string $path = ""):mixed {
        if (!property_exists($this, $prop) || !is_array($this->$prop)) {
            return null;
        }
        
        // Deny write //
        if (in_array($prop, $this->denyRead)) {
            return null;
        }

        // Find property by path //
        $property = &$this->$prop;
        $pathList = explode("/", $path);
        $cnt = 0;
        foreach($pathList as $pathElem) {
            $cnt++;
            if ($pathElem == "") continue;      // Skip empty path //
            // Read array element //
            $property = &$property[$pathElem] ?? null;
            if ($cnt != count($pathList) && !is_array($property)) {
                return null;
            }
        }
        return $property;
    }

    // Set array element by path //
    /**
     * Writes $value at a slash-separated $path inside array property $prop, creating missing keys along the way.
     * Returns false when the property is missing, not an array, denied for write, or an intermediate key is not an array.
     */
    public function setElemByPath(string $prop, string $path, mixed $value): bool {
        if (!property_exists($this, $prop) || !is_array($this->$prop)) {
            return false;
        }
        
        // Deny write //
        if (in_array($prop, $this->denyWrite)) {
            return false;
        }

        // Find property by path //
        $property = &$this->$prop;
        $pathList = explode("/", $path);
        $cnt = 0;
        foreach($pathList as $pathElem) {
            $cnt++;
            if ($pathElem == "") continue;      // Skip empty path //
            // Read array element //
            $property = &$property[$pathElem] ?? null;
            if ($cnt != count($pathList) && !is_array($property)) {
                return false;
            }
        }
        $property = $value;
        return true;
    }

    // Test for truvalue //
    /**
     * Interprets $value as a boolean. Bools pass through; non-empty arrays are true; objects, null, and callables are false.
     * Strings starting with y/t/e/a or o (except "of") and non-zero numbers are true. Otherwise $matchValue can accept extra values.
     */
	public function isTrue(mixed $value, mixed $matchValue = null):bool {
		if (is_bool($value)) {
            return $value;
        } else if (is_array($value)) {
            // Return true if value is not empty array //
            return (bool)$value;
        } else if (is_object($value) || is_null($value) || is_callable($value)) {
            // Return false if value is object, null or callable //
            return false;   
        }    
		// Convert value for string and numeric //
		$strValue = strtolower((string)$value);
        $firstChar = substr($strValue, 0, 1);
        $secondChar = substr($strValue, 1, 1);
		if ($firstChar == 'y' || $firstChar == 't' || $firstChar == 'e' || $firstChar == 'a' || ($firstChar == 'o' && $secondChar != 'f')  || (is_numeric($value) && $strValue != "0")) {
            return true;
        } else if ($matchValue !== null) {
            if (is_array($matchValue)) {
                // Return true if value is in matchValue //
                return in_array($value, $matchValue);
            } else if ($matchValue === $value) {
				return true;
			}
		}
        return false;
    }

}

