<?php

declare(strict_types=1);

namespace MuhammadSadeeq\LaravelUpgradesRector\Tests\Upgrade\Orchestrator;

use InvalidArgumentException;
use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Journal\StateStore;
use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Orchestrator\StepExecutionResult;
use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Orchestrator\UpgradeObserver;
use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Orchestrator\UpgradePlan;
use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Orchestrator\UpgradeRunner;
use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Report\UpgradeReportGenerator;
use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Step\StepInterface;
use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Step\StepResult;
use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Step\UpgradeContext;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class UpgradeRunnerTest extends TestCase
{
    private string $workingDirectory;

    protected function setUp(): void
    {
        $this->workingDirectory = sys_get_temp_dir().'/laravel-upgrade-runner-'.bin2hex(random_bytes(5));
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->workingDirectory);
    }

    public function test_multi_major_run_is_strictly_ordered_and_context_is_transition_specific(): void
    {
        $steps = $this->steps();
        $observer = new RecordingObserver;
        $runner = new UpgradeRunner(new StateStore($this->workingDirectory), $steps, $observer);

        $result = $runner->run(new UpgradePlan(10, 13), ['constraintPolicy' => 'widen']);

        self::assertTrue($result->success);
        self::assertSame(['10->11', '11->12', '12->13'], $result->completedTransitions);
        self::assertSame(27, count($result->stepResults));

        foreach ($result->stepResults as $index => $stepResult) {
            $expectedStep = UpgradePlan::canonicalStepNames()[$index % 9];
            $expectedFrom = 10 + intdiv($index, 9);

            self::assertSame($expectedStep, $stepResult->step);
            self::assertSame($expectedFrom, $stepResult->fromMajor);
            self::assertSame($expectedFrom + 1, $stepResult->toMajor);
        }

        self::assertSame(27, count($observer->completed));
        self::assertSame([10, 11, 12], array_values(array_unique(array_map(
            static fn (array $context): int => $context['from'],
            $observer->started,
        ))));
        self::assertSame('widen', $steps[0]->contexts[0]['options']['constraintPolicy']);
    }

    public function test_from_step_applies_only_to_first_transition(): void
    {
        $steps = $this->steps();
        $result = (new UpgradeRunner(new StateStore($this->workingDirectory), $steps))
            ->run(new UpgradePlan(10, 12, false, 'code'));

        self::assertTrue($result->success);
        self::assertSame(18, count($result->stepResults));
        self::assertSame(['preflight', 'dependencies', 'install'], array_map(
            static fn (StepExecutionResult $execution): string => $execution->step,
            array_slice($result->stepResults, 0, 3),
        ));
        self::assertContainsOnlyInstancesOf(StepExecutionResult::class, $result->stepResults);

        foreach (array_slice($result->stepResults, 0, 3) as $execution) {
            self::assertTrue($execution->result->isSkipped());
        }

        self::assertSame('preflight', $result->stepResults[9]->step);
        self::assertTrue($result->stepResults[9]->result->isSkipped() === false);
        self::assertSame(1, $steps[0]->calls);
        self::assertSame(1, $steps[1]->calls);
        self::assertSame(1, $steps[2]->calls);
        self::assertSame(2, $steps[4]->calls);
        self::assertSame([10, 11], array_values(array_unique(array_map(
            static fn (array $context): int => $context['from'],
            $steps[4]->contexts,
        ))));
    }

    public function test_resume_at_a_later_transition_does_not_reapply_the_original_from_step(): void
    {
        $store = new StateStore($this->workingDirectory);
        $initialSteps = $this->steps('dependencies', failureFrom: 11);
        $initial = (new UpgradeRunner($store, $initialSteps))->run(
            new UpgradePlan(10, 13, false, 'code'),
        );

        self::assertTrue($initial->isFailure());
        self::assertSame('11->12', $initial->failedTransition);
        $state = $store->load();
        self::assertIsArray($state);
        self::assertSame('10->11', $state['fromStepTransition'] ?? null);
        self::assertSame(11, $state['currentMajor'] ?? null);

        $resumedSteps = $this->steps();
        $resumed = (new UpgradeRunner($store, $resumedSteps))->run(new UpgradePlan(11, 13));

        self::assertTrue($resumed->success);
        self::assertSame(['11->12', '12->13'], $resumed->completedTransitions);
        self::assertSame(1, $resumedSteps[0]->calls, 'completed preflight must not be rerun in the failed transition');
        self::assertSame(2, $resumedSteps[1]->calls, 'dependencies must be retried in the failed transition');
        self::assertSame(2, $resumedSteps[2]->calls, 'install must run in both later transitions');
    }

    public function test_global_skips_are_journaled_and_do_not_execute_steps(): void
    {
        $steps = $this->steps();
        $store = new StateStore($this->workingDirectory);
        $result = (new UpgradeRunner($store, $steps))->run(new UpgradePlan(10, 11, false, null, 'skeleton,commit'));

        self::assertTrue($result->success);
        self::assertTrue($result->stepResults[3]->result->isSkipped());
        self::assertTrue($result->stepResults[8]->result->isSkipped());
        self::assertSame(0, $steps[3]->calls);
        self::assertSame(0, $steps[8]->calls);
        self::assertNull($store->load());
    }

    public function test_failure_is_journaled_and_resume_reruns_only_the_failed_step(): void
    {
        $store = new StateStore($this->workingDirectory);
        $failingSteps = $this->steps('dependencies');
        $failed = (new UpgradeRunner($store, $failingSteps))->run(new UpgradePlan(10, 11));

        self::assertTrue($failed->isFailure());
        self::assertSame('dependencies', $failed->failedStep);
        self::assertSame('10->11', $failed->failedTransition);
        self::assertSame(3, $failed->exitCode);
        self::assertSame('dependencies failed', $failed->failureMessage);
        self::assertSame(1, $failingSteps[0]->calls);
        self::assertSame(1, $failingSteps[1]->calls);

        $state = $store->load();
        self::assertIsArray($state);
        self::assertSame('failed', $state['status']);
        self::assertSame('dependencies', $state['failedStep']);
        self::assertSame('dependencies', $store->firstIncompleteStep(new UpgradePlan(10, 11)));

        $resumedSteps = $this->steps();
        $resumed = (new UpgradeRunner($store, $resumedSteps))->run(new UpgradePlan(10, 11));

        self::assertTrue($resumed->success);
        self::assertSame(['10->11'], $resumed->completedTransitions);
        self::assertSame(0, $resumedSteps[0]->calls);
        self::assertSame(1, $resumedSteps[1]->calls);
        self::assertNull($store->load());
    }

    public function test_resume_at_a_later_transition_merges_stored_options_and_overrides(): void
    {
        $store = new StateStore($this->workingDirectory);
        $firstSteps = $this->steps(failureStep: 'code', failureFrom: 11);

        $failed = (new UpgradeRunner($store, $firstSteps))->run(
            new UpgradePlan(10, 13),
            [
                'composerBinary' => '/usr/local/bin/composer',
                'noTests' => false,
                'apiToken' => 'must-not-be-persisted',
            ],
        );

        self::assertTrue($failed->isFailure());
        self::assertSame('11->12', $failed->failedTransition);
        self::assertSame(['10->11'], $failed->completedTransitions);

        $state = $store->load();
        self::assertIsArray($state);
        self::assertSame(11, $state['currentMajor'] ?? null);
        self::assertSame('11->12', $state['currentTransition'] ?? null);
        $storedOptions = $state['options'] ?? null;
        self::assertIsArray($storedOptions);
        self::assertSame('/usr/local/bin/composer', $storedOptions['composerBinary'] ?? null);
        self::assertFalse($storedOptions['noTests'] ?? true);
        self::assertArrayNotHasKey('apiToken', $storedOptions);

        $resumedSteps = $this->steps();
        $resumed = (new UpgradeRunner($store, $resumedSteps))->run(
            new UpgradePlan(11, 13),
            ['noTests' => true],
        );

        self::assertTrue($resumed->success);
        self::assertSame(['11->12', '12->13'], $resumed->completedTransitions);
        self::assertNull($store->load());
        self::assertNotEmpty($resumedSteps[4]->contexts);
        self::assertSame(11, $resumedSteps[4]->contexts[0]['from']);
        self::assertSame('/usr/local/bin/composer', $resumedSteps[4]->contexts[0]['options']['composerBinary'] ?? null);
        self::assertTrue($resumedSteps[4]->contexts[0]['options']['noTests'] ?? false);
    }

    public function test_report_is_regenerated_after_each_step_and_retains_a_failed_attempt(): void
    {
        $store = new StateStore($this->workingDirectory);
        $report = new UpgradeReportGenerator;
        $failed = (new UpgradeRunner($store, $this->steps('dependencies'), null, null, $report))
            ->run(new UpgradePlan(10, 11));

        self::assertTrue($failed->isFailure());
        self::assertFileExists($this->workingDirectory.'/.laravel-upgrade/report.json');
        self::assertFileExists($this->workingDirectory.'/UPGRADE-REPORT.md');
        $contents = file_get_contents($this->workingDirectory.'/.laravel-upgrade/report.json');
        self::assertIsString($contents);
        $firstReport = json_decode($contents, true);
        self::assertIsArray($firstReport);
        $firstSteps = $firstReport['steps'] ?? null;
        self::assertIsArray($firstSteps);
        self::assertCount(2, $firstSteps);
        $firstFailedStep = $firstSteps[1] ?? null;
        self::assertIsArray($firstFailedStep);
        self::assertSame('failed', $firstFailedStep['status'] ?? null);

        $resumed = (new UpgradeRunner($store, $this->steps(), null, null, $report))
            ->run(new UpgradePlan(10, 11));

        self::assertTrue($resumed->success);
        $contents = file_get_contents($this->workingDirectory.'/.laravel-upgrade/report.json');
        self::assertIsString($contents);
        $finalReport = json_decode($contents, true);
        self::assertIsArray($finalReport);
        $finalSteps = $finalReport['steps'] ?? null;
        self::assertIsArray($finalSteps);
        self::assertCount(9, $finalSteps);
        $finalDependencyStep = $finalSteps[1] ?? null;
        self::assertIsArray($finalDependencyStep);
        self::assertSame('ok', $finalDependencyStep['status'] ?? null);
    }

    public function test_failed_step_changed_files_survive_a_resumed_failure_without_cross_step_attribution(): void
    {
        $store = new StateStore($this->workingDirectory);
        $steps = $this->steps();
        $steps[0] = new SequencedFailureStep('preflight', ['app/Preflight.php']);
        $steps[1] = new SequencedFailureStep(
            'dependencies',
            failureChangedFiles: [['composer.json'], []],
            failureData: [
                [
                    'processes' => [['command' => ['composer', 'update'], 'exitCode' => 3]],
                    'git' => ['commit' => 'abc1234'],
                    'findings' => [[
                        'id' => 'dependency-blocker',
                        'ruleId' => 'laravelUpgrade.dependencySolver',
                        'severity' => 'high',
                        'laravelVersion' => 11,
                        'message' => 'Dependency solver blocked the proposal.',
                        'action' => 'Resolve the dependency blocker.',
                        'guideUrl' => 'https://getcomposer.org/doc/03-cli.md#prohibits',
                    ]],
                ],
                [
                    'processes' => [['command' => ['composer', 'update'], 'exitCode' => 3, 'output' => 'retry']],
                ],
            ],
        );
        $report = new UpgradeReportGenerator;

        $initial = (new UpgradeRunner($store, $steps, null, null, $report))->run(new UpgradePlan(10, 11));

        self::assertTrue($initial->isFailure());
        self::assertSame(3, $initial->exitCode);
        $initialState = $store->load();
        self::assertIsArray($initialState);
        self::assertSame(['app/Preflight.php', 'composer.json'], $initialState['changedFiles'] ?? null);
        self::assertSame(['composer.json'], $initialState['failedStepChangedFiles'] ?? null);

        $resumed = (new UpgradeRunner($store, $steps, null, null, $report))->run(new UpgradePlan(10, 11));

        self::assertTrue($resumed->isFailure());
        self::assertSame(3, $resumed->exitCode);
        $finalState = $store->load();
        self::assertIsArray($finalState);
        self::assertSame(['app/Preflight.php', 'composer.json'], $finalState['changedFiles'] ?? null);
        self::assertSame(['composer.json'], $finalState['failedStepChangedFiles'] ?? null);

        $contents = file_get_contents($this->workingDirectory.'/.laravel-upgrade/report.json');
        self::assertIsString($contents);
        $finalReport = json_decode($contents, true);
        self::assertIsArray($finalReport);
        $dependencyStep = null;
        $reportSteps = $finalReport['steps'] ?? [];
        self::assertIsArray($reportSteps);

        foreach ($reportSteps as $step) {
            if (is_array($step) && ($step['name'] ?? null) === 'dependencies') {
                $dependencyStep = $step;
                break;
            }
        }

        self::assertIsArray($dependencyStep);
        self::assertSame(['composer.json'], $dependencyStep['changedFiles'] ?? null);
        self::assertNotContains('app/Preflight.php', $dependencyStep['changedFiles'] ?? []);
        self::assertSame('abc1234', $dependencyStep['commit'] ?? null);
        $dependencyData = $dependencyStep['data'] ?? [];
        self::assertIsArray($dependencyData);
        $processes = $dependencyData['processes'] ?? [];
        self::assertIsArray($processes);
        self::assertCount(2, $processes);
        $findings = $dependencyData['findings'] ?? [];
        self::assertIsArray($findings);
        $finding = $findings[0] ?? [];
        self::assertIsArray($finding);
        self::assertSame('dependency-blocker', $finding['id'] ?? null);
    }

    public function test_failed_step_recovery_metadata_survives_a_successful_resume_as_historical_evidence(): void
    {
        $store = new StateStore($this->workingDirectory);
        $steps = $this->steps();
        $steps[0] = new SequencedFailureStep('preflight', ['app/Preflight.php']);
        $steps[1] = new SequencedFailureStep(
            'dependencies',
            failureChangedFiles: [['composer.json']],
            failureData: [[
                'processes' => [['command' => ['composer', 'update'], 'exitCode' => 3]],
                'git' => ['commit' => 'abc1234'],
                'findings' => [[
                    'id' => 'dependency-blocker',
                    'ruleId' => 'laravelUpgrade.dependencySolver',
                    'severity' => 'high',
                    'laravelVersion' => 11,
                    'message' => 'Dependency solver blocked the proposal.',
                    'action' => 'Resolve the dependency blocker.',
                    'guideUrl' => 'https://getcomposer.org/doc/03-cli.md#prohibits',
                ]],
            ]],
            successData: [[], [
                'processes' => [['command' => ['composer', 'update'], 'exitCode' => 0, 'output' => 'resolved']],
            ]],
        );
        $report = new UpgradeReportGenerator;

        $initial = (new UpgradeRunner($store, $steps, null, null, $report))->run(new UpgradePlan(10, 11));
        self::assertTrue($initial->isFailure());

        $resumed = (new UpgradeRunner($store, $steps, null, null, $report))->run(new UpgradePlan(10, 11));

        self::assertTrue($resumed->success);
        self::assertNull($store->load());
        $contents = file_get_contents($this->workingDirectory.'/.laravel-upgrade/report.json');
        $markdown = file_get_contents($this->workingDirectory.'/UPGRADE-REPORT.md');
        self::assertIsString($contents);
        self::assertIsString($markdown);
        $finalReport = json_decode($contents, true);
        self::assertIsArray($finalReport);
        $reportSteps = $finalReport['steps'] ?? [];
        self::assertIsArray($reportSteps);
        $dependencyStep = null;

        foreach ($reportSteps as $step) {
            if (is_array($step) && ($step['name'] ?? null) === 'dependencies') {
                $dependencyStep = $step;
                break;
            }
        }

        self::assertIsArray($dependencyStep);
        self::assertSame('ok', $dependencyStep['status'] ?? null);
        self::assertSame(['composer.json'], $dependencyStep['changedFiles'] ?? null);
        self::assertNotContains('app/Preflight.php', $dependencyStep['changedFiles'] ?? []);
        self::assertSame('abc1234', $dependencyStep['commit'] ?? null);
        $dependencyData = $dependencyStep['data'] ?? [];
        self::assertIsArray($dependencyData);
        $processes = $dependencyData['processes'] ?? [];
        self::assertIsArray($processes);
        self::assertCount(2, $processes);
        self::assertArrayNotHasKey('findings', $dependencyData);

        self::assertSame([], $finalReport['findings'] ?? null);
        $resolvedFindings = $finalReport['resolvedFindings'] ?? [];
        self::assertIsArray($resolvedFindings);
        self::assertCount(1, $resolvedFindings);
        $resolvedFinding = $resolvedFindings[0] ?? [];
        self::assertIsArray($resolvedFinding);
        self::assertSame('dependency-blocker', $resolvedFinding['id'] ?? null);
        self::assertSame('10->11', $resolvedFinding['resolvedTransition'] ?? null);
        self::assertSame('dependencies', $resolvedFinding['resolvedStep'] ?? null);
        self::assertStringContainsString('None identified.', $markdown);
        self::assertStringNotContainsString('Dependency solver blocked the proposal.', $markdown);

        file_put_contents(
            $this->workingDirectory.'/.laravel-upgrade/findings.jsonl',
            json_encode([
                'id' => 'dependency-blocker',
                'ruleId' => 'laravelUpgrade.dependencySolver',
                'severity' => 'high',
                'laravelVersion' => 11,
                'message' => 'Dependency solver blocked the proposal.',
                'action' => 'Resolve the dependency blocker.',
                'guideUrl' => 'https://getcomposer.org/doc/03-cli.md#prohibits',
            ], JSON_THROW_ON_ERROR)."\n",
        );
        $report->generate(new UpgradeContext(
            $this->workingDirectory,
            new UpgradePlan(10, 11),
            $report->runIdFor($this->workingDirectory, 'run-1'),
        ));

        $contents = file_get_contents($this->workingDirectory.'/.laravel-upgrade/report.json');
        $markdown = file_get_contents($this->workingDirectory.'/UPGRADE-REPORT.md');
        self::assertIsString($contents);
        self::assertIsString($markdown);
        $reloadedReport = json_decode($contents, true);
        self::assertIsArray($reloadedReport);
        self::assertSame([], $reloadedReport['findings'] ?? null);
        $reloadedResolvedFindings = $reloadedReport['resolvedFindings'] ?? [];
        self::assertIsArray($reloadedResolvedFindings);
        self::assertCount(1, $reloadedResolvedFindings);
        self::assertStringContainsString('None identified.', $markdown);
        self::assertStringNotContainsString('Dependency solver blocked the proposal.', $markdown);
    }

    public function test_report_update_failure_does_not_hide_step_failure_or_exit_code(): void
    {
        $steps = $this->steps('dependencies');
        $observer = new CorruptingReportObserver($this->workingDirectory);

        $result = (new UpgradeRunner(
            new StateStore($this->workingDirectory),
            $steps,
            $observer,
            null,
            new UpgradeReportGenerator,
        ))->run(new UpgradePlan(10, 11));

        self::assertTrue($result->isFailure());
        self::assertSame('dependencies failed', $result->failureMessage);
        self::assertSame(3, $result->exitCode);
        $failed = $result->stepResults[1] ?? null;
        self::assertInstanceOf(StepExecutionResult::class, $failed);
        self::assertSame('dependencies failed', $failed->result->message);
        $reportFailure = $failed->result->data['report'] ?? null;
        self::assertIsArray($reportFailure);
        self::assertSame('failed', $reportFailure['status'] ?? null);
    }

    public function test_exception_is_converted_to_a_failed_result_with_step_exit_code(): void
    {
        $steps = $this->steps(exceptionStep: 'preflight');
        $result = (new UpgradeRunner(new StateStore($this->workingDirectory), $steps))
            ->run(new UpgradePlan(10, 11));

        self::assertTrue($result->isFailure());
        self::assertSame(2, $result->exitCode);
        self::assertSame('preflight exploded', $result->stepResults[0]->result->message);
        self::assertTrue($result->stepResults[0]->result->isFailed());
    }

    public function test_step_provided_failure_exit_code_is_preserved(): void
    {
        $steps = $this->steps(failureCode: 17, failureStep: 'install');
        $result = (new UpgradeRunner(new StateStore($this->workingDirectory), $steps))
            ->run(new UpgradePlan(10, 11));

        self::assertFalse($result->success);
        self::assertSame(17, $result->exitCode);
    }

    public function test_plan_mode_executes_preview_without_creating_state_files(): void
    {
        $store = new StateStore($this->workingDirectory, true);
        $result = (new UpgradeRunner($store, $this->steps()))->run(new UpgradePlan(10, 12, true));

        self::assertTrue($result->success);
        self::assertSame(18, count($result->stepResults));
        self::assertDirectoryDoesNotExist($store->directory());
        self::assertFileDoesNotExist($store->path());
    }

    public function test_observer_exceptions_do_not_fail_or_unjournal_successful_work(): void
    {
        $store = new StateStore($this->workingDirectory);
        $result = (new UpgradeRunner($store, $this->steps(), new ThrowingObserver))
            ->run(new UpgradePlan(10, 11));

        self::assertTrue($result->success);
        self::assertNull($store->load());
    }

    public function test_later_steps_see_the_files_earlier_steps_changed(): void
    {
        // Verification decides what to lint and load from these paths. The
        // context is immutable and was previously built once, before any step
        // ran, so on a fresh run it always reported nothing changed and the
        // class-load check silently had nothing to verify.
        $changed = ['/project/app/Models/User.php'];
        $steps = [];

        foreach (UpgradePlan::canonicalStepNames() as $name) {
            $steps[] = new RecordingStep($name, changedFiles: $name === 'code' ? $changed : []);
        }

        $runner = new UpgradeRunner(new StateStore($this->workingDirectory), $steps);
        $result = $runner->run(new UpgradePlan(10, 11));

        self::assertTrue($result->success);

        $verify = null;

        foreach ($steps as $step) {
            if ($step->name() === 'verify') {
                $verify = $step;
            }
        }

        self::assertInstanceOf(RecordingStep::class, $verify);
        self::assertSame($changed, $verify->contexts[0]['options']['changedFiles'] ?? null);
    }

    public function test_duplicate_step_names_are_rejected(): void
    {
        $steps = $this->steps();
        $steps[] = new RecordingStep('preflight');

        $this->expectException(InvalidArgumentException::class);
        (new UpgradeRunner(new StateStore($this->workingDirectory), $steps))->run(new UpgradePlan(10, 11));
    }

    public function test_missing_canonical_step_is_rejected(): void
    {
        $steps = array_slice($this->steps(), 0, -1);

        $this->expectException(InvalidArgumentException::class);
        (new UpgradeRunner(new StateStore($this->workingDirectory), $steps))->run(new UpgradePlan(10, 11));
    }

    /**
     * @return list<RecordingStep>
     */
    private function steps(
        ?string $failureStep = null,
        ?string $exceptionStep = null,
        ?int $failureCode = null,
        ?int $failureFrom = null,
    ): array {
        $steps = [];

        foreach (UpgradePlan::canonicalStepNames() as $name) {
            $steps[] = new RecordingStep(
                $name,
                $failureStep === $name,
                $exceptionStep === $name,
                $failureCode,
                $failureFrom,
            );
        }

        return $steps;
    }

    private function removeDirectory(string $directory): void
    {
        if (! is_dir($directory)) {
            return;
        }

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );

        foreach ($iterator as $fileInfo) {
            /** @var \SplFileInfo $fileInfo */
            if ($fileInfo->isDir()) {
                rmdir($fileInfo->getPathname());
            } else {
                unlink($fileInfo->getPathname());
            }
        }

        rmdir($directory);
    }
}

