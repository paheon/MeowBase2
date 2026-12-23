<?php
/**
 * cli-app.php - Sample CLI application
 *
 * Boots MeowBase without web objects, reads the command name from argv, and
 * writes the result to stdout. It does not call Response::send() or webRun().
 * A CLI program chooses its own output and exit code.
 *
 * Usage:
 *   php example/cli-app.php
 *   php example/cli-app.php status
 *   php example/cli-app.php notes
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2
 */
declare(strict_types=1);

use Paheon\MeowBase2\Container;
use Paheon\MeowBase2\DataSource\Adapter\FileSourceAdapter;
use Paheon\MeowBase2\DataSource\DataSource;
use Paheon\MeowBase2\MeowBase;
use Paheon\MeowBase2\Model\Model;

require_once dirname(__DIR__) . '/vendor/autoload.php';

$container = new Container();
$meow = $container->get(MeowBase::class);

$command = $argv[1] ?? 'help';

switch ($command) {
    case 'status':
        fwrite(STDOUT, "webAccess=" . ($meow->webAccess ? '1' : '0') . PHP_EOL);
        fwrite(STDOUT, "request=" . ($meow->request === null ? 'null' : 'set') . PHP_EOL);
        exit(0);

    case 'notes':
        $path = MEOWBASE_DATA_PATH . '/tmp/sample-notes.json';
        if (!is_file($path)) {
            fwrite(STDOUT, "No notes file yet. Open /notes in the sample web app first." . PHP_EOL);
            exit(0);
        }
        $model = new Model($meow, new DataSource($meow, new FileSourceAdapter($path, FileSourceAdapter::JSON)));
        foreach ($model->select() as $row) {
            fwrite(STDOUT, ($row['id'] ?? '') . "\t" . ($row['title'] ?? '') . PHP_EOL);
        }
        exit(0);

    case 'help':
        fwrite(STDOUT, "Commands: help, status, notes" . PHP_EOL);
        exit(0);

    default:
        fwrite(STDERR, "Unknown command: {$command}" . PHP_EOL);
        exit(1);
}
