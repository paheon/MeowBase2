<?php
/**
 * ProfilerFileTest.php - PHPUnit tests for ProfilerFile
 *
 * Covers record append and report files under a temp profiler path.
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2
 */
declare(strict_types=1);

require_once __DIR__ . '/../meowbase/Profiler/ProfilerInterface.php';
require_once __DIR__ . '/../meowbase/Profiler/Profiler.php';
require_once __DIR__ . '/../meowbase/Profiler/ProfilerFile.php';

use Paheon\MeowBase2\Profiler\Profiler;
use Paheon\MeowBase2\Profiler\ProfilerFile;
use PHPUnit\Framework\TestCase;

final class ProfilerFileTest extends TestCase {

    private string $recordFile;
    private string $reportFile;

    protected function setUp() : void {
        parent::setUp();
        $suffix = uniqid('profiler-file-', true);
        $baseDir = sys_get_temp_dir();
        $this->recordFile = $baseDir . DIRECTORY_SEPARATOR . $suffix . '.record.log';
        $this->reportFile = $baseDir . DIRECTORY_SEPARATOR . $suffix . '.report.log';
    }

    protected function tearDown() : void {
        unset($GLOBALS['prgStartTime']);
        @unlink($this->recordFile);
        @unlink($this->reportFile);
        @unlink($this->reportFile . '.tmp1');
        @unlink($this->reportFile . '.tmp2');
        parent::tearDown();
    }

    public function testRecordDoesNothingWhenDisabled() : void {
        $profiler = new ProfilerFile($this->recordFile, $this->reportFile, false);
        $profiler->record('should_not_be_recorded', 'db');

        $report = $profiler->report();

        self::assertStringContainsString('Group: all', $report);
        self::assertStringNotContainsString('Group: db', $report);
        self::assertStringNotContainsString('should_not_be_recorded', $report);
    }

    public function testRecordAddsGroupAndEntryWhenEnabled() : void {
        $profiler = new ProfilerFile($this->recordFile, $this->reportFile, true);
        $profiler->record('db_query', 'db');

        $report = $profiler->report();

        self::assertStringContainsString('Group: db', $report);
        self::assertStringContainsString('db_query', $report);
    }

    public function testSetGroupAndResetGroupAffectDefaultTargetGroup() : void {
        $profiler = new ProfilerFile($this->recordFile, $this->reportFile, true);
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
        $profiler = new ProfilerFile($this->recordFile, $this->reportFile, false);

        $report = $profiler->report();

        self::assertStringContainsString('Initialization', $report);
    }

    public function testReportCanBeGeneratedInWebLayout() : void {
        $profiler = new ProfilerFile($this->recordFile, $this->reportFile, true);
        $profiler->record('rendered', 'web');

        $report = $profiler->report(true);

        self::assertStringContainsString('<br />', $report);
        self::assertStringContainsString('Group: web', $report);
    }

    public function testReportCalculatesDurationAndRatioAccuratelyForForcedTime() : void {
        $profiler = new ProfilerFile($this->recordFile, $this->reportFile, true);
        $profiler->record('step_one', 'calc', 1000.0000);
        $profiler->record('step_two', 'calc', 1000.25);

        $report = $profiler->report();

        self::assertStringContainsString('Group: calc', $report);
        self::assertStringContainsString('step_one', $report);
        self::assertStringContainsString('step_two', $report);
        self::assertStringContainsString('duration=0.2500s', $report);
        self::assertStringContainsString('ratio=100.00%', $report);
        self::assertStringContainsString('Total duration=0.2500s', $report);
    }

    public function testReportPlacesDetailLinesUnderEachGroupHeader() : void {
        $profiler = new ProfilerFile($this->recordFile, $this->reportFile, true, false);
        $profiler->record('step_one', 'calc', 1000.00);
        $profiler->record('step_two', 'calc', 1000.25);

        $report = $profiler->report(false);
        $calcBlock = self::extractGroupBlock($report, 'calc');

        $groupPos = strpos($calcBlock, "Group: calc\n");
        $summaryPos = strpos($calcBlock, 'Tag amount = 2');
        $stepPos = strpos($calcBlock, 'step_one');

        self::assertNotFalse($groupPos);
        self::assertNotFalse($summaryPos);
        self::assertNotFalse($stepPos);
        self::assertGreaterThan($groupPos, $stepPos, 'detail lines must appear after Group header');
        self::assertLessThan($summaryPos, $stepPos, 'detail lines must appear before group summary');
    }

    public function testConstructorPreservesApplicationInitializationTimestamp() : void {
        $GLOBALS['prgStartTime'] = 999.1000;
        $profiler = new ProfilerFile($this->recordFile, $this->reportFile, false, true);

        $report = $profiler->report(false);

        self::assertStringContainsString('Application Initialization', $report);
        self::assertStringContainsString('time=999.1000s', $report);
        self::assertMatchesRegularExpression(
            '/Application Initialization:.*duration=0\.0000s/',
            $report
        );
    }

    public function testReportMatchesProfilerForForcedTimeline() : void {
        $mem = new Profiler(true, false);
        $mem->record('step_one', 'calc', 1000.00);
        $mem->record('step_two', 'calc', 1000.25);
        $memReport = $mem->report(false);

        $file = new ProfilerFile($this->recordFile, $this->reportFile, true, false);
        $file->record('step_one', 'calc', 1000.00);
        $file->record('step_two', 'calc', 1000.25);
        $fileReport = $file->report(false);

        self::assertStringContainsString('Group: calc', $fileReport);
        self::assertStringContainsString('duration=0.2500s', $fileReport);
        self::assertStringContainsString('ratio=100.00%', $fileReport);
        self::assertStringContainsString('Total duration=0.2500s', $fileReport);

        // Detail lines for calc group must sit between header and summary (same layout as Profiler)
        $memCalc = self::extractGroupBlock($memReport, 'calc');
        $fileCalc = self::extractGroupBlock($fileReport, 'calc');
        self::assertStringContainsString('step_one', $fileCalc);
        self::assertStringContainsString('step_two', $fileCalc);
        self::assertStringContainsString('duration=0.2500s', $memCalc);
        self::assertStringContainsString('duration=0.2500s', $fileCalc);
    }

    private static function extractGroupBlock(string $report, string $group) : string {
        $start = strpos($report, "Group: {$group}\n");
        self::assertNotFalse($start);
        $rest = substr($report, $start);
        $next = strpos($rest, "\nGroup: ", 1);
        if ($next === false) {
            $next = strpos($rest, "\n\n", 1);
        }
        return $next === false ? $rest : substr($rest, 0, $next);
    }
}
