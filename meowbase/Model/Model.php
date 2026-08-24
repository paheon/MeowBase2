<?php
/**
 * Model.php - Base class for Router-resolved application models
 *
 * Subclasses receive MeowBase, PropertyCtrl, and ErrorCtrl. Default run() only
 * fires onModelRunBegin / onModelRunEnd. MeowBase::run() stores the matched model
 * on $meow->model but does not call run() - wire onBeforeRunModel or invoke it
 * yourself.
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2\Model
 */
namespace Paheon\MeowBase2\Model;

use Paheon\MeowBase2\MeowBase;
use Paheon\MeowBase2\Trait\PropertyCtrl;
use Paheon\MeowBase2\Trait\ErrorCtrl;

class Model {
    use PropertyCtrl;
    use ErrorCtrl;

    protected MeowBase $meow;

    public function __construct(MeowBase $meow) {
        $this->denyWrite = array_merge($this->denyWrite, [ 'meow' ]);
        $this->meow = $meow;
    }

    public function run():void {
        $this->meow->triggerEvent("onModelRunBegin");

        $this->meow->triggerEvent("onModelRunEnd");
    }
}