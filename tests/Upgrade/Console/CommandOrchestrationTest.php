<?php

declare(strict_types=1);

namespace MuhammadSadeeq\LaravelUpgradesRector\Tests\Upgrade\Console;

use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Console\Application;
use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Console\Command\ContinueCommand;
use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Console\Command\PlanCommand;
use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Console\Command\ToCommand;
use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Console\ProjectVersionDetector;
use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Console\SingleStepRuntimeInterface;
use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Console\UpgradeRuntimeFactory;
use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Console\UpgradeRuntimeInterface;
use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Dependency\CompatibilityMatrix;
use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Dependency\ConstraintPlanner;
use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Dependency\DependencyDecision;
use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Git\GitCheckpointService;
use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Journal\StateStore;
use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Orchestrator\UpgradeObserver;
use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Orchestrator\UpgradePlan;
use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Orchestrator\UpgradeRunner;
use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Orchestrator\UpgradeRunResult;
use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Process\BinaryResolver;
use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Process\ProcessRunner;
use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Report\UpgradeReportGenerator;
use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Skeleton\SkeletonRepository;
use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Skeleton\SkeletonStep;
use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Step\CommitStep;
use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Step\SkeletonSyncStep;
use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Step\StepInterface;
use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Step\StepResult;
use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Step\UpgradeContext;
use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\SupportPolicy;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Process\Process;

final class CommandOrchestrationTest extends TestCase
{
    private string $directory;

