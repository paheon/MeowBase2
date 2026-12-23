<?php
/**
 * 000-Router.php - Router configuration (merged into Config::$data['Router'])
 *
 * RouteCache flags used by Router: cacheEnable and cacheExpire (seconds).
 * They sit under the inner Router key. Router::__construct reads that inner key
 * when the top-level array does not already set those flags.
 * When enabled, Router::route() may reuse a cached controller recipe for a hot URL
 * instead of walking the hop chain. Route definitions themselves are registered in
 * application code, not in this file.
 *
 * trustedProxies lists exact peer addresses allowed to supply a forwarded client IP.
 * An empty list keeps REMOTE_ADDR. ratelimit supplies defaults for RateLimitMiddleware
 * when limit, window, or the store are omitted. filePath is the FileRateLimitStore directory.
 * apcuPrefix and apcuLockTtl are used by MemoryRateLimitStore (APCu).
 * apiPrefix, cors, body, and securityHeaders are request-guard defaults.
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2
 */
return [
    "Router" => [
        "cacheEnable" => true,
        "cacheExpire" => 3600,
    ],
    "trustedProxies" => [],
    "ratelimit" => [
        "store" => "FileRateLimitStore",
        "filePath" => MEOWBASE_DATA_PATH . "/tmp/rate-limit",
        "limit" => 60,
        "window" => 3,
        "apcuPrefix" => "meowbase2:ratelimit:",
        "apcuLockTtl" => 3,
    ],
    'apiPrefix' => '/api',
    'cors' => [
        'origins' => [],
        'methods' => ['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'],
        'headers' => ['Authorization', 'Content-Type', 'X-Api-Key'],
    ],
    'body' => ['maxBytes' => 1048576, 'requireJson' => false],
    'securityHeaders' => [
        'enable' => true,
        'xContentTypeOptions' => 'nosniff',
        'xFrameOptions' => 'DENY',
        'referrerPolicy' => 'no-referrer',
        'hsts' => false,
    ],
];
