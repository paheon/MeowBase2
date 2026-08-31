<?php
/**
 * QueueStatusMonitorTest.php - PHPUnit tests for QueueStatusMonitor / inspect
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2
 */
declare(strict_types=1);

use Paheon\MeowBase2\Container;
use Paheon\MeowBase2\MeowBase;
use Paheon\MeowBase2\Queue\QueueEnvelope;
use Paheon\MeowBase2\Queue\QueueStatusMonitor;
use Paheon\MeowBase2\Queue\Transport\FileQueueTransport;
use Paheon\MeowBase2\Queue\Transport\MemoryQueueTransport;
use Paheon\MeowBase2\Queue\Transport\QueueTransportInterface;
use PHPUnit\Framework\TestCase;

final class QueueStatusMonitorTest extends TestCase {

    public function testFileInspectCountsPendingProcessingFailed(): void {
        $root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'meow-qstat-' . bin2hex(random_bytes(4));
        $transport = new FileQueueTransport($root);
        $transport->init();

        $pending = new QueueEnvelope('aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee', 'demo.job', 'test', ['x' => 1]);
        $transport->dispatch($pending);
        $processing = $transport->receive(QueueTransportInterface::CHANNEL_REQUEST);
        self::assertNotNull($processing);

        $failEnv = new QueueEnvelope('ffffffff-bbbb-4ccc-8ddd-eeeeeeeeeeee', 'demo.fail', 'test', ['y' => 2]);
        $transport->dispatch($failEnv);
        $claimed = $transport->receive(QueueTransportInterface::CHANNEL_REQUEST);
        self::assertNotNull($claimed);
        $transport->fail($claimed, 'boom');

        $info = $transport->inspect();
        self::assertTrue($info['reachable']);
        self::assertSame(0, $info['pending']);
        self::assertSame(1, $info['processing']);
        self::assertSame(1, $info['failed']);
        self::assertSame('boom', $info['recentFailed'][0]['error'] ?? null);

        $this->removeTree($root);
    }

    public function testMemoryInspectReportsInProcessNote(): void {
        $transport = new MemoryQueueTransport();
        $env = new QueueEnvelope('11111111-bbbb-4ccc-8ddd-eeeeeeeeeeee', 'demo.job', 'test', []);
        $transport->dispatch($env);
        $info = $transport->inspect();
        self::assertSame(1, $info['pending']);
        self::assertSame(0, $info['processing']);
        self::assertStringContainsString('in-process', (string)$info['note']);
    }

    public function testCollectIncludesMemoryNaForRemoteCli(): void {
        $container = new Container();
        $meow = $container->get(MeowBase::class);
        $monitor = new QueueStatusMonitor();
        $report = $monitor->collect($meow, ['type' => 'memory']);

        self::assertArrayHasKey('memory', $report['drivers']);
        self::assertFalse($report['drivers']['memory']['reachable']);
        self::assertNull($report['drivers']['memory']['pending']);
        self::assertStringContainsString('N/A', (string)$report['drivers']['memory']['note']);

        $text = $monitor->formatText($report);
        self::assertStringContainsString('[memory]', $text);
        $json = $monitor->formatJson($report);
        self::assertStringContainsString('"drivers"', $json);
    }

    public function testCollectFileDriverFromTempConfig(): void {
        $root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'meow-qstat-cfg-' . bin2hex(random_bytes(4));
        $container = new Container();
        $meow = $container->get(MeowBase::class);
        $meow->config->data['Queue']['driver'] = 'file';
        $meow->config->data['Queue']['driverList']['file']['path'] = $root;

        $transport = new FileQueueTransport($root);
        $transport->init();
        $transport->dispatch(new QueueEnvelope(
            '22222222-bbbb-4ccc-8ddd-eeeeeeeeeeee',
            'demo.job',
            'test',
            []
        ));

        $monitor = new QueueStatusMonitor();
        $report = $monitor->collect($meow, ['type' => 'file']);
        self::assertTrue($report['drivers']['file']['reachable']);
        self::assertSame(1, $report['drivers']['file']['pending']);

        $this->removeTree($root);
    }

    private function removeTree(string $dir): void {
        if (!is_dir($dir)) {
            return;
        }
        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($it as $file) {
            $path = $file->getPathname();
            $file->isDir() ? @rmdir($path) : @unlink($path);
        }
        @rmdir($dir);
    }
}
