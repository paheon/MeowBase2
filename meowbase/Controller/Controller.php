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
    protected   array           $models = [];              // Models
    protected   array           $views = [];               // Views

    public function __construct(MeowBase $meow) {
        $this->denyWrite = array_merge($this->denyWrite, [ 'meow', 'models', 'views' ]);
        $this->meow = $meow;
    }

    public function registerModel(array|Model $model): void {
        if (is_array($model)) {
            foreach ($model as $m) {
                $this->registerModel($m);
            }
        } else {
            if (in_array($model, $this->models)) {
                return;
            }
            $this->models[] = $model;
        }    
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

    public function run(): Response {
        foreach ($this->models as $model) {
            $model->prepare();
        }
        foreach ($this->views as $view) {
            $view->prepare();
        }
        return $this->meow->response;
    }
}