    private string $snapshotDirectory = '';

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/laravel-upgrade-command-'.bin2hex(random_bytes(5));
        mkdir($this->directory.'/vendor/composer', 0777, true);
        file_put_contents($this->directory.'/composer.json', json_encode([
            'require' => ['laravel/framework' => '^10.0'],
        ], JSON_PRETTY_PRINT)."\n");
        file_put_contents($this->directory.'/vendor/composer/installed.json', json_encode([
            'packages' => [['name' => 'laravel/framework', 'version' => 'v10.48.0']],
        ]));
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->directory);

        if ($this->snapshotDirectory !== '') {
            $this->removeDirectory($this->snapshotDirectory);
        }
    }

    public function test_to_uses_real_plan_and_writes_only_plan_json_in_plan_mode(): void
    {
        $before = $this->snapshotFiles();
        $runtime = new RecordingRuntime;
        $command = new CommandTester(new ToCommand($runtime));

        $exit = $command->execute([
            'target-major' => '13',
            '--plan' => true,
            '--working-dir' => $this->directory,
            '--skip-step' => ['skeleton,commit'],
            '--no-tests' => true,
            '--no-pint' => true,
            '--no-git' => true,
            '--no-interaction' => true,
        ]);

        self::assertSame(0, $exit);
        self::assertCount(1, $runtime->runs);
        self::assertSame([11, 12, 13], $runtime->runs[0]['plan']->transitions());
        self::assertSame(['skeleton', 'commit'], $runtime->runs[0]['plan']->skipSteps);
        self::assertTrue($runtime->runs[0]['plan']->isPlanMode());
        self::assertFileExists($this->directory.'/.laravel-upgrade/plan.json');
        self::assertFileDoesNotExist($this->directory.'/.laravel-upgrade/state.json');
        self::assertFileDoesNotExist($this->directory.'/.laravel-upgrade/findings.jsonl');
        $after = $this->snapshotFiles();
        $changed = [];

        foreach (array_unique(array_merge(array_keys($before), array_keys($after))) as $path) {
            if (($before[$path] ?? null) !== ($after[$path] ?? null)) {
                $changed[] = $path;
            }
        }

        self::assertSame(['.laravel-upgrade/plan.json'], $changed);
    }

    public function test_plan_preserves_an_existing_apply_journal_and_only_writes_plan_json(): void
    {
        $store = new StateStore($this->directory);
        $store->start(new UpgradePlan(10, 12), 'apply-run');
        $before = $this->snapshotFiles();
        $runtime = new UpgradeRuntimeFactory(
            stepFactory: static function (
                ProcessRunner $processRunner,
                BinaryResolver $binaryResolver,
                GitCheckpointService $git,
            ): array {
                unset($processRunner, $binaryResolver, $git);
                $steps = [];

                foreach (UpgradePlan::canonicalStepNames() as $name) {
                    $steps[] = new PlanNoOpStep($name);
                }

                return $steps;
            },
        );

        $exit = (new CommandTester(new ToCommand($runtime)))->execute([
            'target-major' => '11',
            '--plan' => true,
            '--working-dir' => $this->directory,
            '--no-interaction' => true,
        ]);

        self::assertSame(0, $exit);
        $after = $this->snapshotFiles();
        $changed = [];

        foreach (array_unique(array_merge(array_keys($before), array_keys($after))) as $path) {
            if (($before[$path] ?? null) !== ($after[$path] ?? null)) {
                $changed[] = $path;
            }
        }

        self::assertSame(['.laravel-upgrade/plan.json'], $changed);
        self::assertSame($before['.laravel-upgrade/state.json'] ?? null, $after['.laravel-upgrade/state.json'] ?? null);
    }

    public function test_current_target_is_a_no_op_without_runtime_or_artifacts(): void
    {
        file_put_contents($this->directory.'/vendor/composer/installed.json', json_encode([
            'packages' => [['name' => 'laravel/framework', 'version' => 'v11.0.0']],
        ]));
        $runtime = new RecordingRuntime;
        $command = new CommandTester(new ToCommand($runtime));

        self::assertSame(0, $command->execute([
            'target-major' => '11',
            '--plan' => true,
            '--working-dir' => $this->directory,
        ]));
        self::assertSame([], $runtime->runs);
        self::assertFileDoesNotExist($this->directory.'/.laravel-upgrade/plan.json');
    }

    #[DataProvider('interruptedNoOpProvider')]
    public function test_target_equal_commands_reject_an_interrupted_journal(
        string $commandName,
        string $failedStep,
    ): void {
        $steps = [];

        foreach (UpgradePlan::canonicalStepNames() as $name) {
            $steps[] = new TargetInstalledFailureStep($name, $failedStep);
        }

        $initialRuntime = new ExecutingUpgradeRuntime($steps);
        $initial = $initialRuntime->run(
            new UpgradePlan(10, 11),
            $this->directory,
            ['noGit' => true],
        );

        self::assertTrue($initial->isFailure());
        self::assertSame($failedStep, $initial->failedStep);

        file_put_contents($this->directory.'/vendor/composer/installed.json', json_encode([
            'packages' => [['name' => 'laravel/framework', 'version' => 'v11.0.0']],
        ], JSON_THROW_ON_ERROR));
        $store = new StateStore($this->directory);
        $before = file_get_contents($store->path());
        self::assertIsString($before);

        $runtime = new RecordingRuntime;
        $command = $commandName === 'to'
            ? new ToCommand($runtime)
            : new PlanCommand($runtime);
        $tester = new CommandTester($command);

        self::assertSame(1, $tester->execute([
            'target-major' => '11',
            '--working-dir' => $this->directory,
            '--no-interaction' => true,
        ]));
        self::assertStringContainsString('interrupted upgrade journal', $tester->getDisplay());
        self::assertSame([], $runtime->runs);
        self::assertSame($before, file_get_contents($store->path()));
    }

    /** @return iterable<string, array{string, string}> */
    public static function interruptedNoOpProvider(): iterable
    {
        foreach (['to', 'plan'] as $command) {
            foreach (['skeleton', 'verify'] as $step) {
                yield $command.'/'.$step => [$command, $step];
            }
        }
    }

    #[DataProvider('targetEqualCorruptJournalProvider')]
    public function test_target_equal_commands_reject_a_corrupt_journal_without_mutation(string $commandName): void
    {
        file_put_contents($this->directory.'/vendor/composer/installed.json', json_encode([
            'packages' => [['name' => 'laravel/framework', 'version' => 'v11.0.0']],
        ], JSON_THROW_ON_ERROR));
        mkdir($this->directory.'/.laravel-upgrade', 0777, true);
        $journalPath = $this->directory.'/.laravel-upgrade/state.json';
        file_put_contents($journalPath, '{corrupt');
        $before = file_get_contents($journalPath);
        self::assertIsString($before);

        $runtime = new RecordingRuntime;
        $command = $commandName === 'to'
            ? new ToCommand($runtime)
            : new PlanCommand($runtime);
        $tester = new CommandTester($command);

        self::assertSame(1, $tester->execute([
            'target-major' => '11',
            '--working-dir' => $this->directory,
            '--no-interaction' => true,
        ]));
        self::assertStringContainsString('journal is corrupt', $tester->getDisplay());
        self::assertSame([], $runtime->runs);
        self::assertSame($before, file_get_contents($journalPath));
    }

    /** @return iterable<string, array{string}> */
    public static function targetEqualCorruptJournalProvider(): iterable
    {
        yield 'to' => ['to'];
        yield 'plan' => ['plan'];
    }

    public function test_to_rejects_a_from_step_after_verify_before_starting_runtime(): void
    {
        $runtime = new RecordingRuntime;
        $command = new CommandTester(new ToCommand($runtime));

        self::assertSame(1, $command->execute([
            'target-major' => '13',
            '--from-step' => 'commit',
            '--working-dir' => $this->directory,
            '--no-interaction' => true,
        ]));
        self::assertCount(0, $runtime->runs);
        self::assertFileDoesNotExist($this->directory.'/.laravel-upgrade/state.json');
    }

    public function test_version_detector_prefers_installed_then_lock_then_manifest_with_warning(): void
    {
        $detector = new ProjectVersionDetector;

        $installed = $detector->detect($this->directory);
        self::assertSame(10, $installed->major);
        self::assertSame('vendor/composer/installed.json', $installed->source);
        self::assertNull($installed->warning);

        unlink($this->directory.'/vendor/composer/installed.json');
        file_put_contents($this->directory.'/composer.lock', json_encode([
            'packages' => [['name' => 'laravel/framework', 'version' => 'v11.2.0']],
        ]));
        $locked = $detector->detect($this->directory);
        self::assertSame(11, $locked->major);
        self::assertSame('composer.lock', $locked->source);
        self::assertNotNull($locked->warning);

        unlink($this->directory.'/composer.lock');
        $manifest = $detector->detect($this->directory);
        self::assertSame(10, $manifest->major);
        self::assertSame('composer.json', $manifest->source);
        self::assertNotNull($manifest->warning);
    }

    public function test_failure_exit_code_is_returned_and_modern_structure_is_allowed_for_ten_to_eleven(): void
    {
        $runtime = new RecordingRuntime(UpgradeRunResult::failed(
            'code', '10->11', 4, [], [], 'code failed',
        ));
        $command = new CommandTester(new ToCommand($runtime));

        self::assertSame(4, $command->execute([
            'target-major' => '11',
            '--working-dir' => $this->directory,
            '--no-interaction' => true,
        ]));
        self::assertSame(1, count($runtime->runs));

        $modern = new CommandTester(new ToCommand($runtime));
        self::assertSame(4, $modern->execute([
            'target-major' => '11',
            '--working-dir' => $this->directory,
            '--structure' => 'modern',
        ]));
        self::assertSame(2, count($runtime->runs));
    }

    public function test_plan_command_preserves_common_options(): void
    {
        $runtime = new RecordingRuntime;
        $command = new CommandTester(new PlanCommand($runtime));

        self::assertSame(0, $command->execute([
            'target-major' => '11',
            '--working-dir' => $this->directory,
            '--from-step' => 'code',
            '--composer' => 'tools/composer',
            '--no-tests' => true,
        ]));

        self::assertCount(1, $runtime->runs);
        self::assertSame('code', $runtime->runs[0]['plan']->fromStep);
        self::assertSame('tools/composer', $runtime->runs[0]['options']['composerBinary']);
        self::assertTrue($runtime->runs[0]['options']['noTests']);
    }

    public function test_to_command_passes_a_shifted_policy_into_the_constructed_plan(): void
    {
        file_put_contents($this->directory.'/composer.json', json_encode([
            'require' => ['laravel/framework' => '^11.0'],
        ], JSON_PRETTY_PRINT)."\n");
        file_put_contents($this->directory.'/vendor/composer/installed.json', json_encode([
            'packages' => [['name' => 'laravel/framework', 'version' => 'v11.0.0']],
        ]));
        $policy = SupportPolicy::fromArray([
            '$schema' => SupportPolicy::SCHEMA,
            'schemaVersion' => 1,
            'maxPathCount' => 3,
            'paths' => [
                ['source' => 11, 'target' => 12],
                ['source' => 12, 'target' => 13],
                ['source' => 13, 'target' => 14],
            ],
            'sources' => [
                11 => ['phpMinimum' => '8.2.0', 'securityFixUntil' => '2026-03-12'],
                12 => ['phpMinimum' => '8.2.0', 'securityFixUntil' => '2027-02-24'],
                13 => ['phpMinimum' => '8.3.0', 'securityFixUntil' => '2028-02-24'],
            ],
        ]);
        $runtime = new RecordingRuntime;

        self::assertSame(0, (new CommandTester(new ToCommand(
            $runtime,
            new ProjectVersionDetector,
            supportPolicy: $policy,
        )))->execute([
            'target-major' => '14',
            '--plan' => true,
            '--working-dir' => $this->directory,
            '--no-interaction' => true,
        ]));

        self::assertCount(1, $runtime->runs);
        self::assertSame(14, $runtime->runs[0]['plan']->targetMajor);
        self::assertSame($policy, $runtime->runs[0]['plan']->supportPolicy());
    }

    public function test_application_passes_a_custom_policy_to_registered_commands(): void
    {
        file_put_contents($this->directory.'/composer.json', json_encode([
            'require' => ['laravel/framework' => '^11.0'],
        ], JSON_PRETTY_PRINT)."\n");
        file_put_contents($this->directory.'/vendor/composer/installed.json', json_encode([
            'packages' => [['name' => 'laravel/framework', 'version' => 'v11.0.0']],
        ]));
        $policy = SupportPolicy::fromArray([
            '$schema' => SupportPolicy::SCHEMA,
            'schemaVersion' => 1,
            'maxPathCount' => 3,
            'paths' => [
                ['source' => 11, 'target' => 12],
                ['source' => 12, 'target' => 13],
                ['source' => 13, 'target' => 14],
            ],
            'sources' => [
                11 => ['phpMinimum' => '8.2.0', 'securityFixUntil' => '2026-03-12'],
                12 => ['phpMinimum' => '8.2.0', 'securityFixUntil' => '2027-02-24'],
                13 => ['phpMinimum' => '8.3.0', 'securityFixUntil' => '2028-02-24'],
            ],
        ]);
        $runtime = new RecordingRuntime;
        $application = new Application($runtime, new ApplicationRecordingSingleStepRuntime, $policy);

        self::assertSame(0, (new CommandTester($application->find('to')))->execute([
            'target-major' => '14',
            '--plan' => true,
            '--working-dir' => $this->directory,
            '--no-interaction' => true,
        ]));

        self::assertCount(1, $runtime->runs);
        self::assertSame($policy, $runtime->runs[0]['plan']->supportPolicy());
    }

    public function test_continue_reconstructs_target_and_persists_safe_override(): void
    {
        $store = new StateStore($this->directory);
        $store->start(new UpgradePlan(10, 11, false, 'code', 'commit'), 'run-id', [
            'noTests' => false,
            'fromStep' => 'code',
            'skipSteps' => ['commit'],
            'apiToken' => 'must-not-be-persisted',
        ]);
        $runtime = new RecordingRuntime;
        $command = new CommandTester(new ContinueCommand($runtime));

        $exit = $command->execute([
            '--working-dir' => $this->directory,
            '--no-tests' => true,
            '--no-interaction' => true,
        ]);

        if ($exit !== 0) {
            self::fail($command->getDisplay());
        }
        self::assertCount(1, $runtime->runs);
        self::assertSame(10, $runtime->runs[0]['plan']->currentMajor);
        self::assertSame(11, $runtime->runs[0]['plan']->targetMajor);
        self::assertSame('code', $runtime->runs[0]['plan']->fromStep);
        self::assertTrue($runtime->runs[0]['options']['noTests']);
        $state = $store->load();
        self::assertIsArray($state);
        $stateOptions = $state['options'] ?? null;
        self::assertIsArray($stateOptions);
        self::assertArrayNotHasKey('apiToken', $stateOptions);
        self::assertFalse($stateOptions['noTests'] ?? null);
    }

    public function test_real_continue_applies_resolution_and_closes_checkpoint_report_and_journal(): void
    {
        $this->snapshotDirectory = sys_get_temp_dir().'/laravel-upgrade-command-snapshots-'.bin2hex(random_bytes(5));
        mkdir($this->snapshotDirectory.'/10', 0777, true);
        mkdir($this->snapshotDirectory.'/11', 0777, true);
        file_put_contents($this->snapshotDirectory.'/MANIFEST.json', json_encode([
            '10' => ['complete' => true],
            '11' => ['complete' => true],
        ], JSON_THROW_ON_ERROR));
        file_put_contents($this->snapshotDirectory.'/10/custom.txt', "base\n");
        file_put_contents($this->snapshotDirectory.'/11/custom.txt', "target\n");
        file_put_contents($this->directory.'/custom.txt', "project\n");

        foreach ([
            ['git', 'init', '-q'],
            ['git', 'config', 'user.name', 'Upgrade Test'],
            ['git', 'config', 'user.email', 'upgrade@example.test'],
            ['git', 'add', '.'],
            ['git', 'commit', '-qm', 'baseline'],
        ] as $arguments) {
            (new Process($arguments, $this->directory))->mustRun();
        }

        $verification = new SkeletonContinueProbeState;
        $runtime = new UpgradeRuntimeFactory(
            stepFactory: function (
                ProcessRunner $processRunner,
                BinaryResolver $binaryResolver,
                GitCheckpointService $git,
            ) use ($verification): array {
                unset($processRunner, $binaryResolver);
                $steps = [];

                foreach (UpgradePlan::canonicalStepNames() as $name) {
                    if ($name === 'skeleton') {
                        $steps[] = new SkeletonSyncStep(new SkeletonStep(new SkeletonRepository($this->snapshotDirectory)));
                    } elseif ($name === 'commit') {
                        $steps[] = new CommitStep($git, new UpgradeReportGenerator);
                    } else {
                        $steps[] = new SkeletonContinueProbeStep($name, $verification);
                    }
                }

                return $steps;
            },
        );

        $to = new CommandTester(new ToCommand($runtime));
        self::assertSame(4, $to->execute([
            'target-major' => '11',
            '--working-dir' => $this->directory,
            '--no-interaction' => true,
        ]), $to->getDisplay());

        $artifact = $this->directory.'/.laravel-upgrade/merge/custom.txt.merged';
        self::assertFileExists($artifact);
        file_put_contents($artifact, "resolved project and target\n");

        $continue = new CommandTester(new ContinueCommand($runtime));
        self::assertSame(0, $continue->execute([
            '--working-dir' => $this->directory,
            '--no-interaction' => true,
        ]), $continue->getDisplay());

        self::assertTrue($verification->sawChangedFiles);
        self::assertSame("resolved project and target\n", file_get_contents($this->directory.'/custom.txt'));
        self::assertFileDoesNotExist($artifact);
        self::assertFileDoesNotExist($this->directory.'/.laravel-upgrade/state.json');

        $committed = (new Process(['git', 'show', 'HEAD:custom.txt'], $this->directory));
        $committed->mustRun();
        self::assertSame("resolved project and target\n", $committed->getOutput());

        $report = json_decode(
            (string) file_get_contents($this->directory.'/.laravel-upgrade/report.json'),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );
        self::assertIsArray($report);
        $findings = $report['findings'] ?? [];
        self::assertIsArray($findings);
        foreach ($findings as $finding) {
            self::assertIsArray($finding);
            self::assertNotSame('laravelUpgrade.skeletonMergeConflict', $finding['ruleId'] ?? null);
        }
        self::assertNotEmpty($report['resolvedFindings'] ?? []);
    }

    public function test_continue_retries_required_steps_after_a_later_transition_failure(): void
    {
        $steps = [];

        foreach (UpgradePlan::canonicalStepNames() as $name) {
            $steps[] = new ContinueProbeStep($name);
        }

        $runtime = new ExecutingUpgradeRuntime($steps);
        $initial = $runtime->run(
            new UpgradePlan(10, 13, false, 'code'),
            $this->directory,
            ['fromStep' => 'code', 'skipSteps' => []],
        );

        self::assertTrue($initial->isFailure());
        self::assertSame('11->12', $initial->failedTransition);

        // Remove the new binding field to exercise conservative recovery of a
        // pre-existing schema-v1 journal through the actual ContinueCommand.
        $store = new StateStore($this->directory);
        $legacyState = $store->load();
        self::assertIsArray($legacyState);
        unset($legacyState['fromStepTransition']);
        file_put_contents($store->path(), json_encode($legacyState, JSON_THROW_ON_ERROR));

        $continue = new CommandTester(new ContinueCommand($runtime));
        self::assertSame(0, $continue->execute([
            '--working-dir' => $this->directory,
            '--no-interaction' => true,
        ]), $continue->getDisplay());

        self::assertCount(2, $runtime->plans);
        self::assertSame(11, $runtime->plans[1]->currentMajor);
        self::assertNull($runtime->plans[1]->fromStep);
        self::assertSame(3, $steps[1]->calls, 'dependencies must retry the failed transition and then run the final transition');
        self::assertSame(['11->12', '11->12', '12->13'], $steps[1]->transitions);
        self::assertSame(2, $steps[2]->calls, 'install must run in both transitions after the dependency recovery');
        self::assertFileDoesNotExist($this->directory.'/.laravel-upgrade/state.json');
    }

    public function test_continue_preserves_from_step_when_the_original_transition_failed(): void
    {
        $steps = [];

        foreach (UpgradePlan::canonicalStepNames() as $name) {
            $steps[] = new OriginalTransitionFailureStep($name);
        }

        $runtime = new ExecutingUpgradeRuntime($steps);
        $initial = $runtime->run(
            new UpgradePlan(10, 13, false, 'code'),
            $this->directory,
            ['fromStep' => 'code', 'skipSteps' => []],
        );

        self::assertTrue($initial->isFailure());
        self::assertSame('10->11', $initial->failedTransition);

        $continue = new CommandTester(new ContinueCommand($runtime));
        self::assertSame(0, $continue->execute([
            '--working-dir' => $this->directory,
            '--no-interaction' => true,
        ]), $continue->getDisplay());

        self::assertCount(2, $runtime->plans);
        self::assertSame(10, $runtime->plans[1]->currentMajor);
        self::assertSame('code', $runtime->plans[1]->fromStep);
        self::assertFileDoesNotExist($this->directory.'/.laravel-upgrade/state.json');
    }

    #[DataProvider('constraintPolicyResumeProvider')]
    public function test_continue_recomputes_or_resumes_the_constraint_policy(
        ?string $requestedPolicy,
        string $expectedPolicy,
        string $expectedConstraint,
        bool $isPersisted,
    ): void {
        file_put_contents($this->directory.'/composer.json', json_encode([
            'require' => ['illuminate/contracts' => '^12.0'],
        ], JSON_THROW_ON_ERROR));
        $captures = new ConstraintPolicyCaptures;
        $dependencyAttempts = 0;
        $runtime = new UpgradeRuntimeFactory(
            stepFactory: function (
                ProcessRunner $processRunner,
                BinaryResolver $binaryResolver,
                GitCheckpointService $git,
            ) use ($captures, &$dependencyAttempts): array {
                unset($processRunner, $binaryResolver, $git);
                $steps = [];

                foreach (UpgradePlan::canonicalStepNames() as $name) {
                    $steps[] = new ConstraintPolicyCaptureStep($name, $captures, $dependencyAttempts);
                }

                return $steps;
            },
        );
        $plan = new UpgradePlan(12, 13);
        $options = [
            'constraintPolicy' => $requestedPolicy,
            'noGit' => true,
        ];

        $initial = $runtime->run($plan, $this->directory, $options);
        self::assertFalse($initial->success, $initial->failureMessage ?? 'The initial run should pause before continuation.');
        $store = new StateStore($this->directory);
        $state = $store->load();
        self::assertIsArray($state);
        $stateOptions = $state['options'] ?? null;
        self::assertIsArray($stateOptions);

        if ($isPersisted) {
            self::assertSame($requestedPolicy, $stateOptions['constraintPolicy'] ?? null);
        } else {
            self::assertArrayNotHasKey('constraintPolicy', $stateOptions);
        }

        $continue = new CommandTester(new ContinueCommand($runtime));
        self::assertSame(0, $continue->execute([
            '--working-dir' => $this->directory,
            '--no-interaction' => true,
            '--no-git' => true,
        ]), $continue->getDisplay());
        self::assertCount(2, $captures->records);
        self::assertSame($expectedPolicy, $captures->records[0]['policy']);
        self::assertSame($expectedPolicy, $captures->records[1]['policy']);
        self::assertSame($expectedConstraint, $captures->records[0]['proposed']);
        self::assertSame($expectedConstraint, $captures->records[1]['proposed']);

        foreach ($captures->records as $capture) {
            if ($isPersisted) {
                self::assertSame($requestedPolicy, $capture['options']['constraintPolicy'] ?? null);
            } else {
                self::assertArrayNotHasKey('constraintPolicy', $capture['options']);
            }
        }
    }

    /** @return iterable<string, array{?string, string, string, bool}> */
    public static function constraintPolicyResumeProvider(): iterable
    {
        yield 'implicit Composer library default' => [null, 'widen', '^12.0 || ^13.0', false];
        yield 'explicit replace' => ['replace', 'replace', '^13.0', true];
        yield 'explicit widen' => ['widen', 'widen', '^12.0 || ^13.0', true];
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

    /** @return array<string, string> */
    private function snapshotFiles(): array
    {
        $snapshot = [];
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->directory, \FilesystemIterator::SKIP_DOTS),
        );

        foreach ($iterator as $fileInfo) {
            /** @var \SplFileInfo $fileInfo */
            if (! $fileInfo->isFile()) {
                continue;
            }

            $relative = str_replace('\\', '/', substr($fileInfo->getPathname(), strlen($this->directory) + 1));
            $snapshot[$relative] = (string) file_get_contents($fileInfo->getPathname());
        }

        ksort($snapshot);

        return $snapshot;
    }
}

