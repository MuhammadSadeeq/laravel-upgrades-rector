<?php

declare(strict_types=1);

namespace MuhammadSadeeq\LaravelUpgradesRector\Tests\Upgrade\Dependency;

use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Dependency\CompatibilityMatrix;
use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Dependency\ComposerProcessAdapter;
use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Dependency\ConstraintPlanner;
use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Journal\StateStore;
use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Orchestrator\UpgradePlan;
use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Orchestrator\UpgradeRunner;
use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Process\ProcessRequest;
use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Process\ProcessResult;
use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Process\ProcessRunner;
use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Report\UpgradeReportGenerator;
use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Step\DependencyStep;
use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Step\StepInterface;
use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Step\StepResult;
use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Step\UpgradeContext;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class DependencyRecoveryIntegrationTest extends TestCase
{
    private string $workingDirectory;

    protected function setUp(): void
    {
        $this->workingDirectory = sys_get_temp_dir().'/laravel-upgrade-dependency-recovery-'.bin2hex(random_bytes(6));
        mkdir($this->workingDirectory, 0777, true);
        file_put_contents(
            $this->workingDirectory.'/composer.json',
            '{"require":{"php":"^8.2","laravel/framework":"^10.0"}}',
        );
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->workingDirectory);
    }

    public function test_orchestrated_solver_failure_writes_a_manual_action_to_the_report(): void
    {
        $processRunner = new DependencyRecoveryProcessRunner([
            new ProcessResult([], 0, 'required'),
            new ProcessResult([], 0, 'valid'),
            new ProcessResult([], 3, 'solver blocker: package conflict'),
            new ProcessResult([], 1, 'framework blocker: package requires Laravel 10'),
            new ProcessResult([], 1, 'php blocker: platform is too old'),
        ]);
        $dependencyStep = new DependencyStep(
            new ConstraintPlanner(
                new CompatibilityMatrix(dirname(__DIR__, 3).'/resources/compat/packages.json'),
                dirname(__DIR__, 3).'/resources/compat/removals.json',
            ),
            new ComposerProcessAdapter($processRunner),
        );
        $steps = [];

        foreach (UpgradePlan::canonicalStepNames() as $name) {
            $steps[] = $name === 'dependencies' ? $dependencyStep : new DependencyRecoveryNoopStep($name);
        }

        $result = (new UpgradeRunner(
            new StateStore($this->workingDirectory),
            $steps,
            null,
            null,
            new UpgradeReportGenerator,
        ))->run(new UpgradePlan(10, 11));

        self::assertTrue($result->isFailure());
        self::assertSame(3, $result->exitCode);

        $json = file_get_contents($this->workingDirectory.'/.laravel-upgrade/report.json');
        $markdown = file_get_contents($this->workingDirectory.'/UPGRADE-REPORT.md');
        self::assertIsString($json);
        self::assertIsString($markdown);
        $report = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($report);
        $findings = $report['findings'] ?? null;
        self::assertIsArray($findings);
        $finding = $findings[0] ?? null;
        self::assertIsArray($finding);
        self::assertSame('high', $finding['severity'] ?? null);
        $findingMessage = $finding['message'] ?? null;
        self::assertIsString($findingMessage);
        self::assertStringContainsString('solver blocker', $findingMessage);
        self::assertStringContainsString('## Manual actions', $markdown);
        self::assertStringContainsString('run `vendor/bin/laravel-upgrade continue`', $markdown);
        self::assertStringNotContainsString('None identified.', $markdown);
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
final class DependencyRecoveryProcessRunner implements ProcessRunner
{
    /** @var list<ProcessRequest> */
    public array $requests = [];

    /** @param list<ProcessResult> $results */
    public function __construct(private array $results) {}

    public function run(ProcessRequest $request): ProcessResult
    {
        $this->requests[] = $request;
        $result = array_shift($this->results);

        if (! $result instanceof ProcessResult) {
            throw new RuntimeException('Unexpected dependency recovery process: '.$request->executable());
        }

        return new ProcessResult($request->arguments, $result->exitCode, $result->output, $result->errorOutput);
    }
}

/** @internal */
final class DependencyRecoveryNoopStep implements StepInterface
{
    public function __construct(private readonly string $stepName) {}

    public function name(): string
    {
        return $this->stepName;
    }

    public function execute(UpgradeContext $context): StepResult
    {
        return StepResult::successful(message: $this->stepName.' completed.');
    }
}
