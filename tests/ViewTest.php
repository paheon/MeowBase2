<?php
/**
 * ViewTest.php - PHPUnit tests for PHP template rendering
 *
 * Covers shared data, layouts, partials, escaping, and rejected template names.
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2
 */
declare(strict_types=1);

use Paheon\MeowBase2\Config;
use Paheon\MeowBase2\Container;
use Paheon\MeowBase2\MeowBase;
use Paheon\MeowBase2\View\View;
use PHPUnit\Framework\TestCase;

final class ViewTest extends TestCase {

    private string $dir;

    protected function setUp(): void {
        $this->dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'meow-view-' . uniqid('', true);
        mkdir($this->dir);
        file_put_contents($this->dir . '/home.php', '<h1><?= $this->e($title) ?></h1>');
        file_put_contents($this->dir . '/page.php', "<?php \$this->layout('layout'); ?>\n<p><?= \$this->e(\$title) ?></p>\n<?= \$this->partial('bit', ['note' => \$note]) ?>");
        file_put_contents($this->dir . '/layout.php', "<main><?= \$content ?></main>");
        file_put_contents($this->dir . '/bit.php', '<small><?= $this->e($note) ?></small>');
    }

    protected function tearDown(): void {
        foreach (glob($this->dir . '/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->dir);
    }

    public function testRenderUsesSharedAndCallData(): void {
        $view = new View($this->meow(), $this->dir);
        $view->assign('title', 'Hello');
        $view->assign(['extra' => 'x']);

        self::assertSame('<h1>Hello</h1>', $view->render([], 'home'));
        self::assertSame('<h1>Ada</h1>', $view->render(['title' => 'Ada'], 'home'));
    }

    public function testLayoutAndPartial(): void {
        $view = new View($this->meow(), $this->dir);

        $html = $view->render(['title' => 'Hi', 'note' => 'A&B'], 'page');

        self::assertSame("<main><p>Hi</p>\n<small>A&amp;B</small></main>", $html);
    }

    public function testMissingTemplateAndTraversalAreRejected(): void {
        $view = new View($this->meow(), $this->dir);

        try {
            $view->render([], 'missing');
            self::fail('missing template should throw');
        } catch (\InvalidArgumentException $e) {
            self::assertSame(View::ERR_NOT_FOUND, $e->getCode());
        }

        $this->expectException(\InvalidArgumentException::class);
        $view->render([], '../home');
    }

    public function testRenderWithoutATemplateReturnsNullAndFiresEvents(): void {
        $meow = $this->meow();
        $seen = [];
        $meow->registerEvent('onViewRenderBegin', static function () use (&$seen): void {
            $seen[] = 'begin';
        });
        $meow->registerEvent('onViewRenderEnd', static function () use (&$seen): void {
            $seen[] = 'end';
        });

        self::assertNull((new View($meow, $this->dir))->render());
        self::assertSame(['begin', 'end'], $seen);
    }

    private function meow(): MeowBase {
        $container = new Container();
        return new MeowBase($container, $container->get(Config::class), [], false);
    }
}