/** @internal */
final class ExecutingUpgradeRuntime implements UpgradeRuntimeInterface
{
    /** @var list<UpgradePlan> */
    public array $plans = [];

    /**
     * @param  list<StepInterface>  $steps
     */
    public function __construct(private readonly array $steps) {}

    public function run(
        UpgradePlan $plan,
        string $workingDirectory,
        array $options = [],
        ?UpgradeObserver $observer = null,
    ): UpgradeRunResult {
        $this->plans[] = $plan;

        return (new UpgradeRunner(new StateStore($workingDirectory), $this->steps, $observer))
            ->run($plan, $options);
    }
}

/** @internal */
final class ContinueProbeStep implements StepInterface
{
    public int $calls = 0;

    /** @var list<string> */
    public array $transitions = [];

    private bool $failureConsumed = false;

    public function __construct(private readonly string $stepName) {}

    public function name(): string
    {
        return $this->stepName;
    }

    public function execute(UpgradeContext $context): StepResult
    {
        $this->calls++;
        $this->transitions[] = $context->fromMajor().'->'.$context->toMajor();

        if ($this->stepName === 'dependencies'
            && $context->fromMajor() === 11
            && ! $this->failureConsumed) {
            $this->failureConsumed = true;

            return StepResult::failed('dependency pause', exitCode: 3);
        }

        return StepResult::successful(message: $this->stepName.' completed');
    }
}

