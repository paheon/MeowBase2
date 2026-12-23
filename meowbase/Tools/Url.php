<?php
/**
 * Url.php - Parse and compose URLs
 *
 * Parse/compose URL parts and convert relative paths to absolute against a home
 * URL (and the reverse). Used by Request and JsonAPI so routing and HTTP clients
 * share the same rules.
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2\Tools
 */
namespace Paheon\MeowBase2\Tools;

use Paheon\MeowBase2\Trait\ErrorCtrl;

// File and Url Class //
class Url  {

    use ErrorCtrl;

    public const ERR_CURL = 1;
    public const ERR_HEADER = 2;

    
    // Properties //
    protected ?string   $home;              // Home base Url
    protected bool      $fullUrl;           // Default not to use full Url

    // Constructor //
    /**
     * Stores the home base URL via setHome and whether genUrl should emit absolute URLs by default.
     */
    public function __construct(?string $home = null, bool $fullUrl = false) {
        //$this->denyWrite = array_merge($this->denyWrite, [ 'home' ]);
        $this->setHome($home);
        $this->fullUrl = $fullUrl;
    }

    // Setter //
    /**
     * Sets the home base to scheme, host, optional port, and path from $home. Query and fragment are dropped.
     * A null or empty $home clears the stored base.
     */
    public function setHome(?string $home = null):void {
        if ($home) {
            // Recons
            $url = parse_url($home);
            $this->home  = isset($url["scheme"])   ? $url["scheme"]."://"  : "";
            $this->home .= $url["host"] ?? "";
            $this->home .= isset($url["port"])     ? ":".$url["port"]      : "";
            if (isset($url["path"])) {
                $this->home .= $this->joinPath($url["path"]);
            }
        } else {
            $this->home = null;
        }
    }

    // Convert full URL to relative URL //
    /**
     * Converts $fullUrl to a path relative to home when scheme, host, and port match.
     * Returns null when home is unset, $fullUrl is not absolute, or the origin differs. Query and fragment are kept.
     */
    public function full2rel(string $fullUrl):?string {
        if (!$this->home) {
            return null;
        }

        $fullParts = parse_url($fullUrl);
        if ($fullParts === false || (!isset($fullParts['scheme']) && !isset($fullParts['host']))) {
            return null;
        }

        $homeParts = parse_url($this->home);
        if ($homeParts === false) {
            return null;
        }

        $homeScheme = $homeParts['scheme'] ?? '';
        $homeHost = $homeParts['host'] ?? '';
        $homePort = $homeParts['port'] ?? null;
        $fullScheme = $fullParts['scheme'] ?? '';
        $fullHost = $fullParts['host'] ?? '';
        $fullPort = $fullParts['port'] ?? null;

        if ($homeScheme !== $fullScheme || $homeHost !== $fullHost || $homePort !== $fullPort) {
            return null;
        }

        $homePath = isset($homeParts['path']) ? rtrim($this->joinPath($homeParts['path']), '/') : '';
        $fullPath = isset($fullParts['path']) ? $this->joinPath($fullParts['path']) : '';

        if ($homePath !== '' && str_starts_with($fullPath, $homePath)) {
            $relPath = substr($fullPath, strlen($homePath));
            $relPath = ltrim($relPath, '/');
        } else {
            $relPath = ltrim($fullPath, '/');
        }

        $rel = $relPath;
        if (isset($fullParts['query'])) {
            $rel .= '?' . $fullParts['query'];
        }
        if (isset($fullParts['fragment'])) {
            $rel .= '#' . $fullParts['fragment'];
        }

        return $rel;
    }

    // Convert relative URL to full URL //
    /**
     * Joins $relUrl onto the home base. Returns null when home is unset, $relUrl is empty, or $relUrl already looks absolute.
     */
    public function rel2full(string $relUrl):?string {
        if (!$this->home) {
            return null;
        }
        if ($relUrl === '') {
            return null;
        }
        if (str_contains($relUrl, '://') || str_starts_with($relUrl, '//')) {
            return null;
        }

        $separator = str_starts_with($relUrl, '/') ? '' : '/';

        return $this->home . $separator . $relUrl;
    }

    // Join path //
    /**
     * Joins one or two path segments and collapses backslashes and repeated slashes to a single slash.
     */
    static public function joinPath(string $path1, ?string $path2 = null):string {
        $path = (is_null($path2)) ? $path1 : $path1."/".$path2;
        return preg_replace('/[\\\\]|[\/]{2,}/', '/', $path);
    }

    // Build Url base on home url //
    /**
     * Builds a URL from $path plus optional query and fragment.
     * When full-URL mode is on and home is set, prefixes home. $fullUrl overrides the instance default when not null.
     */
    public function genUrl(string $path, array $query = [], string $fragment = "", ?bool $fullUrl = null):string {
        $fullUrl = $fullUrl ?? $this->fullUrl;
        if ($fullUrl && $this->home) {
            $path = preg_replace('/[\\\\]|[\/]{2,}/', '/', $path);
            $path = $this->home.((substr($path, 0, 1) != "/") ? "/" : "").$path;
        }
        $path .= (count($query) > 0) ? "?".http_build_query($query) : "";
        $path .= ($fragment) ? "#".$fragment : "";
        return $path;
    }

