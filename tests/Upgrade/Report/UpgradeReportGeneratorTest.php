<?php

declare(strict_types=1);

namespace MuhammadSadeeq\LaravelUpgradesRector\Tests\Upgrade\Report;

use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Orchestrator\StepExecutionResult;
use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Orchestrator\UpgradePlan;
use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Report\FindingCollector;
use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Report\ReportWriter;
use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Report\UpgradeReportGenerator;
use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Step\StepResult;
use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Step\UpgradeContext;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class UpgradeReportGeneratorTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/laravel-upgrade-report-'.bin2hex(random_bytes(5));
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->directory);
    }

    public function test_generates_root_markdown_and_internal_json_from_accumulated_findings(): void
    {
        mkdir($this->directory.'/.laravel-upgrade', 0777, true);
        $collector = new FindingCollector;
        $collector->add('laravelUpgrade.11.example', 'medium', 11, 'app/Test.php', 12, 'Review this change.');
        $collector->writeJsonl($this->directory.'/.laravel-upgrade/findings.jsonl');

        $result = (new UpgradeReportGenerator)->generate(new UpgradeContext(
            $this->directory,
            new UpgradePlan(10, 11),
            'run-1',
        ));

        self::assertSame('generated', $result['status']);
        self::assertFileExists($this->directory.'/UPGRADE-REPORT.md');
        self::assertFileExists($this->directory.'/.laravel-upgrade/report.json');
        self::assertStringContainsString('Review this change.', (string) file_get_contents($this->directory.'/UPGRADE-REPORT.md'));
        self::assertStringContainsString('laravelUpgrade.11.example', (string) file_get_contents($this->directory.'/.laravel-upgrade/report.json'));
        self::assertSame([], glob($this->directory.'/.laravel-upgrade/.upgrade-report-*') ?: []);
    }

    public function test_report_json_preserves_low_confidence_advisory_findings(): void
    {
        mkdir($this->directory.'/.laravel-upgrade', 0777, true);
        $collector = new FindingCollector;
        $collector->add(
            'laravelUpgrade.doctrineRemovedMethods',
            'medium',
            11,
            'app/Database.php',
            7,
            'getDoctrineSomethingElse() was removed from Laravel 11 (low-confidence).',
            confidence: 'low',
        );
        $collector->writeJsonl($this->directory.'/.laravel-upgrade/findings.jsonl');

        (new UpgradeReportGenerator)->generate(new UpgradeContext(
            $this->directory,
            new UpgradePlan(10, 11),
            'run-low-confidence',
        ));

        $contents = file_get_contents($this->directory.'/.laravel-upgrade/report.json');
        self::assertIsString($contents);
        $report = json_decode($contents, true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($report);
        $findings = $report['findings'] ?? null;
        self::assertIsArray($findings);
        $finding = $findings[0] ?? null;
        self::assertIsArray($finding);
        self::assertSame('low', $finding['confidence'] ?? null);
    }

    public function test_report_json_preserves_required_action_findings(): void
    {
        mkdir($this->directory.'/.laravel-upgrade', 0777, true);
        $collector = new FindingCollector;
        $collector->add(
            'laravelUpgrade.contractTodo',
            'high',
            13,
            'app/Store.php',
            8,
            'A generated contract marker remains.',
            'Implement the contract method.',
            'https://laravel.com/docs/13.x/upgrade',
            requiresAction: true,
        );
        $collector->writeJsonl($this->directory.'/.laravel-upgrade/findings.jsonl');

        (new UpgradeReportGenerator)->generate(new UpgradeContext(
            $this->directory,
            new UpgradePlan(12, 13),
            'run-required-action',
        ));

        $contents = file_get_contents($this->directory.'/.laravel-upgrade/report.json');
        self::assertIsString($contents);
        $report = json_decode($contents, true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($report);
        $findings = $report['findings'] ?? null;
        self::assertIsArray($findings);
        $finding = $findings[0] ?? null;
        self::assertIsArray($finding);
        self::assertTrue($finding['requiresAction'] ?? false);
    }

    public function test_manual_actions_include_required_medium_findings_and_exclude_auto_fixed_findings(): void
    {
        mkdir($this->directory, 0777, true);
        $writer = new ReportWriter;
        $writer->writeMarkdownReport([
            'project' => ['from' => 12, 'to' => 13],
            'findings' => [
                [
                    'ruleId' => 'rule.autoFixedHigh',
                    'severity' => 'high',
                    'file' => 'app/Fixed.php',
                    'line' => 4,
                    'message' => 'This high finding was fixed automatically.',
                    'action' => 'No manual action should be shown.',
                    'autoFixed' => true,
                ],
                [
                    'ruleId' => 'rule.requiredMedium',
                    'severity' => 'medium',
                    'file' => 'app/Contract.php',
                    'line' => 6,
                    'message' => 'This medium finding requires action.',
                    'action' => 'Implement the contract method.',
                    'requiresAction' => true,
                    'autoFixed' => false,
                ],
                [
                    'ruleId' => 'rule.manualHigh',
                    'severity' => 'high',
                    'file' => 'app/Manual.php',
                    'line' => 5,
                    'message' => 'This high finding remains manual.',
                    'action' => 'Fix the high finding.',
                    'autoFixed' => false,
                ],
                [
                    'ruleId' => 'rule.advisoryMedium',
                    'severity' => 'medium',
                    'file' => 'app/Advisory.php',
                    'line' => 7,
                    'message' => 'This medium finding is advisory only.',
                    'action' => 'Consider this advisory.',
                    'autoFixed' => false,
                ],
            ],
            'steps' => [],
            'dependencies' => [],
            'codeChanges' => [],
            'skeleton' => [],
            'verification' => [],
            'whatToolDidNotDo' => [],
        ], $this->directory.'/UPGRADE-REPORT.md');

        $markdown = (string) file_get_contents($this->directory.'/UPGRADE-REPORT.md');
        $manualStart = strpos($markdown, "## Manual actions\n\n");
        $dependenciesStart = strpos($markdown, "## Dependencies\n\n");
        self::assertIsInt($manualStart);
        self::assertIsInt($dependenciesStart);
        $manual = substr($markdown, $manualStart, $dependenciesStart - $manualStart);
        self::assertStringContainsString('This high finding remains manual.', $manual);
        self::assertStringContainsString('This medium finding requires action.', $manual);
        self::assertStringNotContainsString('This high finding was fixed automatically.', $manual);
        self::assertStringNotContainsString('This medium finding is advisory only.', $manual);
        self::assertStringNotContainsString('None identified.', $manual);
        $highPosition = strpos($manual, 'This high finding remains manual.');
        $mediumPosition = strpos($manual, 'This medium finding requires action.');
        self::assertIsInt($highPosition);
        self::assertIsInt($mediumPosition);
        self::assertLessThan($mediumPosition, $highPosition);
    }

    public function test_report_metadata_uses_the_overall_plan_during_a_later_transition(): void
    {
        mkdir($this->directory.'/.laravel-upgrade', 0777, true);
        $context = new UpgradeContext(
            $this->directory,
            new UpgradePlan(10, 13),
            'run-1',
            activeFromMajor: 11,
            activeToMajor: 12,
        );

        $result = (new UpgradeReportGenerator)->generate($context);

        self::assertSame('generated', $result['status']);
        $contents = file_get_contents($this->directory.'/.laravel-upgrade/report.json');
        self::assertIsString($contents);
        $report = json_decode($contents, true);
        self::assertIsArray($report);
        $project = $report['project'] ?? null;
        self::assertIsArray($project);
        self::assertSame('10', $project['from'] ?? null);
        self::assertSame('13', $project['to'] ?? null);
    }

    public function test_finished_at_is_only_set_for_the_overall_final_transition(): void
    {
        mkdir($this->directory.'/.laravel-upgrade', 0777, true);
        $generator = new UpgradeReportGenerator;
        $plan = new UpgradePlan(10, 13);

        foreach ([
            [10, 11, true],
            [11, 12, true],
            [12, 13, false],
        ] as [$from, $to, $expectNull]) {
            $generator->generate(new UpgradeContext(
                $this->directory,
                $plan,
                'run-1',
                activeFromMajor: $from,
                activeToMajor: $to,
            ));

            $contents = file_get_contents($this->directory.'/.laravel-upgrade/report.json');
            self::assertIsString($contents);
            $report = json_decode($contents, true);
            self::assertIsArray($report);
            self::assertArrayHasKey('finishedAt', $report);
            self::assertSame($expectNull, $report['finishedAt'] === null);
            self::assertIsString($report['updatedAt'] ?? null);
        }
    }

    public function test_plan_mode_is_a_no_write_report_preview(): void
    {
        $result = (new UpgradeReportGenerator)->generate(new UpgradeContext(
            $this->directory,
            new UpgradePlan(10, 11, true),
            'plan-1',
        ));

        self::assertSame(['status' => 'skipped', 'reason' => 'plan-mode'], $result);
        self::assertDirectoryDoesNotExist($this->directory);
    }

    public function test_record_step_accumulates_transitions_and_renders_appendix_sections_after_failure(): void
    {
        mkdir($this->directory.'/.laravel-upgrade', 0777, true);
        $generator = new UpgradeReportGenerator;
        $plan = new UpgradePlan(10, 13);
        $dependencyContext = new UpgradeContext(
            $this->directory,
            $plan,
            'run-1',
            activeFromMajor: 10,
            activeToMajor: 11,
        );

        $generator->recordStep($dependencyContext, new StepExecutionResult(
            '10->11',
            10,
            11,
            'dependencies',
            StepResult::successful(
                changedFiles: ['composer.json'],
                message: 'Dependency plan recorded.',
                data: [
                    'decisions' => [[
                        'package' => 'laravel/framework',
                        'section' => 'require',
                        'from' => '^10.0',
                        'to' => '^11.0',
                        'reason' => 'matrix',
                    ]],
                ],
            ),
        ));

        $generator->recordStep(new UpgradeContext(
            $this->directory,
            new UpgradePlan(11, 13),
            'run-1',
            activeFromMajor: 11,
            activeToMajor: 12,
        ), new StepExecutionResult(
            '11->12',
            11,
            12,
            'code',
            StepResult::successful(
                changedFiles: ['app/Example.php'],
                message: 'Code changes applied.',
                data: [
                    'appliedRuleCounts' => ['ExampleRule' => 2],
                ],
            ),
        ));

        $generator->recordStep(new UpgradeContext(
            $this->directory,
            $plan,
            'run-1',
            activeFromMajor: 11,
            activeToMajor: 12,
        ), new StepExecutionResult(
            '11->12',
            11,
            12,
            'verify',
            StepResult::failed(
                message: 'Tests failed.',
                findingsCount: 1,
                data: [
                    'findings' => [[
                        'id' => 'f-0001',
                        'ruleId' => 'laravelUpgrade.12.tests',
                        'severity' => 'high',
                        'laravelVersion' => 12,
                        'file' => 'tests/ExampleTest.php',
                        'line' => 18,
                        'message' => 'Review the failed test.',
                        'action' => 'Fix the test before continuing.',
                        'guideUrl' => 'https://laravel.com/docs/12.x/upgrade',
                    ]],
                    'checks' => ['tests' => false],
                ],
                exitCode: 1,
            ),
        ));

        $contents = file_get_contents($this->directory.'/.laravel-upgrade/report.json');
        self::assertIsString($contents);
        $report = json_decode($contents, true);
        self::assertIsArray($report);
        self::assertSame(1, $report['schemaVersion'] ?? null);
        self::assertSame('run-1', $report['runId'] ?? null);
        $steps = $report['steps'] ?? null;
        self::assertIsArray($steps);
        self::assertCount(3, $steps);
        $dependencies = $report['dependencies'] ?? null;
        self::assertIsArray($dependencies);
        self::assertCount(1, $dependencies);
        $dependency = $dependencies[0] ?? null;
        self::assertIsArray($dependency);
        self::assertSame('^10.0', $dependency['from'] ?? null);
        self::assertSame('^11.0', $dependency['to'] ?? null);
        self::assertNull($dependency['installed'] ?? null);
        self::assertArrayNotHasKey('current', $dependency);
        self::assertArrayNotHasKey('proposed', $dependency);
        $codeChanges = $report['codeChanges'] ?? null;
        self::assertIsArray($codeChanges);
        self::assertCount(1, $codeChanges);
        $failedStep = $steps[2] ?? null;
        self::assertIsArray($failedStep);
        self::assertSame('failed', $failedStep['status'] ?? null);
        $findings = $report['findings'] ?? null;
        self::assertIsArray($findings);
        $finding = $findings[0] ?? null;
        self::assertIsArray($finding);
        self::assertSame('laravelUpgrade.12.tests', $finding['ruleId'] ?? null);
        $verification = $report['verification'] ?? null;
        self::assertIsArray($verification);
        self::assertArrayHasKey('tests', $verification);
        $verificationHistory = $report['verificationHistory'] ?? null;
        self::assertIsArray($verificationHistory);
        self::assertCount(1, $verificationHistory);

        $markdown = file_get_contents($this->directory.'/UPGRADE-REPORT.md');
        self::assertIsString($markdown);
        $headings = [
            '## Summary',
            '## Manual actions',
            '## Dependencies',
            '## Code changes',
            '## Skeleton/config',
            '## Advisories',
            '## Verification',
            '## What the tool did not do',
        ];
        $positions = [];

        foreach ($headings as $heading) {
            $position = strpos($markdown, $heading);
            self::assertNotFalse($position);
            $positions[] = $position;
        }

        $sortedPositions = $positions;
        sort($sortedPositions);
        self::assertSame($sortedPositions, $positions);
        self::assertStringContainsString('Review the failed test.', $markdown);
    }

    public function test_dependency_solver_failure_is_rendered_as_a_high_manual_action(): void
    {
        mkdir($this->directory.'/.laravel-upgrade', 0777, true);
        $context = new UpgradeContext(
            $this->directory,
            new UpgradePlan(10, 11),
            'solver-failure-run',
        );
        $finding = [
            'id' => 'dependency-solver-11',
            'ruleId' => 'laravelUpgrade.dependencySolver',
            'severity' => 'high',
            'laravelVersion' => 11,
            'file' => 'composer.json',
            'line' => 1,
            'message' => 'Composer blocker output: package conflict.',
            'action' => 'Resolve the constraint and run vendor/bin/laravel-upgrade continue.',
            'guideUrl' => 'https://getcomposer.org/doc/03-cli.md#prohibits',
        ];

        (new UpgradeReportGenerator)->recordStep($context, new StepExecutionResult(
            '10->11',
            10,
            11,
            'dependencies',
            StepResult::failed(
                message: 'Composer solver dry-run failed.',
                changedFiles: ['composer.json'],
                findingsCount: 1,
                data: [
                    'manifestMutated' => true,
                    'solverFailure' => true,
                    'findings' => [$finding],
                ],
                exitCode: 3,
            ),
        ));

        $markdown = file_get_contents($this->directory.'/UPGRADE-REPORT.md');
        self::assertIsString($markdown);
        self::assertStringContainsString('Composer blocker output: package conflict.', $markdown);
        self::assertStringContainsString('run vendor/bin/laravel-upgrade continue.', $markdown);
        self::assertStringNotContainsString('None identified.', $markdown);
    }

    public function test_report_projects_valid_nested_process_commands_and_ignores_empty_or_malformed_argv(): void
    {
        mkdir($this->directory.'/.laravel-upgrade', 0777, true);
        $context = new UpgradeContext(
            $this->directory,
            new UpgradePlan(10, 11),
            'process-report-run',
        );

        (new UpgradeReportGenerator)->recordStep($context, new StepExecutionResult(
            '10->11',
            10,
            11,
            'dependencies',
            StepResult::failed(
                message: 'Composer solver dry-run failed.',
                data: [
                    'processes' => [
                        [
                            'command' => [],
                            'exitCode' => 0,
                        ],
                        [
                            'command' => ['/usr/local/bin/composer', 'validate', '--strict', '--no-check-lock'],
                            'exitCode' => 0,
                            'output' => 'valid',
                        ],
                        [
                            'command' => ['/usr/local/bin/composer', 'update', '--dry-run', '--with-all-dependencies'],
                            'exitCode' => 2,
                            'output' => 'blocked',
                        ],
                        [
                            'command' => ['composer', 123],
                            'exitCode' => 0,
                        ],
                        [
                            'command' => ['binary' => 'composer', 'argument' => 'validate'],
                            'exitCode' => 0,
                        ],
                    ],
                    'nested' => [
                        'process' => [
                            'command' => ['php', 'artisan', 'about'],
                            'exitCode' => 0,
                        ],
                    ],
                ],
                exitCode: 3,
            ),
        ));

        $contents = file_get_contents($this->directory.'/.laravel-upgrade/report.json');
        self::assertIsString($contents);
        $report = json_decode($contents, true);
        self::assertIsArray($report);
        $steps = $report['steps'] ?? null;
        self::assertIsArray($steps);
        $step = $steps[0] ?? null;
        self::assertIsArray($step);
        $commands = $step['commands'] ?? null;
        self::assertIsArray($commands);
        self::assertCount(3, $commands);
        self::assertSame([
            'cmd' => '/usr/local/bin/composer validate --strict --no-check-lock',
            'argv' => ['/usr/local/bin/composer', 'validate', '--strict', '--no-check-lock'],
            'exit' => 0,
        ], $commands[0] ?? null);
        $secondCommand = $commands[1] ?? null;
        self::assertIsArray($secondCommand);
        self::assertSame(2, $secondCommand['exit'] ?? null);
        $thirdCommand = $commands[2] ?? null;
        self::assertIsArray($thirdCommand);
        self::assertSame('php artisan about', $thirdCommand['cmd'] ?? null);
    }

    public function test_successful_preflight_composer_version_survives_failed_step_and_report_reload(): void
    {
        mkdir($this->directory.'/.laravel-upgrade', 0777, true);
        $context = new UpgradeContext(
            $this->directory,
            new UpgradePlan(10, 11),
            'composer-metadata-run',
        );
        $generator = new UpgradeReportGenerator;

        $generator->recordStep($context, new StepExecutionResult(
            '10->11',
            10,
            11,
            'preflight',
            StepResult::successful(data: [
                'composer' => '2.6.0',
                'php' => '8.4.16',
            ]),
        ));

        self::assertSame('2.6.0', $this->reportProjectComposer());

        $generator->recordStep($context, new StepExecutionResult(
            '10->11',
            10,
            11,
            'dependencies',
            StepResult::failed(
                message: 'Composer solver dry-run failed.',
                data: ['solverFailure' => true],
                exitCode: 3,
            ),
        ));

        self::assertSame('2.6.0', $this->reportProjectComposer());

        $reloaded = new UpgradeReportGenerator;
        $reloaded->generate($context);

        self::assertSame('2.6.0', $this->reportProjectComposer());
    }

    public function test_report_identity_preserves_metadata_variants_and_collapses_exact_duplicates(): void
    {
        mkdir($this->directory.'/.laravel-upgrade', 0777, true);
        $generator = new UpgradeReportGenerator;
        $context = new UpgradeContext(
            $this->directory,
            new UpgradePlan(10, 11),
            'run-1',
            activeFromMajor: 10,
            activeToMajor: 11,
        );
        $finding = static fn (string $severity, string $action): array => [
            'ruleId' => 'rule.same',
            'severity' => $severity,
            'laravelVersion' => 11,
            'file' => 'app/Example.php',
            'line' => 4,
            'message' => 'Same finding.',
            'action' => $action,
            'guideUrl' => 'https://example.test',
            'autoFixed' => false,
            'confidence' => 'high',
        ];

        foreach ([
            ['advisories', [$finding('info', 'First guidance.')]],
            ['verify', [$finding('medium', 'Second guidance.')]],
            ['post', [$finding('info', 'First guidance.')]],
        ] as [$step, $findings]) {
            $generator->recordStep($context, new StepExecutionResult(
                '10->11',
                10,
                11,
                $step,
                StepResult::successful(
                    findingsCount: 1,
                    data: ['findings' => $findings],
                ),
            ));
        }

        $contents = file_get_contents($this->directory.'/.laravel-upgrade/report.json');
        self::assertIsString($contents);
        $report = json_decode($contents, true);
        self::assertIsArray($report);
        $findings = $report['findings'] ?? null;
        self::assertIsArray($findings);
        self::assertCount(2, $findings);
        self::assertSame(['info', 'medium'], array_column($findings, 'severity'));
    }

    public function test_completed_advisory_snapshot_retires_stale_jsonl_findings_on_regeneration(): void
    {
        mkdir($this->directory.'/.laravel-upgrade', 0777, true);
        $generator = new UpgradeReportGenerator;
        $context = new UpgradeContext($this->directory, new UpgradePlan(10, 11), 'snapshot-run');
        $finding = $this->finding('contract-todo', 'laravelUpgrade.contractTodo', 11, 'Generated contract TODO remains.');
        file_put_contents(
            $this->directory.'/.laravel-upgrade/findings.jsonl',
            json_encode($finding, JSON_THROW_ON_ERROR)."\n",
        );

        $generator->recordStep($context, new StepExecutionResult(
            '10->11',
            10,
            11,
            'advisories',
            StepResult::successful(
                findingsCount: 1,
                data: [
                    'findings' => [$finding],
                    'findingSnapshot' => $this->findingSnapshot(contract: [$finding]),
                ],
            ),
        ));
        $generator->recordStep($context, new StepExecutionResult(
            '10->11',
            10,
            11,
            'advisories',
            StepResult::successful(
                data: [
                    'findings' => [],
                    'findingSnapshot' => $this->findingSnapshot(),
                ],
            ),
        ));

        $report = $this->readReport();
        self::assertSame([], $report['findings'] ?? null);
        $resolved = $report['resolvedFindings'] ?? null;
        self::assertIsArray($resolved);
        self::assertCount(1, $resolved);
        $resolvedFinding = $resolved[0] ?? null;
        self::assertIsArray($resolvedFinding);
        self::assertSame('contract-todo', $resolvedFinding['id'] ?? null);

        $generator->generate($context);
        self::assertSame([], $this->readReport()['findings'] ?? null);
        $generator->regenerate($this->directory);
        self::assertStringNotContainsString(
            'Generated contract TODO remains.',
            (string) file_get_contents($this->directory.'/UPGRADE-REPORT.md'),
        );
    }

    public function test_incomplete_and_repeated_failed_advisory_results_preserve_prior_findings(): void
    {
        mkdir($this->directory.'/.laravel-upgrade', 0777, true);
        $generator = new UpgradeReportGenerator;
        $context = new UpgradeContext($this->directory, new UpgradePlan(10, 11), 'failed-snapshot-run');
        $prior = $this->finding('prior', 'laravelUpgrade.prior', 11, 'Prior advisory.');
        $firstFailure = $this->finding('first-failure', 'laravelUpgrade.failure', 11, 'First failed review.');
        $secondFailure = $this->finding('second-failure', 'laravelUpgrade.failure', 11, 'Corrected failed review.');

        $generator->recordStep($context, new StepExecutionResult(
            '10->11',
            10,
            11,
            'advisories',
            StepResult::successful(
                findingsCount: 1,
                data: [
                    'findings' => [$prior],
                    'findingSnapshot' => $this->findingSnapshot(phpstan: [$prior]),
                ],
            ),
        ));
        $generator->recordStep($context, new StepExecutionResult(
            '10->11',
            10,
            11,
            'advisories',
            StepResult::failed(
                findingsCount: 1,
                data: ['findings' => [$firstFailure]],
                exitCode: 2,
            ),
        ));
        $generator->recordStep($context, new StepExecutionResult(
            '10->11',
            10,
            11,
            'advisories',
            StepResult::failed(
                findingsCount: 1,
                data: ['findings' => [$secondFailure]],
                exitCode: 2,
            ),
        ));

        $report = $this->readReport();
        $findings = $report['findings'] ?? null;
        self::assertIsArray($findings);
        self::assertSame(
            ['prior', 'first-failure', 'second-failure'],
            array_column($findings, 'id'),
        );

        $generator->recordStep($context, new StepExecutionResult(
            '10->11',
            10,
            11,
            'advisories',
            StepResult::successful(
                data: [
                    'findings' => [],
                    'findingSnapshot' => [
                        'complete' => true,
                        'sources' => [
                            'phpstan' => [
                                'scope' => 'transition',
                                'complete' => false,
                                'findings' => [],
                            ],
                        ],
                    ],
                ],
            ),
        ));

        $report = $this->readReport();
        $findings = $report['findings'] ?? null;
        self::assertIsArray($findings);
        self::assertSame(
            ['prior', 'first-failure', 'second-failure'],
            array_column($findings, 'id'),
        );
        self::assertSame([], $report['resolvedFindings'] ?? null);
    }

    public function test_complete_ownership_survives_partial_retry_and_resolves_findings_first_seen_there(): void
    {
        mkdir($this->directory.'/.laravel-upgrade', 0777, true);
        $generator = new UpgradeReportGenerator;
        $context = new UpgradeContext($this->directory, new UpgradePlan(10, 11), 'partial-history-run');
        $completeFinding = $this->finding('complete', 'laravelUpgrade.phpstan', 11, 'Complete advisory.');
        $partialFinding = $this->finding('partial', 'laravelUpgrade.phpstan', 11, 'Partial advisory.');

        $generator->recordStep($context, new StepExecutionResult(
            '10->11',
            10,
            11,
            'advisories',
            StepResult::successful(
                findingsCount: 1,
                data: [
                    'findings' => [$completeFinding],
                    'findingSnapshot' => $this->findingSnapshot(phpstan: [$completeFinding]),
                ],
            ),
        ));
        $generator->recordStep($context, new StepExecutionResult(
            '10->11',
            10,
            11,
            'advisories',
            StepResult::successful(
                findingsCount: 2,
                data: [
                    'findings' => [$completeFinding, $partialFinding],
                    'findingSnapshot' => $this->findingSnapshot(
                        phpstan: [$completeFinding, $partialFinding],
                        transitionComplete: false,
                    ),
                ],
            ),
        ));

        $report = $this->readReport();
        self::assertSame(['complete', 'partial'], $this->findingIds($report['findings'] ?? null));

        $generator->recordStep($context, new StepExecutionResult(
            '10->11',
            10,
            11,
            'advisories',
            StepResult::successful(
                data: [
                    'findings' => [],
                    'findingSnapshot' => $this->findingSnapshot(),
                ],
            ),
        ));

        $report = $this->readReport();
        self::assertSame([], $report['findings'] ?? null);
        self::assertSame(['complete', 'partial'], $this->findingIds($report['resolvedFindings'] ?? null));
    }

    public function test_complete_ownership_survives_hard_failed_retry_until_a_clean_scan(): void
    {
        mkdir($this->directory.'/.laravel-upgrade', 0777, true);
        $generator = new UpgradeReportGenerator;
        $context = new UpgradeContext($this->directory, new UpgradePlan(10, 11), 'failed-history-run');
        $completeFinding = $this->finding('complete', 'laravelUpgrade.phpstan', 11, 'Complete advisory.');
        $failedFinding = $this->finding('failed', 'laravelUpgrade.phpstan', 11, 'Failed-attempt advisory.');

        $generator->recordStep($context, new StepExecutionResult(
            '10->11',
            10,
            11,
            'advisories',
            StepResult::successful(
                findingsCount: 1,
                data: [
                    'findings' => [$completeFinding],
                    'findingSnapshot' => $this->findingSnapshot(phpstan: [$completeFinding]),
                ],
            ),
        ));
        $generator->recordStep($context, new StepExecutionResult(
            '10->11',
            10,
            11,
            'advisories',
            StepResult::failed(
                message: 'Analysis interrupted.',
                findingsCount: 1,
                data: ['findings' => [$failedFinding]],
                exitCode: 2,
            ),
        ));

        $report = $this->readReport();
        self::assertSame(['complete', 'failed'], $this->findingIds($report['findings'] ?? null));
        self::assertSame([], $report['resolvedFindings'] ?? null);

        $generator->recordStep($context, new StepExecutionResult(
            '10->11',
            10,
            11,
            'advisories',
            StepResult::successful(
                data: [
                    'findings' => [],
                    'findingSnapshot' => $this->findingSnapshot(),
                ],
            ),
        ));

        $report = $this->readReport();
        self::assertSame([], $report['findings'] ?? null);
        self::assertSame(['complete', 'failed'], $this->findingIds($report['resolvedFindings'] ?? null));
    }

    public function test_strict_review_failed_snapshots_remain_authoritative_for_reconciliation(): void
    {
        mkdir($this->directory.'/.laravel-upgrade', 0777, true);
        $generator = new UpgradeReportGenerator;
        $context = new UpgradeContext($this->directory, new UpgradePlan(10, 11), 'strict-history-run');
        $first = $this->finding('first', 'laravelUpgrade.phpstan', 11, 'First strict advisory.');
        $second = $this->finding('second', 'laravelUpgrade.phpstan', 11, 'Second strict advisory.');
        $strictData = static function (array $findings, array $snapshot): array {
            return [
                'findings' => $findings,
                'findingSnapshot' => $snapshot,
                'strictPolicy' => [
                    'originalStatus' => 'ok',
                    'check' => 'manual-review',
                    'status' => 'review-required',
                ],
            ];
        };

        foreach ([[$first, 'First strict review.'], [$second, 'Second strict review.']] as [$finding, $message]) {
            $generator->recordStep($context, new StepExecutionResult(
                '10->11',
                10,
                11,
                'advisories',
                StepResult::failed(
                    message: $message,
                    findingsCount: 1,
                    data: $strictData([$finding], $this->findingSnapshot(phpstan: [$finding])),
                    exitCode: 1,
                ),
            ));
        }

        $report = $this->readReport();
        self::assertSame(['second'], $this->findingIds($report['findings'] ?? null));
        self::assertSame(['first'], $this->findingIds($report['resolvedFindings'] ?? null));
    }

    public function test_true_failed_snapshot_is_not_treated_as_authoritative(): void
    {
        mkdir($this->directory.'/.laravel-upgrade', 0777, true);
        $generator = new UpgradeReportGenerator;
        $context = new UpgradeContext($this->directory, new UpgradePlan(10, 11), 'fabricated-failure-run');
        $prior = $this->finding('prior', 'laravelUpgrade.phpstan', 11, 'Prior advisory.');
        $failed = $this->finding('failed', 'laravelUpgrade.phpstan', 11, 'Failed snapshot advisory.');

        $generator->recordStep($context, new StepExecutionResult(
            '10->11',
            10,
            11,
            'advisories',
            StepResult::successful(
                findingsCount: 1,
                data: [
                    'findings' => [$prior],
                    'findingSnapshot' => $this->findingSnapshot(phpstan: [$prior]),
                ],
            ),
        ));
        $generator->recordStep($context, new StepExecutionResult(
            '10->11',
            10,
            11,
            'advisories',
            StepResult::failed(
                message: 'Analysis failed.',
                findingsCount: 1,
                data: [
                    'findings' => [$failed],
                    'findingSnapshot' => $this->findingSnapshot(phpstan: [$failed]),
                ],
                exitCode: 2,
            ),
        ));

        $report = $this->readReport();
        self::assertSame(['prior', 'failed'], $this->findingIds($report['findings'] ?? null));
        self::assertSame([], $report['resolvedFindings'] ?? null);
    }

    public function test_partial_advisory_snapshot_only_retires_the_scanned_source(): void
    {
        mkdir($this->directory.'/.laravel-upgrade', 0777, true);
        $generator = new UpgradeReportGenerator;
        $context = new UpgradeContext($this->directory, new UpgradePlan(10, 11), 'partial-snapshot-run');
        $transitionFinding = $this->finding('transition', 'laravelUpgrade.phpstan', 11, 'Unscanned transition advisory.');
        $contractFinding = $this->finding('contract', 'laravelUpgrade.contractTodo', 11, 'Scanned contract TODO.');

        $generator->recordStep($context, new StepExecutionResult(
            '10->11',
            10,
            11,
            'advisories',
            StepResult::successful(
                findingsCount: 2,
                data: [
                    'findings' => [$transitionFinding, $contractFinding],
                    'findingSnapshot' => $this->findingSnapshot(
                        phpstan: [$transitionFinding],
                        contract: [$contractFinding],
                    ),
                ],
            ),
        ));
        $generator->recordStep($context, new StepExecutionResult(
            '10->11',
            10,
            11,
            'advisories',
            StepResult::successful(
                data: [
                    'findings' => [],
                    'findingSnapshot' => [
                        'complete' => true,
                        'sources' => [
                            'phpstan' => [
                                'scope' => 'transition',
                                'complete' => false,
                                'findings' => [],
                            ],
                            'contractTodo' => [
                                'scope' => 'cumulative',
                                'complete' => true,
                                'findings' => [],
                            ],
                        ],
                    ],
                ],
            ),
        ));

        $report = $this->readReport();
        $findings = $report['findings'] ?? null;
        $resolved = $report['resolvedFindings'] ?? null;
        self::assertIsArray($findings);
        self::assertIsArray($resolved);
        self::assertContains('transition', array_column($findings, 'id'));
        self::assertNotContains('contract', array_column($findings, 'id'));
        self::assertContains('contract', array_column($resolved, 'id'));
        self::assertNotContains('transition', array_column($resolved, 'id'));
    }

    public function test_completed_retry_after_failed_advisory_keeps_snapshot_ownership_for_resolution(): void
    {
        mkdir($this->directory.'/.laravel-upgrade', 0777, true);
        $generator = new UpgradeReportGenerator;
        $context = new UpgradeContext($this->directory, new UpgradePlan(10, 11), 'recovery-snapshot-run');
        $finding = $this->finding('recovery', 'laravelUpgrade.recovery', 11, 'Recovery advisory.');

        $generator->recordStep($context, new StepExecutionResult(
            '10->11',
            10,
            11,
            'advisories',
            StepResult::successful(
                findingsCount: 1,
                data: [
                    'findings' => [$finding],
                    'findingSnapshot' => $this->findingSnapshot(phpstan: [$finding]),
                ],
            ),
        ));
        $generator->recordStep($context, new StepExecutionResult(
            '10->11',
            10,
            11,
            'advisories',
            StepResult::failed(message: 'Analysis interrupted.', exitCode: 2),
        ));

        $report = $this->readReport();
        $findings = $report['findings'] ?? null;
        self::assertIsArray($findings);
        self::assertContains('recovery', array_column($findings, 'id'));

        $generator->recordStep($context, new StepExecutionResult(
            '10->11',
            10,
            11,
            'advisories',
            StepResult::successful(
                data: [
                    'findings' => [],
                    'findingSnapshot' => $this->findingSnapshot(),
                ],
            ),
        ));

        $report = $this->readReport();
        self::assertSame([], $report['findings'] ?? null);
        $resolved = $report['resolvedFindings'] ?? null;
        self::assertIsArray($resolved);
        self::assertContains('recovery', array_column($resolved, 'id'));
    }

    public function test_cumulative_contract_resolution_preserves_other_transitions_and_allows_reintroduction(): void
    {
        mkdir($this->directory.'/.laravel-upgrade', 0777, true);
        $generator = new UpgradeReportGenerator;
        $plan = new UpgradePlan(10, 13);
        $oldContext = new UpgradeContext($this->directory, $plan, 'cumulative-run', activeFromMajor: 10, activeToMajor: 11);
        $middleContext = new UpgradeContext($this->directory, $plan, 'cumulative-run', activeFromMajor: 11, activeToMajor: 12);
        $finalContext = new UpgradeContext($this->directory, $plan, 'cumulative-run', activeFromMajor: 12, activeToMajor: 13);
        $contract = $this->finding('contract-todo', 'laravelUpgrade.contractTodo', 11, 'Generated contract TODO remains.');
        $priorTransition = $this->finding('prior-transition', 'laravelUpgrade.phpstan', 11, 'Prior transition advisory.');
        $unrelated = $this->finding('unrelated', 'laravelUpgrade.verify', 11, 'Unrelated verification finding.');

        $generator->recordStep($oldContext, new StepExecutionResult(
            '10->11',
            10,
            11,
            'advisories',
            StepResult::successful(
                findingsCount: 2,
                data: [
                    'findings' => [$priorTransition, $contract],
                    'findingSnapshot' => $this->findingSnapshot(phpstan: [$priorTransition], contract: [$contract]),
                ],
            ),
        ));
        $generator->recordStep($oldContext, new StepExecutionResult(
            '10->11',
            10,
            11,
            'verify',
            StepResult::successful(findingsCount: 1, data: ['findings' => [$unrelated]]),
        ));
        $generator->recordStep($middleContext, new StepExecutionResult(
            '11->12',
            11,
            12,
            'advisories',
            StepResult::successful(
                data: [
                    'findings' => [],
                    'findingSnapshot' => $this->findingSnapshot(),
                ],
            ),
        ));

        $report = $this->readReport();
        $findings = $report['findings'] ?? null;
        $resolved = $report['resolvedFindings'] ?? null;
        self::assertIsArray($findings);
        self::assertIsArray($resolved);
        self::assertNotContains('contract-todo', array_column($findings, 'id'));
        self::assertContains('prior-transition', array_column($findings, 'id'));
        self::assertContains('unrelated', array_column($findings, 'id'));
        self::assertContains('contract-todo', array_column($resolved, 'id'));

        $generator->recordStep($finalContext, new StepExecutionResult(
            '12->13',
            12,
            13,
            'advisories',
            StepResult::successful(
                findingsCount: 1,
                data: [
                    'findings' => [$contract],
                    'findingSnapshot' => $this->findingSnapshot(contract: [$contract]),
                ],
            ),
        ));

        $report = $this->readReport();
        $findings = $report['findings'] ?? null;
        $steps = $report['steps'] ?? null;
        self::assertIsArray($findings);
        self::assertIsArray($steps);
        self::assertContains('contract-todo', array_column($findings, 'id'));
        self::assertContains('prior-transition', array_column($findings, 'id'));
        self::assertContains('unrelated', array_column($findings, 'id'));
        self::assertCount(4, $steps);

        $generator->generate($finalContext);
        $generator->regenerate($this->directory);
        $markdown = (string) file_get_contents($this->directory.'/UPGRADE-REPORT.md');
        self::assertStringContainsString('Generated contract TODO remains.', $markdown);
    }

    public function test_incomplete_later_cumulative_scan_does_not_hide_a_reintroduced_finding(): void
    {
        mkdir($this->directory.'/.laravel-upgrade', 0777, true);
        $generator = new UpgradeReportGenerator;
        $plan = new UpgradePlan(10, 13);
        $oldContext = new UpgradeContext($this->directory, $plan, 'cumulative-retry-run', activeFromMajor: 10, activeToMajor: 11);
        $middleContext = new UpgradeContext($this->directory, $plan, 'cumulative-retry-run', activeFromMajor: 11, activeToMajor: 12);
        $laterContext = new UpgradeContext($this->directory, $plan, 'cumulative-retry-run', activeFromMajor: 12, activeToMajor: 13);
        $finding = $this->finding('reintroduced-contract', 'laravelUpgrade.contractTodo', 11, 'Reintroduced contract TODO.');

        $generator->recordStep($oldContext, new StepExecutionResult(
            '10->11',
            10,
            11,
            'advisories',
            StepResult::successful(
                findingsCount: 1,
                data: [
                    'findings' => [$finding],
                    'findingSnapshot' => $this->findingSnapshot(contract: [$finding]),
                ],
            ),
        ));
        $generator->recordStep($middleContext, new StepExecutionResult(
            '11->12',
            11,
            12,
            'advisories',
            StepResult::successful(data: ['findingSnapshot' => $this->findingSnapshot()]),
        ));
        $generator->recordStep($middleContext, new StepExecutionResult(
            '11->12',
            11,
            12,
            'advisories',
            StepResult::successful(
                findingsCount: 1,
                data: [
                    'findings' => [$finding],
                    'findingSnapshot' => $this->findingSnapshot(contract: [$finding]),
                ],
            ),
        ));

        $generator->recordStep($laterContext, new StepExecutionResult(
            '12->13',
            12,
            13,
            'advisories',
            StepResult::successful(
                data: [
                    'findingSnapshot' => [
                        'complete' => true,
                        'sources' => [
                            'phpstan' => [
                                'scope' => 'transition',
                                'complete' => true,
                                'findings' => [],
                            ],
                            'projectAdvisor' => [
                                'scope' => 'transition',
                                'complete' => true,
                                'findings' => [],
                            ],
                            'contractTodo' => [
                                'scope' => 'cumulative',
                                'complete' => false,
                                'findings' => [],
                            ],
                        ],
                    ],
                ],
            ),
        ));

        $report = $this->readReport();
        self::assertContains('reintroduced-contract', $this->findingIds($report['findings'] ?? null));
        self::assertContains('reintroduced-contract', $this->findingIds($report['resolvedFindings'] ?? null));
    }

    public function test_regenerate_reads_canonical_json_and_writes_the_project_root_report(): void
    {
        mkdir($this->directory.'/.laravel-upgrade', 0777, true);
        $generator = new UpgradeReportGenerator;
        $generator->generate(new UpgradeContext(
            $this->directory,
            new UpgradePlan(10, 11),
            'run-1',
        ));
        file_put_contents($this->directory.'/UPGRADE-REPORT.md', 'stale');

        $result = $generator->regenerate($this->directory);

        self::assertSame((string) realpath($this->directory).'/UPGRADE-REPORT.md', $result['markdown']);
        self::assertStringContainsString('## Summary', (string) file_get_contents($this->directory.'/UPGRADE-REPORT.md'));
        self::assertFileDoesNotExist($this->directory.'/reports/UPGRADE-REPORT.md');
    }

    public function test_regenerate_rejects_missing_canonical_json(): void
    {
        mkdir($this->directory.'/.laravel-upgrade', 0777, true);
        $generator = new UpgradeReportGenerator;

        $this->expectException(RuntimeException::class);
        $generator->regenerate($this->directory);
    }

    public function test_regenerate_rejects_malformed_canonical_json(): void
    {
        mkdir($this->directory.'/.laravel-upgrade', 0777, true);
        file_put_contents($this->directory.'/.laravel-upgrade/report.json', '{not-json');

        $this->expectException(RuntimeException::class);
        (new UpgradeReportGenerator)->regenerate($this->directory);
    }

    public function test_writer_reports_short_markdown_writes(): void
    {
        mkdir($this->directory, 0777, true);
        $this->expectException(RuntimeException::class);

        (new ReportWriter)->writeMarkdownReport([], $this->directory);
    }

    public function test_writer_reports_short_json_writes(): void
    {
        mkdir($this->directory, 0777, true);
        $this->expectException(RuntimeException::class);

        (new ReportWriter)->writeJson([], [], $this->directory);
    }

    /** @phpstan-impure */
    private function reportProjectComposer(): string
    {
        $contents = file_get_contents($this->directory.'/.laravel-upgrade/report.json');
        self::assertIsString($contents);
        $report = json_decode($contents, true);
        self::assertIsArray($report);
        $project = $report['project'] ?? null;
        self::assertIsArray($project);
        $composer = $project['composer'] ?? null;
        self::assertIsString($composer);

        return $composer;
    }

    /** @return array<string, mixed> */
    private function readReport(): array
    {
        $contents = file_get_contents($this->directory.'/.laravel-upgrade/report.json');
        self::assertIsString($contents);
        $decoded = json_decode($contents, true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);
        $report = [];

        foreach ($decoded as $key => $value) {
            if (is_string($key)) {
                $report[$key] = $value;
            }
        }

        return $report;
    }

    /** @return list<string> */
    private function findingIds(mixed $findings): array
    {
        self::assertIsArray($findings);
        $ids = [];

        foreach (array_column($findings, 'id') as $id) {
            if (is_string($id)) {
                $ids[] = $id;
            }
        }

        return $ids;
    }

    /**
     * @param  list<array<string, mixed>>  $phpstan
     * @param  list<array<string, mixed>>  $contract
     * @param  list<array<string, mixed>>  $advisor
     * @return array<string, mixed>
     */
    private function findingSnapshot(array $phpstan = [], array $contract = [], array $advisor = [], bool $transitionComplete = true): array
    {
        return [
            'complete' => true,
            'sources' => [
                'phpstan' => [
                    'scope' => 'transition',
                    'complete' => $transitionComplete,
                    'findings' => $phpstan,
                ],
                'projectAdvisor' => [
                    'scope' => 'transition',
                    'complete' => $transitionComplete,
                    'findings' => $advisor,
                ],
                'contractTodo' => [
                    'scope' => 'cumulative',
                    'complete' => true,
                    'findings' => $contract,
                ],
            ],
        ];
    }

    /** @return array<string, mixed> */
    private function finding(string $id, string $ruleId, int $major, string $message): array
    {
        return [
            'id' => $id,
            'ruleId' => $ruleId,
            'severity' => 'high',
            'laravelVersion' => $major,
            'file' => 'app/Example.php',
            'line' => 4,
            'message' => $message,
            'action' => 'Review this finding.',
            'guideUrl' => 'https://laravel.com/docs/'.$major.'.x/upgrade',
            'autoFixed' => false,
            'confidence' => 'high',
        ];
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
