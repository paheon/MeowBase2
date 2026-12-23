<?php
/**
 * ApiController.php - Sample JSON API
 *
 * health() returns a status object. echo() returns the JSON request body.
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2\App\Controller
 */
namespace Paheon\MeowBase2\App\Controller;

use Paheon\MeowBase2\Controller\Controller;
use Paheon\MeowBase2\HTML\Response;

class ApiController extends Controller {

    /**
     * Returns a small JSON status object.
     *
     * @return Response JSON response.
     */
    public function health(): Response {
        return $this->json(['ok' => true, 'service' => 'meowbase2']);
    }

    /**
     * Returns the decoded JSON body. An empty or invalid body returns 400.
     *
     * @return Response JSON response.
     */
    public function echoBody(): Response {
        $body = $this->request()?->getJson();
        if (!is_array($body)) {
            return $this->json(['error' => 'json_required'], 400);
        }
        return $this->json(['echo' => $body]);
    }
}
