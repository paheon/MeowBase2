<?php
/**
 * api-client.php - Call the sample JSON API from CLI
 *
 * Sends GET /api/health and POST /api/echo to a running sample site.
 * This script prints the response body. It does not use Response::send().
 *
 * Usage:
 *   php example/api-client.php
 *   php example/api-client.php http://127.0.0.1:8080
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2
 */
declare(strict_types=1);

$base = rtrim($argv[1] ?? 'http://127.0.0.1:8080', '/');

$health = file_get_contents($base . '/api/health');
fwrite(STDOUT, "GET /api/health\n" . ($health === false ? "request failed\n" : $health . "\n"));

$payload = json_encode(['message' => 'hello']);
$context = stream_context_create([
    'http' => [
        'method' => 'POST',
        'header' => "Content-Type: application/json\r\n",
        'content' => $payload === false ? '{}' : $payload,
        'ignore_errors' => true,
    ],
]);
$echo = file_get_contents($base . '/api/echo', false, $context);
fwrite(STDOUT, "POST /api/echo\n" . ($echo === false ? "request failed\n" : $echo . "\n"));
