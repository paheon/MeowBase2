<?php 
/**
 * 000-MeowBase.php - MeowBase core configuration
 *
 * Application-wide defaults read during MeowBase bootstrap: debug, timeZone,
 * sessionName, outputBuffer, htmlHeaderFlush, and default HTML response headers
 * (Connection, X-Powered-By, X-Frame-Options). These values sit under
 * Config::data['MeowBase'] after the numbered config files are merged.
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2
 */
return [
    "debug" => true,                                    // Debug mode for the system
    "timeZone" => "Asia/Hong_Kong",                     // Time zone for the system
    "sessionName" => "meow",                            // Name of the session
    "cliSessionID" => "meow20260903001",                  // CLI session ID
    "outputBuffer" => true,                             // Output buffer: true - whether to use output buffer
    "htmlHeaderFlush" => true,                          // Header flush: true - flush output buffer after header is set
    "htmlHeaders" => [
        "default" => [                                  // Default HTML Headers
            //"Cache-Control" => "public, max-age=".Response::CACHE_MAX_AGE,
            "Connection" => "Keep-Alive",
            "X-Powered-By" => "Meow",
            "X-Frame-Options" => "SAMEORIGIN",
        ],
        //Response::TYPE_JSON => [                                  // JSON Headers
        //    "X-Robots-Tag" => "noindex, nofollow",
        //],
        //Response::TYPE_FILE => [                                  // File Headers
        //    "Content-Transfer-Encoding" => "binary",
        //],
    ],

];