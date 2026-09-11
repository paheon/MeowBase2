<?php
/**
 * Model.php - Base class for Router-resolved application models
 *
 * Subclasses receive MeowBase, PropertyCtrl, and ErrorCtrl. Default run() only
 * fires onModelRunBegin / onModelRunEnd. Controllers (not Router) construct and
 * run Models when needed.
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2\View
 */
namespace Paheon\MeowBase2\View;

use Paheon\MeowBase2\MeowBase;
use Paheon\MeowBase2\Trait\PropertyCtrl;
use Paheon\MeowBase2\Trait\ErrorCtrl;

class View {
    use PropertyCtrl;
    use ErrorCtrl;

    protected MeowBase $meow;

    public function __construct(MeowBase $meow) {
        $this->denyWrite = array_merge($this->denyWrite, [ 'meow' ]);
        $this->meow = $meow;
    }

    public function render():void {
        $this->meow->triggerEvent("onViewRenderBegin");

        $this->meow->triggerEvent("onViewRenderEnd");
    }
}