<?php

declare(strict_types=1);

namespace MuhammadSadeeq\LaravelUpgradesRector\Tests\Upgrade\Orchestrator;

use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Journal\StateStore;
use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Orchestrator\StepExecutionResult;
use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Orchestrator\UpgradePlan;
use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Orchestrator\UpgradeRunner;
use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Process\ProcessRequest;
use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Process\ProcessResult;
use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Process\ProcessRunner;
use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Step\StepInterface;
use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Step\StepResult;
use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Step\UpgradeContext;
use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Step\VerifyStep;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class UpgradeRunnerVerifyStepTest extends TestCase
{
    private string $projectDirectory;

    protected function setUp(): void
    {
        $this->projectDirectory = sys_get_temp_dir().'/laravel-upgrade-runner-verify-'.bin2hex(random_bytes(8));
        mkdir($this->projectDirectory.'/app', 0777, true);
        mkdir($this->projectDirectory.'/vendor', 0777, true);
        file_put_contents($this->projectDirectory.'/composer.json', '{"name":"runner-verify-test"}');
        file_put_contents($this->projectDirectory.'/vendor/autoload.php', "<?php\n");
        file_put_contents($this->projectDirectory.'/artisan', "<?php\n");
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->projectDirectory);
    }

    public function test_plan_runner_carries_a_missing_skeleton_addition_to_verify_as_deferred(): void
    {
        $result = (new UpgradeRunner(
            new StateStore($this->projectDirectory, true),
            $this->steps(),
        ))->run(new UpgradePlan(10, 11, true));

        self::assertTrue($result->success, $result->failureMessage ?? 'Plan unexpectedly failed.');
        self::assertFileDoesNotExist($this->projectDirectory.'/app/Planned.php');
        self::assertDirectoryDoesNotExist($this->projectDirectory.'/.laravel-upgrade');

        $verify = array_values(array_filter(
            $result->stepResults,
            static fn (StepExecutionResult $execution): bool => $execution->step === 'verify',
        ));
        self::assertCount(1, $verify);

        $data = $verify[0]->result->data;
        $project = realpath($this->projectDirectory);
        self::assertIsString($project);
        self::assertSame([$project.'/app/Planned.php'], $data['deferredFiles'] ?? null);
        self::assertSame([], $data['changedFiles'] ?? null);
        self::assertSame([], $data['changedClasses'] ?? null);

        $checks = $data['checks'] ?? null;
        self::assertIsArray($checks);
        $deferred = array_values(array_filter(
            $checks,
            static fn (mixed $check): bool => is_array($check) && ($check['id'] ?? null) === 'lint:app/Planned.php',
        ));
        self::assertSame('deferred', $deferred[0]['status'] ?? null);
    }

    /** @return list<StepInterface> */
    private function steps(): array
    {
        $steps = [];

        foreach (UpgradePlan::canonicalStepNames() as $name) {
            $steps[] = $name === 'verify'
                ? new VerifyStep(new PlanOnlyProcessRunner)
                : new PlanRecordingStep($name, $name === 'skeleton' ? ['app/Planned.php'] : []);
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
            if (! $fileInfo instanceof \SplFileInfo) {
                continue;
            }

            if ($fileInfo->isLink()) {
                unlink($fileInfo->getPathname());
            } elseif ($fileInfo->isDir()) {
                rmdir($fileInfo->getPathname());
            } else {
                unlink($fileInfo->getPathname());
            }
        }

        rmdir($directory);
    }
}

final class PlanRecordingStep implements StepInterface
{
    /** @param list<string> $changedFiles */
    public function __construct(
        private readonly string $stepName,
        private readonly array $changedFiles = [],
    ) {}

    public function name(): string
    {
        return $this->stepName;
    }

    public function execute(UpgradeContext $context): StepResult
    {
        return StepResult::successful(
            changedFiles: $this->changedFiles,
            message: $this->stepName.' previewed',
        );
    }
}

final class PlanOnlyProcessRunner implements ProcessRunner
{
    public function run(ProcessRequest $request): ProcessResult
    {
        throw new RuntimeException('Plan mode must not execute verification commands.');
    }
}
