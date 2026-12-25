<?php

declare(strict_types=1);

namespace MuhammadSadeeq\LaravelUpgradesRector\Tests\Upgrade\Console;

use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Console\Command\ContinueCommand;
use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Console\Command\ToCommand;
use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Console\UpgradeRuntimeFactory;
use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Console\UpgradeRuntimeInterface;
use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Git\GitCheckpointService;
use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Journal\StateStore;
use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Orchestrator\UpgradeObserver;
use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Orchestrator\UpgradePlan;
use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Orchestrator\UpgradeRunResult;
use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Process\BinaryResolver;
use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Process\ProcessRunner;
use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Report\UpgradeReportGenerator;
use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Step\CommitStep;
use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Step\StepInterface;
use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Step\StepResult;
use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Step\UpgradeContext;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Process\Process;

final class StrictPolicyCommandTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/laravel-upgrade-strict-command-'.bin2hex(random_bytes(5));
        mkdir($this->directory.'/app', 0777, true);
        mkdir($this->directory.'/vendor/composer', 0777, true);
        file_put_contents($this->directory.'/composer.json', "{\n    \"require\": {\"laravel/framework\": \"^10.0\"}\n}\n");
        file_put_contents($this->directory.'/vendor/composer/installed.json', json_encode([
            'packages' => [['name' => 'laravel/framework', 'version' => 'v10.48.0']],
        ], JSON_THROW_ON_ERROR));
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->directory);
    }

    public function test_to_rejects_strict_no_tests_before_creating_a_journal_or_running_runtime(): void
    {
        $runtime = new StrictCommandRuntime;
        $command = new CommandTester(new ToCommand($runtime));

        self::assertSame(1, $command->execute([
            'target-major' => '11',
            '--working-dir' => $this->directory,
            '--strict' => true,
            '--no-tests' => true,
            '--no-interaction' => true,
        ]));
        self::assertSame([], $runtime->runs);
        self::assertFileDoesNotExist($this->directory.'/.laravel-upgrade/state.json');
    }

    public function test_continue_cannot_change_strict_mode_and_does_not_start_runtime(): void
    {
        $store = new StateStore($this->directory);
        $store->start(new UpgradePlan(10, 11), 'strict-choice', ['strict' => false, 'noGit' => true]);
        $runtime = new StrictCommandRuntime;
        $command = new CommandTester(new ContinueCommand($runtime));

        self::assertSame(1, $command->execute([
            '--working-dir' => $this->directory,
            '--strict' => true,
            '--no-interaction' => true,
        ]));
        self::assertSame([], $runtime->runs);
        self::assertSame('running', $store->load()['status'] ?? null);
    }

    public function test_continue_forwards_explicit_review_token_while_inheriting_strict_choice(): void
    {
        $store = new StateStore($this->directory);
        $store->start(new UpgradePlan(10, 11), 'strict-choice', ['strict' => true, 'noGit' => true]);
        $runtime = new StrictCommandRuntime;
        $command = new CommandTester(new ContinueCommand($runtime));

        self::assertSame(0, $command->execute([
            '--working-dir' => $this->directory,
            '--acknowledge' => ['review-token'],
            '--no-interaction' => true,
        ]), $command->getDisplay());
        self::assertCount(1, $runtime->runs);
        self::assertArrayNotHasKey('strict', $runtime->runs[0]['options']);
        self::assertSame(['review-token'], $runtime->runs[0]['options']['reviewAcknowledgements'] ?? null);
    }

    public function test_real_strict_cli_checkpoint_report_and_continue_resume(): void
    {
        foreach ([
            ['git', 'init', '-q'],
            ['git', 'config', 'user.name', 'Strict Upgrade Test'],
            ['git', 'config', 'user.email', 'strict@example.test'],
            ['git', 'add', '.'],
            ['git', 'commit', '-qm', 'baseline'],
        ] as $arguments) {
            (new Process($arguments, $this->directory))->mustRun();
        }

        $runtime = new UpgradeRuntimeFactory(
            stepFactory: static function (
                ProcessRunner $processRunner,
                BinaryResolver $binaryResolver,
                GitCheckpointService $git,
            ): array {
                unset($processRunner, $binaryResolver);
                $steps = [];

                foreach (UpgradePlan::canonicalStepNames() as $name) {
                    $steps[] = $name === 'commit'
                        ? new CommitStep($git, new UpgradeReportGenerator)
                        : new StrictGitProbeStep($name);
                }

                return $steps;
            },
        );

        $to = new CommandTester(new ToCommand($runtime));
        self::assertSame(1, $to->execute([
            'target-major' => '11',
            '--working-dir' => $this->directory,
            '--strict' => true,
            '--no-interaction' => true,
        ]), $to->getDisplay());
        self::assertFileExists($this->directory.'/app/Generated.php');

        $report = $this->stringMap(json_decode(
            (string) file_get_contents($this->directory.'/.laravel-upgrade/report.json'),
            true,
            512,
            JSON_THROW_ON_ERROR,
        ));
        $skeleton = $this->step($report, 'skeleton');
        $skeletonData = $this->stringMap($skeleton['data'] ?? []);
        $skeletonPolicy = $this->stringMap($skeletonData['strictPolicy'] ?? []);
        $requiredAcknowledgements = $skeletonPolicy['requiredAcknowledgements'] ?? [];
        $firstAcknowledgement = is_array($requiredAcknowledgements)
            ? $this->stringMap($requiredAcknowledgements[0] ?? [])
            : [];
        $token = is_string($firstAcknowledgement['token'] ?? null) ? $firstAcknowledgement['token'] : null;
        self::assertSame('failed', $skeleton['status'] ?? null);
        self::assertIsString($token);

        $continue = new CommandTester(new ContinueCommand($runtime));
        self::assertSame(0, $continue->execute([
            '--working-dir' => $this->directory,
            '--acknowledge' => [$token],
            '--no-interaction' => true,
        ]), $continue->getDisplay());
        self::assertFileDoesNotExist($this->directory.'/.laravel-upgrade/state.json');
        self::assertFileExists($this->directory.'/UPGRADE-REPORT.md');
        self::assertStringContainsString(
            'review acknowledged; not automatically fixed',
            (string) file_get_contents($this->directory.'/UPGRADE-REPORT.md'),
        );

        $committed = (new Process(['git', 'show', 'HEAD:app/Generated.php'], $this->directory));
        $committed->mustRun();
        self::assertSame("<?php\n", $committed->getOutput());
    }

    /** @param array<string, mixed> $report
     * @return array<string, mixed>
     */
    private function step(array $report, string $name): array
    {
        $steps = $report['steps'] ?? [];

        if (! is_array($steps)) {
            return [];
        }

        foreach ($steps as $step) {
            $record = $this->stringMap($step);

            if (($record['name'] ?? null) === $name) {
                return $record;
            }
        }

        return [];
    }

    /** @return array<string, mixed> */
    private function stringMap(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }

        $mapped = [];

        foreach ($value as $key => $item) {
            if (is_string($key)) {
                $mapped[$key] = $item;
            }
        }

        return $mapped;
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
            if ($fileInfo->isDir() && ! $fileInfo->isLink()) {
                rmdir($fileInfo->getPathname());
            } else {
                unlink($fileInfo->getPathname());
            }
        }

        rmdir($directory);
    }
}

