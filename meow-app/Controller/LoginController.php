<?php
/**
 * LoginController.php - Sample login form
 *
 * GET shows the form. POST checks the CSRF token, then asks UserManager to log in
 * when a user DataSource can be built. A missing database shows the error on the form.
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2\App\Controller
 */
namespace Paheon\MeowBase2\App\Controller;

use Paheon\MeowBase2\Cache\Cache;
use Paheon\MeowBase2\CachedDB\CachedDBFactory;
use Paheon\MeowBase2\Controller\Controller;
use Paheon\MeowBase2\DataSource\Adapter\CachedDBSourceAdapter;
use Paheon\MeowBase2\DataSource\DataSource;
use Paheon\MeowBase2\HTML\Response;
use Paheon\MeowBase2\UserCtrl\User;
use Paheon\MeowBase2\UserCtrl\UserManager;
use RuntimeException;
use Throwable;

class LoginController extends Controller {

    /**
     * Shows the login form.
     *
     * @return Response HTML response.
     */
    public function show(): Response {
        return $this->page('', '');
    }

    /**
     * Checks CSRF, reads the posted login name and password, and calls UserManager::login().
     *
     * @return Response HTML response with the result or the form error.
     */
    public function submit(): Response {
        if (!$this->csrfValid()) {
            return $this->page('The form token is missing or expired.', '');
        }
        $request = $this->request();
        $loginName = trim((string) ($request?->getPost('loginName', '') ?? ''));
        $password = (string) ($request?->getPost('password', '') ?? '');
        if ($loginName === '' || $password === '') {
            return $this->page('Login name and password are required.', '');
        }
        try {
            $users = $this->userManager();
            if ($users->login($loginName, $password)) {
                return $this->page('', $loginName);
            }
            return $this->page('Login failed.', '');
        } catch (Throwable $e) {
            return $this->page('Login backend is not available: ' . $e->getMessage(), '');
        }
    }

    /**
     * Renders the login view.
     *
     * @param string $error Message shown above the form.
     * @param string $loginName Name shown after a successful login.
     * @return Response HTML response.
     */
    private function page(string $error, string $loginName): Response {
        return $this->render([
            'title' => 'Login',
            'error' => $error,
            'loginName' => $loginName,
            'csrf' => $this->csrfField(),
        ], 'login');
    }

    /**
     * Builds a UserManager from the configured CachedDB user table.
     *
     * @return UserManager Login facade for the system profile.
     */
    private function userManager(): UserManager {
        $cache = $this->meow->getCache();
        if (!$cache instanceof Cache) {
            throw new RuntimeException('Cache is not available.');
        }
        $db = CachedDBFactory::createFromConfig($this->meow->config, $cache, $this->meow->log);
        $source = new DataSource($this->meow, new CachedDBSourceAdapter($db));
        $user = new User($this->meow, $source);
        return new UserManager($this->meow, $user);
    }
}