/** @internal */
final class TargetInstalledFailureStep implements StepInterface
{
    private bool $failureConsumed = false;

    public function __construct(
        private readonly string $stepName,
        private readonly string $failureStep,
    ) {}

    public function name(): string
    {
        return $this->stepName;
    }

    public function execute(UpgradeContext $context): StepResult
    {
        unset($context);

        if ($this->stepName === $this->failureStep && ! $this->failureConsumed) {
            $this->failureConsumed = true;

            return StepResult::failed($this->stepName.' pause', exitCode: 1);
        }

        return StepResult::successful(message: $this->stepName.' completed');
    }
}

/** @internal */
final class OriginalTransitionFailureStep implements StepInterface
{
    public int $calls = 0;

    private bool $failureConsumed = false;

    public function __construct(private readonly string $stepName) {}

    public function name(): string
    {
        return $this->stepName;
    }

    public function execute(UpgradeContext $context): StepResult
    {
        $this->calls++;

        if ($this->stepName === 'code'
            && $context->fromMajor() === 10
            && ! $this->failureConsumed) {
            $this->failureConsumed = true;

            return StepResult::failed('code pause', exitCode: 1);
        }

        return StepResult::successful(message: $this->stepName.' completed');
    }
}

final class RecordingRuntime implements UpgradeRuntimeInterface
{
    /** @var list<array{plan: UpgradePlan, directory: string, options: array<string, mixed>}> */
    public array $runs = [];