final class RecordingStep implements StepInterface
{
    public int $calls = 0;

    /** @var list<array{from: int, to: int, options: array<string, mixed>}> */
    public array $contexts = [];

    /**
     * @param  list<string>  $changedFiles
     */
    public function __construct(
        private readonly string $stepName,
        private readonly bool $fails = false,
        private readonly bool $throws = false,
        private readonly ?int $failureCode = null,
        private readonly ?int $failureFrom = null,
        private readonly array $changedFiles = [],
    ) {}

    public function name(): string
    {
        return $this->stepName;
    }

    public function execute(UpgradeContext $context): StepResult
    {
        $this->calls++;
        $this->contexts[] = [
            'from' => $context->fromMajor(),
            'to' => $context->toMajor(),
            'options' => $context->options,
        ];

        if ($this->throws) {
            throw new RuntimeException($this->stepName.' exploded');
        }

        if ($this->fails && ($this->failureFrom === null || $this->failureFrom === $context->fromMajor())) {
            return StepResult::failed($this->stepName.' failed', exitCode: $this->failureCode);
        }

        return StepResult::successful(
            message: $this->stepName.' completed',
            changedFiles: $this->changedFiles,
        );
    }
}

/** @internal */
final class SequencedFailureStep implements StepInterface
{
    public int $calls = 0;

