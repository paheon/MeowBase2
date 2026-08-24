<?php
/**
 * Profiler Interface
 * 
 * This interface for profiler class
 * 
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2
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