<?php
/**
 * ProfilerTest.php - PHPUnit tests for in-memory Profiler
 *
 * Covers record() tags, duration math, and report output.
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2
 */
declare(strict_types=1);

require_once __DIR__ . '/../meowbase/Profiler/ProfilerInterface.php';
require_once __DIR__ . '/../meowbase/Profiler/Profiler.php';

use Paheon\MeowBase2\Profiler\Profiler;
use PHPUnit\Framework\TestCase;

final class ProfilerTest extends TestCase {

    protected function tearDown() : void {
        unset($GLOBALS['prgStartTime']);
        parent::tearDown();
    }

    public function testRecordDoesNothingWhenDisabled() : void {
        $profiler = new Profiler(false);
        $profiler->record('should_not_be_recorded', 'db');

        $report = $profiler->report();

        self::assertStringContainsString('Group: all', $report);
        self::assertStringNotContainsString('Group: db', $report);
        self::assertStringNotContainsString('should_not_be_recorded', $report);
    }

    public function testRecordAddsGroupAndEntryWhenEnabled() : void {
        $profiler = new Profiler(true);
        $profiler->record('db_query', 'db');

        $report = $profiler->report();

        self::assertStringContainsString('Group: db', $report);
        self::assertStringContainsString('db_query', $report);
    }

    public function testSetGroupAndResetGroupAffectDefaultTargetGroup() : void {
        $profiler = new Profiler(true);
        $profiler->setGroup('api');
        $profiler->record('request_started', null);
        $profiler->resetGroup();
        $profiler->record('request_finished', null);

        $report = $profiler->report();

        self::assertStringContainsString('Group: api', $report);
        self::assertStringContainsString('request_started', $report);
        self::assertStringContainsString('Group: all', $report);
        self::assertStringContainsString('request_finished', $report);
    }

    public function testReportIncludesProgramStartWhenProvidedByGlobal() : void {
        $GLOBALS['prgStartTime'] = 999.1000;
        $profiler = new Profiler(false);

        $report = $profiler->report();

        self::assertStringContainsString('Application Initialization', $report);
    }

    public function testReportCanBeGeneratedInWebLayout() : void {
        $profiler = new Profiler(true);
        $profiler->record('rendered', 'web');

        $report = $profiler->report(true);

        self::assertStringContainsString('<br />', $report);
        self::assertStringContainsString('Group: web', $report);
    }

    public function testReportCalculatesDurationAndRatioAccuratelyForForcedTime() : void {
        $profiler = new Profiler(true);
        $profiler->record('step_one', 'calc', 1000.00);
        $profiler->record('step_two', 'calc', 1000.25);

        $report = $profiler->report();

        self::assertStringContainsString('Group: calc', $report);
        self::assertStringContainsString('step_one', $report);
        self::assertStringContainsString('step_two', $report);
        self::assertStringContainsString('duration=0.2500s', $report);
        self::assertStringContainsString('ratio=100.00%', $report);
        self::assertStringContainsString('Total duration=0.2500s', $report);
    }
}
