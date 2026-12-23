<?php
/**
 * ControllerTest.php - PHPUnit tests for the MVC controller base
 *
 * Covers route params, model and view injection, render/json/redirect, and run().
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2
 */
declare(strict_types=1);

use Paheon\MeowBase2\Config;
use Paheon\MeowBase2\Container;
use Paheon\MeowBase2\Controller\Controller;
use Paheon\MeowBase2\DataSource\Adapter\ArraySourceAdapter;
use Paheon\MeowBase2\DataSource\DataSource;
use Paheon\MeowBase2\HTML\Response;
use Paheon\MeowBase2\MeowBase;
use Paheon\MeowBase2\Model\Model;
use Paheon\MeowBase2\View\ViewInterface;
use PHPUnit\Framework\TestCase;

final class ControllerTest extends TestCase {

    public function testParamReadsTheLatestHop(): void {
        $controller = new Controller($this->meow(), [
            ['params' => ['id' => '1']],
            ['params' => ['id' => '9', 'slug' => 'hi']],
        ]);

        self::assertSame('9', $controller->param('id'));
        self::assertSame('hi', $controller->param('slug'));
        self::assertSame('x', $controller->param('missing', 'x'));
        self::assertNull($controller->request());
    }

    public function testRenderUsesTheInjectedView(): void {
        $controller = new Controller($this->meow());
        $view = new ControllerStubView();
        $controller->setView($view);

        $response = $controller->render(['title' => 'Hello'], 'home');

        self::assertSame(['title' => 'Hello'], $view->lastData);
        self::assertSame('home', $view->lastTemplate);
        self::assertSame('<p>Hello</p>', $response->content);
    }

    public function testJsonAndRedirectSetTheResponse(): void {
        $controller = new Controller($this->meow());

        $json = $controller->json(['ok' => true], 201);
        self::assertSame(Response::TYPE_JSON_ENCODE, $json->outputType);
        self::assertSame(['ok' => true], $json->content);
        self::assertSame(201, $json->statusCode);

        $redirect = $controller->redirect('/login');
        self::assertSame(Response::TYPE_REDIRECT, $redirect->outputType);
        self::assertSame('/login', $redirect->content);
        self::assertSame(302, $redirect->statusCode);
    }

    public function testModelMustBeSetBeforeUse(): void {
        $controller = new Controller($this->meow());

        $this->expectException(\InvalidArgumentException::class);
        $controller->model();
    }

    public function testSetModelIsReturned(): void {
        $meow = $this->meow();
        $controller = new Controller($meow);
        $model = new Model($meow, new DataSource($meow, new ArraySourceAdapter([])));

        $controller->setModel($model);

        self::assertSame($model, $controller->model());
    }

    public function testCsrfTokenMatchesThePostedField(): void {
        $controller = new Controller($this->meow());
        $token = $controller->csrfToken();
        $_POST['_csrf'] = $token;

        self::assertNotSame('', $token);
        self::assertStringContainsString('name="_csrf"', $controller->csrfField());
        self::assertTrue($controller->csrfValid());

        $_POST['_csrf'] = 'other';
        self::assertFalse($controller->csrfValid());
        unset($_POST['_csrf']);
    }

    public function testRunFiresControllerEvents(): void {
        $meow = $this->meow();
        $seen = [];
        $meow->registerEvent('onControllerRunBegin', static function () use (&$seen): void {
            $seen[] = 'begin';
        });
        $meow->registerEvent('onControllerRunEnd', static function () use (&$seen): void {
            $seen[] = 'end';
        });
        $controller = new Controller($meow);
        $controller->setView(new ControllerStubView());

        $response = $controller->run();

        self::assertSame(['begin', 'end'], $seen);
        self::assertInstanceOf(Response::class, $response);
    }

    private function meow(): MeowBase {
        $container = new Container();
        return new MeowBase($container, $container->get(Config::class), [], false);
    }
}

final class ControllerStubView implements ViewInterface {

    /** @var array<string, mixed> */
    public array $lastData = [];

    public ?string $lastTemplate = null;

    public function render(array $data = [], ?string $template = null): ?string {
        $this->lastData = $data;
        $this->lastTemplate = $template;
        return '<p>' . (string) ($data['title'] ?? '') . '</p>';
    }
}