    public function __construct(private readonly ?UpgradeRunResult $result = null) {}

    public function run(
        UpgradePlan $plan,
        string $workingDirectory,
        array $options = [],
        ?UpgradeObserver $observer = null,
    ): UpgradeRunResult {
        $this->runs[] = ['plan' => $plan, 'directory' => $workingDirectory, 'options' => $options];
        $result = $this->result ?? UpgradeRunResult::successful([], []);

        return $result;
    }
}

final class ApplicationRecordingSingleStepRuntime implements SingleStepRuntimeInterface
{
    public function runStep(
        string $step,
        UpgradePlan $plan,
        string $workingDirectory,
        array $options = [],
    ): StepResult {
        unset($step, $plan, $workingDirectory, $options);

        return StepResult::successful();
    }
}

final class PlanNoOpStep implements StepInterface
{
    public function __construct(private readonly string $stepName) {}

    public function name(): string
    {
        return $this->stepName;
    }

    public function execute(UpgradeContext $context): StepResult
    {
        return StepResult::successful(message: $this->stepName.' previewed');
    }
}

/** @internal */
final class ConstraintPolicyCaptures
{
    /** @var list<array{options: array<string, mixed>, policy: string, proposed: ?string}> */
    public array $records = [];

    /** @param array{options: array<string, mixed>, policy: string, proposed: ?string} $record */
    public function record(array $record): void
    {
        $this->records[] = $record;
    }
}

