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
    public function setGroup(string $group) : void;
    public function resetGroup() : void;

    // Record timeRec //
    public function record(string $tag, ?string $group = null, ?float $forceTime = null) : void;

    // Performance Report //
    public function report(?bool $webLayout = null) : string;

}