/** @internal */
final class StrictCommandRuntime implements UpgradeRuntimeInterface
{
    /** @var list<array{plan: UpgradePlan, directory: string, options: array<string, mixed>}> */
    public array $runs = [];

    /** @param array<string, mixed> $options */
    public function run(
        UpgradePlan $plan,
        string $workingDirectory,
        array $options = [],
        ?UpgradeObserver $observer = null,
    ): UpgradeRunResult {
        unset($observer);
        $this->runs[] = ['plan' => $plan, 'directory' => $workingDirectory, 'options' => $options];

        return UpgradeRunResult::successful([], []);
    }
}

/** @internal */
final class StrictGitProbeStep implements StepInterface
{
    public function __construct(private readonly string $stepName) {}

    public function name(): string
    {
        return $this->stepName;
    }

    public function execute(UpgradeContext $context): StepResult
    {
        if ($this->stepName === 'skeleton') {
            file_put_contents($context->workingDirectory.'/app/Generated.php', "<?php\n");

            return StepResult::successful(
                changedFiles: ['app/Generated.php'],
                findingsCount: 1,
                data: [
                    'findings' => [[
                        'id' => 'strict-review',
                        'ruleId' => 'laravelUpgrade.review',
                        'severity' => 'high',
                        'laravelVersion' => 11,
                        'file' => 'app/Generated.php',
                        'line' => 1,
                        'message' => 'Review generated application code.',
                        'action' => 'Review the generated file.',
                        'guideUrl' => '',
                    ]],
                ],
            );
        }

        if ($this->stepName === 'verify') {
            return StepResult::successful(data: [
                'checks' => [['id' => 'tests', 'status' => 'success']],
            ]);
        }

        return StepResult::successful();
    }
}
