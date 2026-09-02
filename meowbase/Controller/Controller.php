<?php
/**
 * Controller.php - Main controller class for the MeowBase framework.
 *
 * Controller is the main controller class for the MeowBase framework.
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2\Controller
 */
namespace Paheon\MeowBase2\Controller;

use Paheon\MeowBase2\MeowBase;
use Paheon\MeowBase2\Model\Model;
use Paheon\MeowBase2\View\View;
use Paheon\MeowBase2\HTML\Response;
use Paheon\MeowBase2\Trait\PropertyCtrl;
use Paheon\MeowBase2\Trait\ErrorCtrl;
use Paheon\MeowBase2\Trait\EventList;

class Controller {

    use PropertyCtrl;
    use ErrorCtrl;
    use EventList;

    protected   MeowBase        $meow;                      // MeowBase Object

    public function __construct(MeowBase $meow) {
        $this->denyWrite = array_merge($this->denyWrite, [ 'meow' ]);
        $this->meow = $meow;
    }

    public function run(): Response {
        return $this->meow->response;
    }
}