<?php
/**
 * Profiler.php - In-memory profiler
 *
 * Default ProfilerInterface: keeps records in memory (low overhead). Typical use
 * is a start timestamp in index.php or demo.php, tags around expensive work, then
 * a report at the end of the request. Prefer ProfilerFile for long runs.
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2\Profiler
 */
namespace Paheon\MeowBase2\Profiler;

class Profiler implements ProfilerInterface {

    // Properties //
    protected   int         $serial = 0;                                // Serial number for each record
    protected   array       $timeRec = [ self::GROUP_ALL => [] ];       // Time record array (default is all)
    protected   bool        $webLayout;                                 // Web layout mode
    public      int         $zeroPad = 5;                               // Zero padding for the serial number
    public      ?string     $currGroup = self::GROUP_ALL;               // Current group for the record (default is all)
    public      bool        $enable;                                    // Enable profiler

    // Constructor //
    /**
     * Enables or disables recording, detects web vs CLI layout, and optionally records request and program start times.
     * Always records a Profiler Start timestamp in the all group.
     */
    function __construct(bool $enable = false, bool $recSysTime = true) {

        // Set properties //
        $this->webLayout = (php_sapi_name() !== 'cli');
        $this->enable = $enable;

        // Record system time //
        if ($recSysTime) {
            // Record HTML Request time (For Web only) //
            if (isset($_SERVER["REQUEST_TIME_FLOAT"])) {
                $tag = str_pad(++$this->serial, $this->zeroPad, "0", STR_PAD_LEFT)." Process HTML Request";
                $this->timeRec[self::GROUP_ALL][$tag] = (float)$_SERVER["REQUEST_TIME_FLOAT"];
            } 

            // The program start time is set in global variable $prgStartTime (fist instruction should be $prgStartTime = microtime();)
            if (isset($GLOBALS['prgStartTime'])) {
                $tag = str_pad(++$this->serial, $this->zeroPad, "0", STR_PAD_LEFT)." Application Initialization";
                $this->timeRec[self::GROUP_ALL][$tag] = (float)$GLOBALS['prgStartTime'];
            }
        }    

        // Record Profiler Initialization //
        $tag = str_pad(++$this->serial, $this->zeroPad, "0", STR_PAD_LEFT)." Profiler Start";
        $this->timeRec[self::GROUP_ALL][$tag] = microtime(true);
    }

    // timeRec Time Compare //
    /**
     * Compares two timestamps for uasort. Returns -1, 0, or 1.
     */
    protected function timeCmp(float $a, float $b) : int {
        if ($a == $b) return 0;
        return ($a < $b) ? -1 : 1;
    }    

    // Set and Reset Group //
    /**
     * Sets the current recording group used when record() is called without an explicit group.
     */
    public function setGroup(string $group) : void {
        $this->currGroup = $group;
    }
    /**
     * Restores the current recording group to GROUP_ALL.
     */
    public function resetGroup() : void {
        $this->currGroup = self::GROUP_ALL;
    }
    
    // Record timeRec //
    /**
     * Stores a timestamped tag when the profiler is enabled. Uses $forceTime when given, otherwise microtime(true).
     * A non-null $group also becomes the current group. Tags in a named group are also copied into GROUP_ALL.
     */
    public function record(string $tag, ?string $group = null, ?float $forceTime = null) : void {
        // Check if profiler is enabled //
        if (!$this->enable) return;

        // Record time //
        $microTime = $forceTime ?? microtime(true);
        $tag = str_pad(++$this->serial, $this->zeroPad, "0", STR_PAD_LEFT)." ".$tag;
        if (is_null($group)) {
            $group = $this->currGroup;
        } else {
            $this->currGroup = $group;
        }    
        $this->timeRec[$group][$tag] = $microTime;
        if ($group != self::GROUP_ALL) {
            $this->timeRec[self::GROUP_ALL][$tag] = $microTime;
        }
    }    

    // Performance Report //
    /**
     * Records Profiler End, then builds a text report of each group's tags with duration and share of total time.
     * Converts newlines to HTML breaks when web layout is on. $webLayout overrides the constructor default when not null.
     */
    public function report(?bool $webLayout = null) : string {

        // Mark the end of the report //
        $tag = str_pad(++$this->serial, $this->zeroPad, "0", STR_PAD_LEFT)." Profiler End";
        $this->timeRec[self::GROUP_ALL][$tag] = microtime(true);

        // Generate report //
        $out = "Performance Report:\n-------------------\n";
        foreach($this->timeRec as $group => $performList) {
            $out .= "Group: $group\n";
            uasort($performList, array($this, 'timeCmp'));
            $lastTime   = -1;
            $startTime  = reset($performList);
            $endTime    = end($performList);
            $totalTime  = $endTime - $startTime;
            $keys       = array_keys($performList);
            $strLen     = array_map('strlen', $keys);
            $maxStrLen  = max($strLen);
            
            // Calculate duration //
            $tagCount = 0;
            foreach($performList as $tag => $time) {
                if ($lastTime < 0) {
                    $lastTime = $time;
                }
                $duration = $time - $lastTime;
                $ratio = ($totalTime > 0) ? $duration / $totalTime * 100 : false;

                $out .= str_pad($tag.":", $maxStrLen+1);
                $out .= " time=".number_format($time, 4)."s";
                $out .= " duration=".number_format($duration, 4)."s";
                if (is_float($ratio)) {
                    $out .= " ratio=".number_format($ratio, 2)."%";
                } else {
                    $out .= " ratio=N/A";
                }    
                $out .= "\n";    
                $tagCount++;
                $lastTime = $time;
            }
            $out .= "Tag amount = $tagCount, Execution time = from:$startTime to:$endTime\n";
            $out .= "Total duration=".number_format($totalTime, 4)."s\n\n";
        }
        
        // nl to br convertion //
        
        $webLayout = $webLayout ?? $this->webLayout;
        if ($webLayout) {
            $out = nl2br($out);
        }
        return $out;
    }

}
