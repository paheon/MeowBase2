<?php
/**
 * File-based Profiler Class
 *
 * This class is a profiler for measuring the performance of the application.
 * All data will be stored in file to save memory but the file writing time will affect the time critical application.
 * For general application, please use the Profiler class instead.
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2
 */
namespace Paheon\MeowBase2\Profiler;

class ProfilerFile extends Profiler {

    // Properties //
    protected   string  $recordFile;                                 // Record file name
    protected   string  $reportFile;                                 // Report file name
    protected   bool    $writeEnable = false;                        // Allow to write record to file

    // Constructor //
    function __construct(string $recordFile, string $reportFile, bool $enable = false, bool $recSysTime = true) {

        // Set properties //
        $this->recordFile = $recordFile;
        $this->reportFile = $reportFile;

        // Call parent constructor //
        parent::__construct($enable, $recSysTime);
        
        // Prepare log file (Clear old data) //
        $this->writeEnable = true;
        if (file_put_contents($this->recordFile, "") === false) {
            $this->enable = false;  // Disable profiler if failed to prepare log file
            $this->writeEnable = false;
        }

        // Profiler log file initialization — preserve original timestamps //
        if ($this->writeEnable) {
            foreach($this->timeRec as $group => $performList) {
                foreach($performList as $tag => $time) {
                    $this->writeLog($group, $tag, $time);
                }
            }
            $this->timeRec = [];  // Clear time record to save memory
        }    
    }

    // Save time record to log file //
    protected function writeLog(string $group, string $tag, string|float $time) : bool {
        if (!$this->writeEnable) return false;
        $result = file_put_contents($this->recordFile, $group.":".urlencode($tag).":".$time."\n", FILE_APPEND);
        if (!$result) {
            $this->writeEnable = false;
            return false;
        }
        return true;
    }    

    // Record timeRec //
    public function record(string $tag, ?string $group = null, ?float $forceTime = null) : void {
        // Check if record file is writable and profiler is enabled //
        if (!$this->writeEnable || !$this->enable) return;

        // Record time //
        $microTime = $forceTime ?? microtime(true);
        $tag = str_pad(++$this->serial, $this->zeroPad, "0", STR_PAD_LEFT)." ".$tag;
        if (is_null($group)) {
            $group = $this->currGroup;
        } else {
            $this->currGroup = $group;
        }    
        if (!$this->writeLog($group, $tag, $microTime)) return;
        if ($group != self::GROUP_ALL) {
            $this->writeLog(self::GROUP_ALL, $tag, $microTime);
        }
    }    

    // Performance Report //
    public function report(?bool $webLayout = null) : string {

        // Mark the end of the report //
        $tag = str_pad(++$this->serial, $this->zeroPad, "0", STR_PAD_LEFT)." Profiler End";
        $this->writeLog(self::GROUP_ALL, $tag, microtime(true));

        // Rebuild in-memory records from file (same structure as Profiler) //
        $timeRec = [];
        $recordHandle = @fopen($this->recordFile, "r");
        if ($recordHandle === false) {
            return "Error: Failed to open file: ".$this->recordFile;
        }
        while (($line = fgets($recordHandle)) !== false) {
            $line = trim($line);
            if ($line === "") continue;
            $parts = explode(":", $line, 3);
            if (count($parts) !== 3) continue;
            $group = $parts[0];
            $tagName = urldecode($parts[1]);
            $time = (float)$parts[2];
            $timeRec[$group][$tagName] = $time;
        }
        fclose($recordHandle);

        if ($timeRec === []) {
            return "Error: No profiler records found in: ".$this->recordFile;
        }

        // Generate report using the same layout/math as Profiler //
        $out = "Performance Report:\n-------------------\n";
        if (!$this->writeEnable) {
            $out .= "\nWarning: Profiler cannot write all records into the record file due to error occurred, so some or all records are lost.\n\n";
        }
        foreach ($timeRec as $group => $performList) {
            $out .= "Group: $group\n";
            uasort($performList, [$this, 'timeCmp']);
            $lastTime   = -1.0;
            $startTime  = reset($performList);
            $endTime    = end($performList);
            $totalTime  = $endTime - $startTime;
            $keys       = array_keys($performList);
            $strLen     = array_map('strlen', $keys);
            $maxStrLen  = max($strLen);

            $tagCount = 0;
            foreach ($performList as $tagName => $time) {
                if ($lastTime < 0) {
                    $lastTime = $time;
                }
                $duration = $time - $lastTime;
                $ratio = ($totalTime > 0) ? $duration / $totalTime * 100 : false;

                $out .= str_pad($tagName.":", $maxStrLen + 1);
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

        $webLayout = $webLayout ?? $this->webLayout;
        if ($webLayout) {
            $out = nl2br($out);
        }

        if (file_put_contents($this->reportFile, $out) === false) {
            return "Error: Failed to write report file: ".$this->reportFile;
        }

        return $out;
    }

}
