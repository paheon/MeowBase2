<?php
/**
 * ProfilerInterface.php - Contract for timing recorders
 *
 * record() stores a named tag with optional timestamp; report helpers summarize
 * duration and share between tags. Implemented by Profiler (memory) and
 * ProfilerFile (append-to-disk).
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2\Profiler
 */
namespace Paheon\MeowBase2\Profiler;

interface ProfilerInterface {

    public  const   GROUP_ALL = 'all';

    // Set and Reset Group //
    /**
     * Sets the current recording group used when record() is called without an explicit group.
     */
    public function setGroup(string $group) : void;
    /**
     * Restores the current recording group to GROUP_ALL.
     */
    public function resetGroup() : void;

    // Record timeRec //
    /**
     * Records a named timing tag. $group selects the group; $forceTime overrides the current timestamp when set.
     */
    public function record(string $tag, ?string $group = null, ?float $forceTime = null) : void;

    // Performance Report //
    /**
     * Builds a performance report string. $webLayout requests HTML line breaks when true.
     */
    public function report(?bool $webLayout = null) : string;

}