    // Compose Url //
    /**
     * Assembles a URL from scheme, host, port, path, query, and fragment.
     * Ensures the path starts with /. If $path already contains ?, that query is used only when $query is empty.
     */
    static public function composeUrl(string $scheme = "", string $host = "", ?int $port = null, string $path = "", string|array $query = "", string $fragment = ""):string {
        $url = "";
        if ($scheme)    $url .= $scheme."://";
        if ($host)      $url .= $host;
        if (!is_null($port))     $url .= ":".$port;
        if (substr($path, 0, 1) != "/") $path = "/".$path;
        $queryPos = strpos($path, "?");
        // Prevent query attaced to path //
        if ($queryPos !== false) {
            $url .= substr($path, 0, $queryPos);
            if (!$query && is_string($query)) $query = substr($path, $queryPos + 1);
        } else {
            $url .= $path;
        }
        if (is_array($query)) {
            if (count($query) > 0) {
                $url .= "?".http_build_query($query);
            }
        } else if ($query) {
            $url .= "?".$query;
        }
        if ($fragment)  $url .= "#".$fragment;
        return $url;
    }

    // Modify Url //
    /**
     * Rebuilds $srcUrl, substituting keys present in $replace (scheme, user, pass, host, port, path, query, fragment).
     * Query replacements are merged into the existing query. Userinfo currently reads an undefined $option for the user part.
     */
    static public function modifyUrl(string $srcUrl, array $replace):string {

        $url = parse_url($srcUrl);

        // Re-buld url //
        $out = "";

        if (isset($url["scheme"]) || isset($replace["scheme"])) {
            $out = ($replace["scheme"] ?? $url["scheme"])."://";
        }    
        if (isset($url["user"]) || isset($replace["user"])) {
            $out .= $option["user"] ?? $url["user"];
            if (isset($url["pass"]) || isset($replace["pass"])) {
                $out .= ":".($replace["pass"] ?? $url["pass"]);
            }
            $out .= "@";
        }
        if (isset($url["host"]) || isset($replace["host"])) {
            $out .= $replace["host"] ?? $url["host"];
        }    
        if (isset($url["port"]) || isset($replace["port"])) {
            $out .= ":".($replace["port"] ?? $url["port"]);
        }
        
        if (isset($url["path"]) || isset($replace["path"])) {
            $out .= $replace["path"] ?? $url["path"];
        }
    
        if (isset($url["query"])) {
            if (isset($replace["query"])) {
                parse_str($url["query"], $queryList);
                $queryList = array_replace($queryList, $replace["query"]);
                $out .= "?".http_build_query($queryList);
            } else {
                $out .= "?".$url["query"];
            }
        } else {
            if (isset($replace["query"])) {
                $out .= "?".http_build_query($replace["query"]);
            }
        }    

        if (isset($url["fragment"]) || isset($replace["fragment"])) {
            $out .= "#".$replace["fragment"] ?? $url["fragment"];
        }

        return $out;
    } 

    // Get url info //
    /**
     * Performs a HEAD-style cURL request to $url and returns curl_getinfo, or false on init or transfer failure.
     * Default options skip TLS verification, follow redirects, and send a browser User-Agent. $curlOptList overrides those defaults.
     */
    public function urlInfo(string $url, array $curlOptList = []):array|false {
        $this->lastError = "";
        $header = "";
        // Prepare to load header from url //
        $curl = curl_init($url);
        if ($curl === false) {
            $this->lastError = "Cannot initialize curl!";
            $this->throwException($this->lastError, self::ERR_CURL);
            return false;
        }
        $curlDefOptList = [
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => false,
            CURLOPT_USERAGENT => "Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/144.1.1.3 Safari/537.3",
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HEADER => true,
            CURLOPT_NOBODY => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 10,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_CONNECTTIMEOUT => 10,
        ];
        $optList = array_replace($curlDefOptList, $curlOptList);
        foreach($optList as $opt => $value) {
            curl_setopt($curl, $opt, $value);
        }
        $header = curl_exec($curl);
        if ($header === false) {
            $this->lastError = "Cannot get header from url '$url'! Error(".curl_errno($curl)."): ".curl_error($curl);
            curl_close($curl);
            $this->throwException($this->lastError, self::ERR_HEADER);
            return false;
        }
        $result = curl_getinfo($curl);
        curl_close($curl);
        return $result;
    }

    // Convert to string //
    /**
     * Returns the stored home base URL, or an empty string when home is unset.
     */
    public function __toString():string {
        return $this->home ?? "";
    }

}
