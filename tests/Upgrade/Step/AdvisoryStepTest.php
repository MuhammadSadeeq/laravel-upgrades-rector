<?php

declare(strict_types=1);

namespace MuhammadSadeeq\LaravelUpgradesRector\Tests\Upgrade\Step;

use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Advisory\ProjectAdvisor;
use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Orchestrator\StepExecutionResult;
use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Orchestrator\UpgradePlan;
use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Process\ProcessRequest;
use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Process\ProcessResult;
use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Process\ProcessRunner;
use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Report\UpgradeReportGenerator;
use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Step\AdvisoryStep;
use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Step\StepResult;
use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Step\UpgradeContext;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class AdvisoryStepTest extends TestCase
{
    private string $projectDirectory;

    protected function setUp(): void
    {
        $this->projectDirectory = sys_get_temp_dir().'/laravel-upgrade-advisory-'.bin2hex(random_bytes(8));
        mkdir($this->projectDirectory.'/app', 0777, true);
        mkdir($this->projectDirectory.'/config', 0777, true);
        mkdir($this->projectDirectory.'/vendor/bin', 0777, true);
        file_put_contents($this->projectDirectory.'/app/Example.php', "<?php\nreturn true;\n");
        file_put_contents($this->projectDirectory.'/vendor/bin/phpstan', 'fake phpstan');
        file_put_contents($this->projectDirectory.'/composer.json', '{"require":{"laravel/framework":"^10.0"}}');
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->projectDirectory);
    }

    public function test_phpstan_exit_one_with_valid_findings_is_a_successful_advisory_pass(): void
    {
        $runner = new AdvisoryFakeProcessRunner([
            new ProcessResult([], 1, $this->phpstanJson([
                'message' => 'Review this advisory.',
                'line' => 2,
                'identifier' => 'laravelUpgrade.example',
                'tip' => 'Check the upgrade guide.',
                'metadata' => [
                    'severity' => 'high',
                    'confidence' => 'low',
                    'guideUrl' => 'https://example.test/upgrade',
                ],
            ])),
        ]);

        $result = $this->step($runner)->execute($this->context(planMode: true));

        self::assertTrue($result->isSuccessful(), $result->message);
        self::assertSame(2, $result->findingsCount);
        $process = $result->data['process'] ?? null;
        self::assertIsArray($process);
        self::assertSame(1, $process['exitCode'] ?? null);
        $findings = $result->data['findings'] ?? null;
        self::assertIsArray($findings);
        self::assertSame(
            ['laravelUpgrade.example', 'laravelUpgrade.laravelInstaller'],
            array_column($findings, 'ruleId'),
        );
        $finding = $findings[0] ?? null;
        self::assertIsArray($finding);
        self::assertSame('laravelUpgrade.example', $finding['ruleId'] ?? null);
        self::assertSame('high', $finding['severity'] ?? null);
        self::assertSame('Check the upgrade guide.', $finding['action'] ?? null);
        self::assertSame('low', $finding['confidence'] ?? null);
        self::assertSame('https://example.test/upgrade', $finding['guideUrl'] ?? null);
    }

    public function test_static_analysis_results_unrelated_to_the_upgrade_are_not_reported(): void
    {
        // Stock routes/console.php binds $this inside the Artisan closure, which
        // core PHPStan reports as an undefined variable. That is a pre-existing
        // result about the project's own code, not an upgrade advisory.
        $runner = new AdvisoryFakeProcessRunner([
            new ProcessResult([], 1, $this->phpstanJson([
                'message' => 'Undefined variable: $this',
                'line' => 18,
                'identifier' => 'variable.undefined',
            ])),
        ]);

        $result = $this->step($runner)->execute($this->context(planMode: true));

        self::assertTrue($result->isSuccessful(), $result->message);
        $findings = $result->data['findings'] ?? null;
        self::assertIsArray($findings);

        foreach (array_column($findings, 'ruleId') as $ruleId) {
            self::assertIsString($ruleId);
            self::assertStringStartsWith('laravelUpgrade.', $ruleId);
        }

        self::assertNotContains('variable.undefined', array_column($findings, 'ruleId'));
    }

    public function test_low_confidence_rule_metadata_survives_into_finding_data(): void
    {
        $runner = new AdvisoryFakeProcessRunner([
            new ProcessResult([], 1, $this->phpstanJson([
                'message' => 'getDoctrineSomethingElse() was removed from Laravel 11 (low-confidence).',
                'line' => 7,
                'identifier' => 'laravelUpgrade.doctrineRemovedMethods',
                'tip' => 'Review the native database API.',
                'metadata' => ['confidence' => 'low'],
            ])),
        ]);

        $result = $this->step($runner)->execute($this->context(planMode: true));

        self::assertTrue($result->isSuccessful(), $result->message);
        $findings = $result->data['findings'] ?? null;
        self::assertIsArray($findings);
        $finding = $findings[0] ?? null;
        self::assertIsArray($finding);
        self::assertSame('low', $finding['confidence'] ?? null);
    }

    public function test_contract_markers_are_advisories_and_disappear_after_manual_resolution(): void
    {
        $path = $this->projectDirectory.'/app/QueueStub.php';
        $source = <<<'PHP'
<?php

final class QueueStub implements \Illuminate\Contracts\Queue\Queue
{
    public function pendingSize($queue = null): int
    {
        // TODO: Laravel 13 — implement pendingSize() to satisfy the updated contract.
        return 0;
    }
}
PHP;
        file_put_contents($path, $source);

        $runner = new AdvisoryFakeProcessRunner([
            new ProcessResult([], 0, $this->phpstanJson()),
            new ProcessResult([], 0, $this->phpstanJson()),
        ]);
        $step = $this->step($runner);
        $context = $this->context(planMode: true, fromMajor: 12, toMajor: 13);

        $first = $step->execute($context);
        self::assertTrue($first->isSuccessful(), $first->message);
        self::assertSame(1, $this->findingCount($first->data['findings'] ?? null, 'laravelUpgrade.contractTodo'));

        $firstFindings = $first->data['findings'] ?? null;
        self::assertIsArray($firstFindings);
        $contractFinding = array_values(array_filter(
            $firstFindings,
            static fn (mixed $finding): bool => is_array($finding)
                && ($finding['ruleId'] ?? null) === 'laravelUpgrade.contractTodo',
        ))[0] ?? null;
        self::assertIsArray($contractFinding);
        self::assertSame('app/QueueStub.php', $contractFinding['file'] ?? null);
        self::assertSame('high', $contractFinding['severity'] ?? null);
        self::assertTrue($contractFinding['requiresAction'] ?? false);
        $snapshot = $first->data['findingSnapshot'] ?? null;
        self::assertIsArray($snapshot);
        self::assertTrue($snapshot['complete'] ?? false);
        $sources = $snapshot['sources'] ?? null;
        self::assertIsArray($sources);
        $contractSource = $sources['contractTodo'] ?? null;
        self::assertIsArray($contractSource);
        self::assertSame('cumulative', $contractSource['scope'] ?? null);
        self::assertTrue($contractSource['complete'] ?? false);
        $message = $contractFinding['message'] ?? null;
        self::assertIsString($message);
        self::assertStringContainsString('QueueStub::pendingSize()', $message);

        file_put_contents($path, str_replace("        // TODO: Laravel 13 — implement pendingSize() to satisfy the updated contract.\n", '', $source));
        $second = $step->execute($context);

        self::assertTrue($second->isSuccessful(), $second->message);
        self::assertSame(0, $this->findingCount($second->data['findings'] ?? null, 'laravelUpgrade.contractTodo'));
    }

    public function test_completed_apply_scans_reconcile_contract_findings_in_the_canonical_report(): void
    {
        $path = $this->projectDirectory.'/app/QueueStub.php';
        $source = <<<'PHP'
<?php

final class QueueStub implements \Illuminate\Contracts\Queue\Queue
{
    public function pendingSize($queue = null): int
    {
        // TODO: Laravel 13 — implement pendingSize() to satisfy the updated contract.
        return 0;
    }
}
PHP;
        file_put_contents($path, $source);

        $runner = new AdvisoryFakeProcessRunner([
            new ProcessResult([], 0, $this->phpstanJson()),
            new ProcessResult([], 0, $this->phpstanJson()),
        ]);
        $step = $this->step($runner);
        $generator = new UpgradeReportGenerator;
        $context = $this->context(planMode: false, fromMajor: 12, toMajor: 13);

        $first = $step->execute($context);
        self::assertTrue($first->isSuccessful(), $first->message);
        $generator->recordStep($context, new StepExecutionResult('12->13', 12, 13, 'advisories', $first));
        self::assertSame(1, $this->findingCount($this->reportFindings(), 'laravelUpgrade.contractTodo'));

        file_put_contents($path, str_replace(
            "        // TODO: Laravel 13 — implement pendingSize() to satisfy the updated contract.\n",
            '',
            $source,
        ));
        $second = $step->execute($context);
        self::assertTrue($second->isSuccessful(), $second->message);
        $generator->recordStep($context, new StepExecutionResult('12->13', 12, 13, 'advisories', $second));

        self::assertSame(0, $this->findingCount($this->reportFindings(), 'laravelUpgrade.contractTodo'));
        $generator->generate($context);
        $generator->regenerate($this->projectDirectory);
        self::assertStringNotContainsString(
            'Generated Laravel 13 contract TODO remains.',
            (string) file_get_contents($this->projectDirectory.'/UPGRADE-REPORT.md'),
        );
    }

    public function test_carbon_format_localized_findings_are_deduplicated_and_annotation_is_idempotent(): void
    {
        $message = [
            'message' => 'formatLocalized() contains unsupported strftime token(s) %U and cannot be safely converted to isoFormat() for Carbon 3.',
            'line' => 2,
            'identifier' => 'laravelUpgrade.carbonFormatLocalized',
            'tip' => 'Rewrite this format manually for Carbon 3; do not replace unsupported tokens mechanically because that can change output.',
            'metadata' => ['severity' => 'high', 'confidence' => 'high'],
        ];
        $json = $this->phpstanJsonMessages([$message, $message]);
        $runner = new AdvisoryFakeProcessRunner([
            new ProcessResult([], 1, $json),
            new ProcessResult([], 1, $json),
        ]);
        $step = $this->step($runner);

        $first = $step->execute($this->context(['annotate' => true]));
        $second = $step->execute($this->context(['annotate' => true]));

        self::assertTrue($first->isSuccessful(), $first->message);
        self::assertTrue($second->isSuccessful(), $second->message);
        self::assertSame(1, $this->findingCount($first->data['findings'] ?? null, 'laravelUpgrade.carbonFormatLocalized'));
        self::assertSame(1, $this->findingCount($second->data['findings'] ?? null, 'laravelUpgrade.carbonFormatLocalized'));
        self::assertSame(1, $this->annotationCount($first));
        self::assertSame(0, $this->annotationCount($second));
        self::assertSame(1, substr_count(
            (string) file_get_contents($this->projectDirectory.'/app/Example.php'),
            'TODO(laravel-upgrade:laravelUpgrade.carbonFormatLocalized)',
        ));
    }

    public function test_invalid_json_and_phpstan_internal_errors_fail_the_step(): void
    {
        $invalid = $this->step(new AdvisoryFakeProcessRunner([
            new ProcessResult([], 1, 'not json', 'parser output'),
        ]))->execute($this->context(planMode: true));

        self::assertTrue($invalid->isFailed());
        self::assertSame('phpstan-json', $invalid->data['check'] ?? null);
        self::assertArrayNotHasKey('findingSnapshot', $invalid->data);

        $internal = $this->step(new AdvisoryFakeProcessRunner([
            new ProcessResult([], 1, $this->phpstanJson([], ['PHPStan crashed'])),
        ]))->execute($this->context(planMode: true));

        self::assertTrue($internal->isFailed());
        self::assertSame('phpstan-internal-error', $internal->data['check'] ?? null);
        self::assertArrayNotHasKey('findingSnapshot', $internal->data);
    }

    public function test_plan_is_byte_neutral_and_never_annotates(): void
    {
        $before = file_get_contents($this->projectDirectory.'/app/Example.php');
        $runner = new AdvisoryFakeProcessRunner([
            new ProcessResult([], 0, $this->phpstanJson([
                'message' => 'Plan-only advisory.',
                'line' => 2,
                'identifier' => 'laravelUpgrade.plan',
            ])),
        ]);

        $result = $this->step($runner)->execute($this->context(['annotate' => true], planMode: true));

        self::assertTrue($result->isSuccessful());
        self::assertSame($before, file_get_contents($this->projectDirectory.'/app/Example.php'));
        self::assertStringNotContainsString('TODO(laravel-upgrade:', (string) file_get_contents($this->projectDirectory.'/app/Example.php'));
        self::assertDirectoryDoesNotExist($this->projectDirectory.'/.laravel-upgrade');
        self::assertStringContainsString(sys_get_temp_dir(), $runner->requests[0]->arguments[3]);
        self::assertContains('--error-format=laravelUpgradeJson', $runner->requests[0]->arguments);
        $annotation = $result->data['annotation'] ?? null;
        self::assertIsArray($annotation);
        self::assertSame('skipped', $annotation['status'] ?? null);
    }

    public function test_apply_writes_config_and_findings_and_can_annotate(): void
    {
        file_put_contents($this->projectDirectory.'/config/database.php', "<?php\nreturn ['connections' => ['sqlite' => ['driver' => 'sqlite']]];\n");
        file_put_contents($this->projectDirectory.'/config/queue.php', "<?php\nreturn ['default' => env('QUEUE_CONNECTION', 'database')];\n");
        file_put_contents($this->projectDirectory.'/config/session.php', "<?php\nreturn ['serialization' => 'php'];\n");
        file_put_contents($this->projectDirectory.'/.env', "DB_CONNECTION=sqlite\nQUEUE_CONNECTION=sync\n");
        file_put_contents($this->projectDirectory.'/phpstan.neon', "parameters:\n    level: 0\n");
        mkdir($this->projectDirectory.'/vendor/larastan/larastan', 0777, true);
        file_put_contents($this->projectDirectory.'/vendor/larastan/larastan/extension.neon', "parameters:\n    level: 0\n");

        $runner = new AdvisoryFakeProcessRunner([
            new ProcessResult([], 0, $this->phpstanJson([
                'message' => 'Annotate this advisory.',
                'line' => 2,
                'identifier' => 'laravelUpgrade.annotate',
            ])),
        ]);
        $result = $this->step($runner)->execute($this->context(['annotate' => true]));

        self::assertTrue($result->isSuccessful(), $result->message);
        $configPath = $this->projectDirectory.'/.laravel-upgrade/phpstan-11.neon';
        $findingsPath = $this->projectDirectory.'/.laravel-upgrade/findings.jsonl';
        self::assertFileExists($configPath);
        self::assertFileExists($findingsPath);
        $config = (string) file_get_contents($configPath);
        self::assertStringContainsString('resources/phpstan/upgrade-11.neon', str_replace('\\', '/', $config));
        self::assertStringNotContainsString($this->projectDirectory.'/phpstan.neon', str_replace('\\', '/', $config));
        self::assertStringContainsString('larastan/larastan/extension.neon', str_replace('\\', '/', $config));
        self::assertStringContainsString('databaseDrivers:', $config);
        self::assertStringContainsString("- 'sqlite'", $config);
        self::assertStringContainsString('mariaDbUuidColumnRule:', $config);
        self::assertStringContainsString("databaseDrivers: \n                - 'sqlite'", $config);
        self::assertStringContainsString("queueDefault: 'sync'", $config);
        self::assertStringContainsString("sessionSerialization: 'php'", $config);
        self::assertStringContainsString('TODO(laravel-upgrade:laravelUpgrade.annotate): Annotate this advisory.', (string) file_get_contents($this->projectDirectory.'/app/Example.php'));
        self::assertGreaterThanOrEqual(2, count(file($findingsPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: []));
    }

    public function test_laravel_12_generation_passes_local_disk_root_context(): void
    {
        file_put_contents($this->projectDirectory.'/config/filesystems.php', "<?php\nreturn ['default' => env('FILESYSTEM_DISK', 'local'), 'disks' => ['local' => ['driver' => 'local']]];\n");
        $runner = new AdvisoryFakeProcessRunner([
            new ProcessResult([], 0, $this->phpstanJson()),
            new ProcessResult([], 0, $this->phpstanJson()),
            new ProcessResult([], 0, $this->phpstanJson()),
            new ProcessResult([], 0, $this->phpstanJson()),
        ]);
        $step = $this->step($runner);

        $missingRoot = $step->execute($this->context(planMode: false, fromMajor: 11, toMajor: 12));
        self::assertTrue($missingRoot->isSuccessful(), $missingRoot->message);
        $missingRootConfig = (string) file_get_contents($this->projectDirectory.'/.laravel-upgrade/phpstan-12.neon');
        self::assertStringContainsString('localDiskRootConfigured: false', $missingRootConfig);
        self::assertStringContainsString('localDiskIsDefault: true', $missingRootConfig);

        file_put_contents($this->projectDirectory.'/.env', "FILESYSTEM_DISK=s3\n");
        $s3Default = $step->execute($this->context(planMode: false, fromMajor: 11, toMajor: 12));
        self::assertTrue($s3Default->isSuccessful(), $s3Default->message);
        $s3DefaultConfig = (string) file_get_contents($this->projectDirectory.'/.laravel-upgrade/phpstan-12.neon');
        self::assertStringContainsString('localDiskIsDefault: false', $s3DefaultConfig);

        $optionDefault = $step->execute($this->context(
            ['localDiskIsDefault' => true],
            planMode: false,
            fromMajor: 11,
            toMajor: 12,
        ));
        self::assertTrue($optionDefault->isSuccessful(), $optionDefault->message);
        $optionDefaultConfig = (string) file_get_contents($this->projectDirectory.'/.laravel-upgrade/phpstan-12.neon');
        self::assertStringContainsString('localDiskIsDefault: true', $optionDefaultConfig);

        file_put_contents($this->projectDirectory.'/config/filesystems.php', "<?php\nreturn ['default' => 's3', 'disks' => ['local' => ['driver' => 'local', 'root' => storage_path('app')]]];\n");
        unlink($this->projectDirectory.'/.env');
        $explicitRoot = $step->execute($this->context(planMode: false, fromMajor: 11, toMajor: 12));
        self::assertTrue($explicitRoot->isSuccessful(), $explicitRoot->message);
        $explicitRootConfig = (string) file_get_contents($this->projectDirectory.'/.laravel-upgrade/phpstan-12.neon');
        self::assertStringContainsString('localDiskRootConfigured: true', $explicitRootConfig);
    }

    public function test_database_driver_context_ignores_decoys_and_preserves_real_maria_db(): void
    {
        file_put_contents($this->projectDirectory.'/config/database.php', <<<'PHP'
<?php

return [
    // 'driver' => 'mariadb',
    'default' => env('DB_CONNECTION', 'mysql'),
    'notes' => "'driver' => 'mariadb'",
    'unrelated' => ['driver' => 'mariadb'],
    'connections' => [
        'mysql' => ['driver' => 'mysql'],
    ],
];
PHP);
        file_put_contents($this->projectDirectory.'/.env', "DB_CONNECTION=mysql\n");

        $runner = new AdvisoryFakeProcessRunner([
            new ProcessResult([], 0, $this->phpstanJson()),
            new ProcessResult([], 0, $this->phpstanJson()),
        ]);
        $step = $this->step($runner);

        $decoys = $step->execute($this->context());

        self::assertTrue($decoys->isSuccessful(), $decoys->message);
        $decoyFacts = $decoys->data['facts'] ?? null;
        self::assertIsArray($decoyFacts);
        self::assertSame(['mysql'], $decoyFacts['databaseDrivers'] ?? null);
        $decoyConfig = (string) file_get_contents($this->projectDirectory.'/.laravel-upgrade/phpstan-11.neon');
        self::assertStringNotContainsString("- 'mariadb'", $decoyConfig);

        file_put_contents($this->projectDirectory.'/config/database.php', <<<'PHP'
<?php

return [
    'default' => env('DB_CONNECTION', 'mysql'),
    'connections' => [
        'mysql' => ['driver' => 'mysql'],
        'mariadb' => ['driver' => 'mariadb'],
    ],
];
PHP);

        $mariaDb = $step->execute($this->context());

        self::assertTrue($mariaDb->isSuccessful(), $mariaDb->message);
        $mariaDbFacts = $mariaDb->data['facts'] ?? null;
        self::assertIsArray($mariaDbFacts);
        self::assertSame(['mysql', 'mariadb'], $mariaDbFacts['databaseDrivers'] ?? null);
        $mariaDbConfig = (string) file_get_contents($this->projectDirectory.'/.laravel-upgrade/phpstan-11.neon');
        self::assertStringContainsString("- 'mariadb'", $mariaDbConfig);
    }

    public function test_advisor_findings_are_merged_without_duplicate_locations(): void
    {
        mkdir($this->projectDirectory.'/resources/views/vendor/widgets', 0777, true);
        $message = [
            'message' => 'Published vendor views found under "resources/views/vendor/widgets".',
            'line' => 0,
            'identifier' => 'laravelUpgrade.publishedVendorViews',
        ];
        $runner = new AdvisoryFakeProcessRunner([
            new ProcessResult([], 0, $this->phpstanJson($message, [], 'resources/views/vendor/widgets')),
        ]);

        $result = $this->step($runner)->execute($this->context(planMode: true));

        self::assertTrue($result->isSuccessful());
        self::assertSame(3, $result->findingsCount);
    }

    public function test_same_location_and_major_with_different_metadata_survives_advisory_aggregation(): void
    {
        file_put_contents(
            $this->projectDirectory.'/config/session.php',
            "<?php\nreturn ['serialization' => 'php'];\n",
        );
        $file = $this->projectDirectory.'/config/session.php';
        $runner = new AdvisoryFakeProcessRunner([
            new ProcessResult([], 0, $this->phpstanJson([
                'message' => 'Session serialization uses the legacy PHP format.',
                'line' => 2,
                'identifier' => 'laravelUpgrade.sessionSerialization',
                'tip' => 'PHPStan-specific guidance.',
                'metadata' => [
                    'severity' => 'medium',
                    'confidence' => 'low',
                    'guideUrl' => 'https://example.test/phpstan',
                ],
            ], [], $file)),
        ]);

        $result = $this->step($runner)->execute(new UpgradeContext(
            $this->projectDirectory,
            new UpgradePlan(12, 13, true),
            'advisory-test',
        ));

        self::assertTrue($result->isSuccessful(), $result->message);
        $findings = $result->data['findings'] ?? null;
        self::assertIsArray($findings);
        $matching = array_values(array_filter(
            $findings,
            static fn (mixed $finding): bool => is_array($finding)
                && ($finding['ruleId'] ?? null) === 'laravelUpgrade.sessionSerialization',
        ));
        self::assertCount(2, $matching);
        self::assertSame(['medium', 'high'], array_column($matching, 'severity'));
    }

    public function test_apply_advisories_preserve_prior_findings_and_are_idempotent(): void
    {
        $runner = new AdvisoryFakeProcessRunner([
            new ProcessResult([], 0, $this->phpstanJson([
                'message' => 'First advisory.',
                'line' => 2,
                'identifier' => 'laravelUpgrade.first',
            ])),
            new ProcessResult([], 0, $this->phpstanJson([
                'message' => 'Second advisory.',
                'line' => 2,
                'identifier' => 'laravelUpgrade.second',
            ])),
            new ProcessResult([], 0, $this->phpstanJson([
                'message' => 'First advisory.',
                'line' => 2,
                'identifier' => 'laravelUpgrade.first',
            ])),
        ]);
        $step = $this->step($runner);

        $first = $step->execute($this->context());
        $second = $step->execute($this->context());
        $third = $step->execute($this->context());

        self::assertTrue($first->isSuccessful(), $first->message);
        self::assertTrue($second->isSuccessful(), $second->message);
        self::assertTrue($third->isSuccessful(), $third->message);
        self::assertSame(2, $second->findingsCount);
        self::assertSame(2, $third->findingsCount);

        $lines = file($this->projectDirectory.'/.laravel-upgrade/findings.jsonl', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        self::assertIsArray($lines);
        self::assertCount(3, $lines);
        $findings = array_map(
            static function (string $line): array {
                $decoded = json_decode($line, true, 512, JSON_THROW_ON_ERROR);

                if (! is_array($decoded)) {
                    throw new \UnexpectedValueException('Expected a finding object.');
                }

                return $decoded;
            },
            $lines,
        );
        self::assertSame(
            ['laravelUpgrade.first', 'laravelUpgrade.laravelInstaller', 'laravelUpgrade.second'],
            array_column($findings, 'ruleId'),
        );
        self::assertSame(['f-0001', 'f-0002', 'f-0003'], array_column($findings, 'id'));
    }

    public function test_binary_and_analysis_paths_cannot_escape_the_project(): void
    {
        $binary = $this->step(new AdvisoryFakeProcessRunner)->execute($this->context([
            'phpstanBinary' => '../vendor/bin/phpstan',
        ], planMode: true));
        $outside = $this->step(new AdvisoryFakeProcessRunner)->execute($this->context([
            'phpstanBinary' => '/bin/sh',
        ], planMode: true));
        $paths = $this->step(new AdvisoryFakeProcessRunner)->execute($this->context([
            'phpstanPaths' => ['app/../config'],
        ], planMode: true));

        self::assertTrue($binary->isFailed());
        self::assertSame('phpstan-binary', $binary->data['check'] ?? null);
        self::assertTrue($outside->isFailed());
        self::assertSame('phpstan-binary', $outside->data['check'] ?? null);
        self::assertTrue($paths->isFailed());
        self::assertSame('phpstan-paths', $paths->data['check'] ?? null);
    }

    /**
     * @param  array<string, mixed>  $options
     */
    private function context(
        array $options = [],
        bool $planMode = false,
        int $fromMajor = 10,
        int $toMajor = 11,
    ): UpgradeContext {
        return new UpgradeContext(
            $this->projectDirectory,
            new UpgradePlan($fromMajor, $toMajor, $planMode),
            'advisory-test',
            $options,
        );
    }

    private function step(AdvisoryFakeProcessRunner $runner): AdvisoryStep
    {
        return new AdvisoryStep(
            $runner,
            projectAdvisorFactory: static fn (string $configDirectory, int $targetMajor): ProjectAdvisor => new ProjectAdvisor(
                $configDirectory,
                $targetMajor,
                static fn (): string => '2.0.0',
            ),
        );
    }

    /**
     * @param  array<string, mixed>  $message
     * @param  list<string>  $errors
     */
    private function phpstanJson(array $message = [], array $errors = [], ?string $file = null): string
    {
        $file ??= $this->projectDirectory.'/app/Example.php';
        $messages = $message === [] ? [] : [$message];

        return json_encode([
            'totals' => ['errors' => count($messages), 'file_errors' => count($messages)],
            'files' => [
                $file => [
                    'errors' => count($messages),
                    'messages' => $messages,
                ],
            ],
            'errors' => $errors,
        ], JSON_THROW_ON_ERROR);
    }

    /**
     * @param  list<array<string, mixed>>  $messages
     */
    private function phpstanJsonMessages(array $messages, ?string $file = null): string
    {
        $file ??= $this->projectDirectory.'/app/Example.php';

        return json_encode([
            'totals' => ['errors' => count($messages), 'file_errors' => count($messages)],
            'files' => [
                $file => [
                    'errors' => count($messages),
                    'messages' => $messages,
                ],
            ],
            'errors' => [],
        ], JSON_THROW_ON_ERROR);
    }

    private function findingCount(mixed $findings, string $ruleId): int
    {
        if (! is_array($findings)) {
            return 0;
        }

        return count(array_filter(
            $findings,
            static fn (mixed $finding): bool => is_array($finding) && ($finding['ruleId'] ?? null) === $ruleId,
        ));
    }

    private function reportFindings(): mixed
    {
        $contents = file_get_contents($this->projectDirectory.'/.laravel-upgrade/report.json');
        self::assertIsString($contents);
        $report = json_decode($contents, true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($report);

        return $report['findings'] ?? null;
    }

    private function annotationCount(StepResult $result): int
    {
        $annotation = $result->data['annotation'] ?? null;
        self::assertIsArray($annotation);
        $count = $annotation['count'] ?? null;
        self::assertIsInt($count);

        return $count;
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
            $fileInfo->isDir() ? rmdir($fileInfo->getPathname()) : unlink($fileInfo->getPathname());
        }

        rmdir($directory);
    }
}

/** @internal */
final class AdvisoryFakeProcessRunner implements ProcessRunner
{
    /** @var list<ProcessRequest> */
    public array $requests = [];

    /** @var list<ProcessResult> */
    private array $results;

    /**
     * @param  list<ProcessResult>  $results
     */
    public function __construct(array $results = [])
    {
        $this->results = $results;
    }

    public function run(ProcessRequest $request): ProcessResult
    {
        $this->requests[] = $request;

        if ($this->results === []) {
            throw new RuntimeException('Unexpected process: '.$request->executable());
        }

        $result = array_shift($this->results);

        if (! $result instanceof ProcessResult) {
            throw new RuntimeException('Fake process result queue was corrupted.');
        }

        return new ProcessResult($request->arguments, $result->exitCode, $result->output, $result->errorOutput);
    }
}
