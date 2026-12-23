<?php
/**
 * HomeController.php - Sample HTML home page
 *
 * Renders the home view. Used by the sample routes in index.php.
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2\App\Controller
 */
namespace Paheon\MeowBase2\App\Controller;

use Paheon\MeowBase2\Controller\Controller;
use Paheon\MeowBase2\HTML\Response;

class HomeController extends Controller {

    /**
     * Renders the sample home page.
     *
     * @return Response HTML response. webRun() sends it.
     */
    public function index(): Response {
        return $this->render([
            'title' => 'MeowBase2',
            'lead' => 'Sample pages for a web site, a small application, and a JSON API.',
        ], 'home');
    }
}