    /**
     * @param  list<string>  $successfulChangedFiles
     * @param  list<list<string>>  $failureChangedFiles
     * @param  list<array<string, mixed>>  $failureData
     * @param  list<array<string, mixed>>  $successData
     */
    public function __construct(
        private readonly string $stepName,
        private readonly array $successfulChangedFiles = [],
        private readonly array $failureChangedFiles = [],
        private readonly array $failureData = [],
        private readonly array $successData = [],
    ) {}

    public function name(): string
    {
        return $this->stepName;
    }

    public function execute(UpgradeContext $context): StepResult
    {
        $this->calls++;

        if ($this->stepName === 'preflight') {
            return StepResult::successful(changedFiles: $this->successfulChangedFiles);
        }

        $index = $this->calls - 1;

        if (! array_key_exists($index, $this->failureChangedFiles)) {
            return StepResult::successful(
                changedFiles: $this->successfulChangedFiles,
                data: $this->successData[$index] ?? [],
            );
        }

        return StepResult::failed(
            message: $this->stepName.' failed',
            changedFiles: $this->failureChangedFiles[$index] ?? [],
            data: $this->failureData[$index] ?? [],
            exitCode: 3,
        );
    }
}

final class CorruptingReportObserver implements UpgradeObserver
{
    public function __construct(private readonly string $directory) {}