/** @internal */
final class ConstraintPolicyCaptureStep implements StepInterface
{
    private int $dependencyAttempts;

    public function __construct(
        private readonly string $stepName,
        private readonly ConstraintPolicyCaptures $captures,
        int &$dependencyAttempts,
    ) {
        $this->dependencyAttempts = &$dependencyAttempts;
    }

    public function name(): string
    {
        return $this->stepName;
    }

    public function execute(UpgradeContext $context): StepResult
    {
        if ($this->stepName !== 'dependencies') {
            return StepResult::successful(message: $this->stepName.' previewed');
        }

        $manifest = $this->decodeManifest($context->workingDirectory.'/composer.json');

        $planner = new ConstraintPlanner(
            new CompatibilityMatrix(dirname(__DIR__, 3).'/resources/compat/packages.json'),
            dirname(__DIR__, 3).'/resources/compat/removals.json',
        );
        $requestedPolicy = $context->option('constraintPolicy');
        $requestedPolicy = is_string($requestedPolicy) ? $requestedPolicy : null;
        $decisions = $planner->planAll($context->toMajor(), $manifest, [], $requestedPolicy);
        $decision = $decisions[0] ?? null;

        if (! $decision instanceof DependencyDecision) {
            throw new \RuntimeException('The test manifest must produce a dependency decision.');
        }

        $this->captures->record([
            'options' => $context->options,
            'policy' => $planner->effectiveConstraintPolicy($manifest, $requestedPolicy),
            'proposed' => $decision->proposed,
        ]);

        if ($this->dependencyAttempts++ === 0) {
            return StepResult::failed('Pause before dependency completion.', exitCode: 3);
        }

        return StepResult::successful(message: 'Dependencies resumed.');
    }

    /** @return array<string, mixed> */
    private function decodeManifest(string $path): array
    {
        $decoded = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);

        if (! is_array($decoded)) {
            throw new \RuntimeException('The test manifest must decode to an array.');
        }

        $manifest = [];

        foreach ($decoded as $key => $value) {
            if (! is_string($key)) {
                throw new \RuntimeException('The test manifest must use string keys.');
            }

            $manifest[$key] = $value;
        }

        return $manifest;
    }
}

/** @internal */
final class SkeletonContinueProbeState
{
    public bool $sawChangedFiles = false;
}

/** @internal */
final class SkeletonContinueProbeStep implements StepInterface
{
    public function __construct(
        private readonly string $stepName,
        private readonly SkeletonContinueProbeState $state,
    ) {}

    public function name(): string
    {
        return $this->stepName;
    }

    public function execute(UpgradeContext $context): StepResult
    {
        if ($this->stepName === 'verify') {
            $changedFiles = $context->option('changedFiles', []);
            $this->state->sawChangedFiles = is_array($changedFiles)
                && in_array('custom.txt', $changedFiles, true);
        }

        return StepResult::successful(message: $this->stepName.' completed');
    }
}
