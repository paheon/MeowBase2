<?php
/**
 * SecurityHeaders.php - Default browser security headers on the response
 *
 * Applied once in MeowBase::webRun() immediately before Response::send().
 * When enable is false, existing headers are left unchanged. hsts adds
 * Strict-Transport-Security only when it is true.
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2\Router
 */
namespace Paheon\MeowBase2\Router;

use Paheon\MeowBase2\HTML\Response;

class SecurityHeaders {
    /**
     * Writes default browser security headers onto $response when enable is not false.
     * Sets X-Content-Type-Options, X-Frame-Options, and Referrer-Policy from $config or defaults.
     * Adds Strict-Transport-Security only when hsts is true. Mutates $response->header. Does not send the response.
     *
     * @param array<string, mixed> $config
     */
    public static function apply(Response $response, array $config): void {
        if (($config['enable'] ?? true) !== true) {
            return;
        }
        $header = $response->header;
        $header['X-Content-Type-Options'] = (string) ($config['xContentTypeOptions'] ?? 'nosniff');
        $header['X-Frame-Options'] = (string) ($config['xFrameOptions'] ?? 'DENY');
        $header['Referrer-Policy'] = (string) ($config['referrerPolicy'] ?? 'no-referrer');
        if (($config['hsts'] ?? false) === true) {
            $header['Strict-Transport-Security'] = 'max-age=31536000';
        }
        $response->header = $header;
    }
}