    public function stepStarted(string $transition, string $step, UpgradeContext $context): void {}

    public function stepCompleted(
        string $transition,
        string $step,
        UpgradeContext $context,
        StepResult $result,
    ): void {
        if ($step === 'preflight') {
            file_put_contents($this->directory.'/.laravel-upgrade/report.json', '{invalid');
        }
    }

    public function stepFailed(
        string $transition,
        string $step,
        UpgradeContext $context,
        StepResult $result,
    ): void {}
}

final class RecordingObserver implements UpgradeObserver
{
    /** @var list<array{transition: string, step: string, from: int}> */
    public array $started = [];

    /** @var list<array{transition: string, step: string}> */
    public array $completed = [];

    public function stepStarted(string $transition, string $step, UpgradeContext $context): void
    {
        $this->started[] = [
            'transition' => $transition,
            'step' => $step,
            'from' => $context->fromMajor(),
        ];
    }

    public function stepCompleted(
        string $transition,
        string $step,
        UpgradeContext $context,
        StepResult $result,
    ): void {
        $this->completed[] = ['transition' => $transition, 'step' => $step];
    }

    public function stepFailed(
        string $transition,
        string $step,
        UpgradeContext $context,
        StepResult $result,
    ): void {}
}

final class ThrowingObserver implements UpgradeObserver
{
    public function stepStarted(string $transition, string $step, UpgradeContext $context): void
    {
        throw new RuntimeException('renderer started failure');
    }

    public function stepCompleted(
        string $transition,
        string $step,
        UpgradeContext $context,
        StepResult $result,
    ): void {
        throw new RuntimeException('renderer completed failure');
    }

    public function stepFailed(
        string $transition,
        string $step,
        UpgradeContext $context,
        StepResult $result,
    ): void {}
}
