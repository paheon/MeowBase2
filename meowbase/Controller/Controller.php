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

abstract class Controller implements ControllerInterface {

    use PropertyCtrl;
    use ErrorCtrl;

    protected   MeowBase        $meow;                      // MeowBase Object
    protected   array           $routeInfo = [];           // Hop list from Router::route()
    protected   array           $views = [];               // Views

    public function __construct(MeowBase $meow, array $routeInfo = []) {
        $this->denyWrite = array_merge($this->denyWrite, [ 'meow', 'routeInfo', 'models', 'views' ]);
        $this->meow = $meow;
        $this->routeInfo = $routeInfo;
    }

    public function registerView(array|View $view): void {
        if (is_array($view)) {
            foreach ($view as $v) {
                $this->registerView($v);
            }
        } else {
            if (in_array($view, $this->views)) {
                return;
            }
            $this->views[] = $view;
        }
    }

    public abstract function run(): ?Response;
}