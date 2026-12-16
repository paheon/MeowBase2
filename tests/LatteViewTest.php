<?php
/**
 * LatteViewTest.php - PHPUnit tests for Latte template rendering
 *
 * Covers shared data, layouts, includes, escaping, filters, and rejected names.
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
use Paheon\MeowBase2\View\LatteView;
use PHPUnit\Framework\TestCase;

final class LatteViewTest extends TestCase {

    private string $dir;
    private string $cache;

    protected function setUp(): void {
        $this->dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'meow-latte-view-' . uniqid('', true);
        $this->cache = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'meow-latte-cache-' . uniqid('', true);
        mkdir($this->dir);
        file_put_contents($this->dir . '/home.latte', '<h1>{$title}</h1>');
        file_put_contents(
            $this->dir . '/page.latte',
            "{layout 'layout.latte'}\n{block content}<p>{\$title}</p>{include 'bit.latte', note: \$note}{/block}\n"
        );
        file_put_contents($this->dir . '/layout.latte', '<main>{block content}{/block}</main>');
        file_put_contents($this->dir . '/bit.latte', '<small>{$note}</small>');
        file_put_contents($this->dir . '/shout.latte', '{$title|shout}');
    }

    protected function tearDown(): void {
        $this->removeTree($this->dir);
        $this->removeTree($this->cache);
    }

    public function testRenderUsesSharedAndCallData(): void {
        $view = new LatteView($this->meow(), $this->dir, $this->cache);
        $view->assign('title', 'Hello');
        $view->assign(['extra' => 'x']);

        self::assertSame('<h1>Hello</h1>', $view->render([], 'home'));
        self::assertSame('<h1>Ada</h1>', $view->render(['title' => 'Ada'], 'home.latte'));
    }

    public function testLayoutIncludeAndEscaping(): void {
        $view = new LatteView($this->meow(), $this->dir, $this->cache);

        $html = $view->render(['title' => 'Hi', 'note' => 'A&B'], 'page');

        self::assertSame('<main><p>Hi</p><small>A&amp;B</small></main>', $html);
    }

    public function testEngineFilter(): void {
        $view = new LatteView($this->meow(), $this->dir, $this->cache);
        $view->engine()->addFilter('shout', static fn (string $value): string => strtoupper($value));

        self::assertSame('HI', $view->render(['title' => 'hi'], 'shout'));
    }

    public function testMissingTemplateAndTraversalAreRejected(): void {
        $view = new LatteView($this->meow(), $this->dir, $this->cache);

        try {
            $view->render([], 'missing');
            self::fail('missing template should throw');
        } catch (\InvalidArgumentException $e) {
            self::assertSame(LatteView::ERR_NOT_FOUND, $e->getCode());
        }

        try {
            $view->render([], '../home');
            self::fail('traversal should throw');
        } catch (\InvalidArgumentException $e) {
            self::assertSame(LatteView::ERR_TEMPLATE, $e->getCode());
        }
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

        self::assertNull((new LatteView($meow, $this->dir, $this->cache))->render());
        self::assertSame(['begin', 'end'], $seen);
    }

    private function meow(): MeowBase {
        $container = new Container();
        return new MeowBase($container, $container->get(Config::class), [], false);
    }

    private function removeTree(string $dir): void {
        if (!is_dir($dir)) {
            return;
        }
        $items = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($items as $item) {
            if ($item->isDir()) {
                rmdir($item->getPathname());
            } else {
                unlink($item->getPathname());
            }
        }
        rmdir($dir);
    }
}
