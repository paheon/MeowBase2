<?php
/**
 * ControllerInterface.php - Controller interface
 *
 * 
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2\CachedDB
 */
namespace Paheon\MeowBase2\Controller;

use Paheon\MeowBase2\HTML\Response;

interface ControllerInterface {

    const CACHE_TAG = 'meow_controller';

    public function run(): ?Response;

}
