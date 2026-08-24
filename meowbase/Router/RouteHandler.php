<?php
/**
 * RouteHandler.php - Single routing strategy in the Router chain
 *
 * Implementations inspect Request and return a Model or null to try the next
 * handler. Router calls them in registration order; first non-null wins.
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2\Router
 */
namespace Paheon\MeowBase2\Router;

use Paheon\MeowBase2\MeowBase;
use Paheon\MeowBase2\Trait\PropertyCtrl;
use Paheon\MeowBase2\Trait\ErrorCtrl;
use Paheon\MeowBase2\Tools\Url;
use Paheon\MeowBase2\Model\Model;

abstract class RouteHandler {

    use PropertyCtrl;
    use ErrorCtrl;

    protected MeowBase  $meow;
    protected string    $hookPath;
    protected Url       $URL;

    public function __construct(MeowBase $meow, string $hookPath = '/') {
        $this->denyWrite = array_merge($this->denyWrite, [ 'meow', 'hookPath', 'URL' ]);
        $this->meow = $meow;
        $this->hookPath = ($hookPath) ? $hookPath : '/';
        $this->URL = new Url($hookPath);
        $this->useException = true;     // Use exception for route exception handling
    }

    public function __tostring():string {
        return $this->hookPath;
    }

    // Abstract class //
    abstract public function sitemap():array;

    abstract public function handleRoute():int|Model;
}