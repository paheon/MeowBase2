<?php
/**
 * 000-Router.php - Router configuration (merged into Config::$data['Router'])
 *
 * Route-cache flags used by Router: cacheEnable and cacheExpire (seconds).
 * When enabled, Router::route() may reuse a cached controller recipe for a hot URL
 * instead of walking the hop chain. Route definitions themselves are registered in
 * application code, not in this file.
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2
 */
return [
    "cacheEnable" => true, 
    "cacheExpire" => 604800, // 7 days
];
