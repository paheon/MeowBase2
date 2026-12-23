<?php
/**
 * NoteController.php - Sample notes application
 *
 * Stores notes in a JSON file under meow-data/tmp so the sample runs without a database.
 * POST checks the CSRF token before a note is added.
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2\App\Controller
 */
namespace Paheon\MeowBase2\App\Controller;

use Paheon\MeowBase2\Controller\Controller;
use Paheon\MeowBase2\DataSource\Adapter\FileSourceAdapter;
use Paheon\MeowBase2\DataSource\DataSource;
use Paheon\MeowBase2\HTML\Response;
use Paheon\MeowBase2\Model\Model;

class NoteController extends Controller {

    /**
     * Lists notes and shows the add form.
     *
     * @return Response HTML response.
     */
    public function index(): Response {
        return $this->page('');
    }

    /**
     * Adds one note after the CSRF token matches.
     *
     * @return Response HTML response.
     */
    public function add(): Response {
        if (!$this->csrfValid()) {
            return $this->page('The form token is missing or expired.');
        }
        $title = trim((string) ($this->request()?->getPost('title', '') ?? ''));
        if ($title === '') {
            return $this->page('A note title is required.');
        }
        $model = $this->notes();
        $rows = $model->select();
        $next = 1;
        foreach ($rows as $row) {
            $next = max($next, (int) ($row['id'] ?? 0) + 1);
        }
        $model->insert(['id' => $next, 'title' => $title]);
        return $this->redirect('/notes');
    }

    /**
     * Returns the note list as JSON.
     *
     * @return Response JSON response.
     */
    public function apiList(): Response {
        return $this->json(['notes' => $this->notes()->select()]);
    }

    /**
     * Adds a note from a JSON body and returns the stored list.
     *
     * @return Response JSON response.
     */
    public function apiAdd(): Response {
        $title = trim((string) ($this->request()?->input('title', '') ?? ''));
        if ($title === '') {
            return $this->json(['error' => 'title_required'], 400);
        }
        $model = $this->notes();
        $rows = $model->select();
        $next = 1;
        foreach ($rows as $row) {
            $next = max($next, (int) ($row['id'] ?? 0) + 1);
        }
        $model->insert(['id' => $next, 'title' => $title]);
        return $this->json(['notes' => $model->select()], 201);
    }

    /**
     * Renders the notes page.
     *
     * @param string $error Message shown above the list.
     * @return Response HTML response.
     */
    private function page(string $error): Response {
        return $this->render([
            'title' => 'Notes',
            'error' => $error,
            'notes' => $this->notes()->select(),
            'csrf' => $this->csrfField(),
        ], 'notes');
    }

    /**
     * Returns the notes model, creating the JSON file store on first use.
     *
     * @return Model Notes model.
     */
    private function notes(): Model {
        $dir = MEOWBASE_DATA_PATH . '/tmp';
        if (!is_dir($dir)) {
            mkdir($dir, 0777, true);
        }
        $path = $dir . '/sample-notes.json';
        if (!is_file($path)) {
            file_put_contents($path, "[]\n");
        }
        $source = new DataSource($this->meow, new FileSourceAdapter($path, FileSourceAdapter::JSON));
        $model = new Model($this->meow, $source);
        $this->setModel($model, 'notes');
        return $model;
    }
}
