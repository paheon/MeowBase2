<?php 
/**
 * MeowBase Default Configuration
 * 
 * This file is used to configure the MeowBase for the application.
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