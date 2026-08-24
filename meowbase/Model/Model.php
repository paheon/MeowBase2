<?php
/**
 * Model.php
 * 
 * Abstract model class for all models.
 * 
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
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