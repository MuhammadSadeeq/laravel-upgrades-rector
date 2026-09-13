<?php

declare(strict_types=1);

namespace MuhammadSadeeq\LaravelUpgradesRector\Tests\Upgrade\Orchestrator;

use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Console\ConsoleUpgradeObserver;
use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Journal\StateStore;
use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Orchestrator\StepExecutionResult;
use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Orchestrator\UpgradePlan;
use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Orchestrator\UpgradeRunner;
use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Skeleton\SkeletonRepository;
use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Skeleton\SkeletonStep;
use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Step\SkeletonSyncStep;
use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Step\StepInterface;
use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Step\StepResult;
use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Step\UpgradeContext;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Output\BufferedOutput;

final class UpgradeRunnerSkeletonPlanTest extends TestCase
{
    private string $projectDirectory;

    private string $snapshotDirectory;

    protected function setUp(): void
    {
        $suffix = bin2hex(random_bytes(8));
        $this->projectDirectory = sys_get_temp_dir().'/laravel-upgrade-skeleton-plan-'.$suffix;
        $this->snapshotDirectory = sys_get_temp_dir().'/laravel-upgrade-skeleton-snapshots-'.$suffix;

        mkdir($this->projectDirectory.'/app', 0777, true);
        mkdir($this->snapshotDirectory, 0777, true);

        foreach ([10, 11, 12, 13] as $major) {
            mkdir($this->snapshotDirectory.'/'.$major, 0777, true);
        }

        file_put_contents($this->snapshotDirectory.'/MANIFEST.json', json_encode([
            '10' => ['complete' => true],
            '11' => ['complete' => true],
            '12' => ['complete' => true],
            '13' => ['complete' => true],
        ], JSON_THROW_ON_ERROR));
        file_put_contents($this->snapshotDirectory.'/10/config.php', "base\n");
        file_put_contents($this->snapshotDirectory.'/11/config.php', "first target\n");
        file_put_contents($this->snapshotDirectory.'/12/config.php', "second target\n");
        file_put_contents($this->projectDirectory.'/config.php', "base\n");
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->projectDirectory);
        $this->removeDirectory($this->snapshotDirectory);
    }

    public function test_plan_preview_defers_later_skeleton_transitions_without_mutating_the_project(): void
    {
        $before = $this->snapshot($this->projectDirectory);
        $result = (new UpgradeRunner(
            new StateStore($this->projectDirectory, true),
            $this->steps(),
        ))->run(new UpgradePlan(10, 13, true));

        self::assertTrue($result->success, $result->failureMessage ?? 'Plan unexpectedly failed.');
        self::assertSame($before, $this->snapshot($this->projectDirectory));
        self::assertDirectoryDoesNotExist($this->projectDirectory.'/.laravel-upgrade');

        $skeletonResults = array_values(array_filter(
            $result->stepResults,
            static fn (StepExecutionResult $execution): bool => $execution->step === 'skeleton',
        ));
        self::assertCount(3, $skeletonResults);
        self::assertStringContainsString('previewed', $skeletonResults[0]->result->message);
        self::assertSame(['config.php'], $skeletonResults[0]->result->changedFiles);

        foreach ([$skeletonResults[1], $skeletonResults[2]] as $execution) {
            self::assertTrue($execution->result->isSkipped());
            self::assertSame([], $execution->result->changedFiles);
            self::assertSame([
                'status' => 'deferred',
                'reason' => 'plan-mode-later-transition',
                'message' => $execution->result->message,
            ], $execution->result->data['sync'] ?? null);
        }
    }

    public function test_first_transition_plan_conflicts_remain_blocking(): void
    {
        file_put_contents($this->projectDirectory.'/config.php', "customized\n");

        $result = (new SkeletonSyncStep(new SkeletonStep(new SkeletonRepository($this->snapshotDirectory))))
            ->execute(new UpgradeContext(
                $this->projectDirectory,
                new UpgradePlan(10, 13, true),
                'skeleton-plan-conflict',
                [],
                10,
                11,
            ));

        self::assertTrue($result->isFailed(), $result->message);
        self::assertSame(4, $result->exitCode);
        self::assertSame("customized\n", file_get_contents($this->projectDirectory.'/config.php'));
        $sync = $result->data['sync'] ?? null;
        self::assertIsArray($sync);
        $conflicts = $sync['conflicts'] ?? null;
        self::assertIsArray($conflicts);
        self::assertContains('config.php', $conflicts);
    }

    public function test_apply_mode_still_checks_a_later_transition_for_conflicts(): void
    {
        $result = (new SkeletonSyncStep(new SkeletonStep(new SkeletonRepository($this->snapshotDirectory))))
            ->execute(new UpgradeContext(
                $this->projectDirectory,
                new UpgradePlan(10, 13),
                'skeleton-apply-later',
                [],
                11,
                12,
            ));

        self::assertTrue($result->isFailed(), $result->message);
        self::assertSame(4, $result->exitCode);
        self::assertSame("base\n", file_get_contents($this->projectDirectory.'/config.php'));
        $sync = $result->data['sync'] ?? null;
        self::assertIsArray($sync);
        $conflicts = $sync['conflicts'] ?? null;
        self::assertIsArray($conflicts);
        self::assertContains('config.php', $conflicts);
    }

    public function test_console_marks_the_known_deferred_skeleton_result_explicitly(): void
    {
        $message = 'Skeleton synchronization was deferred.';
        $output = new BufferedOutput;
        $observer = new ConsoleUpgradeObserver($output);
        $context = new UpgradeContext(
            $this->projectDirectory,
            new UpgradePlan(10, 13, true),
            'skeleton-console',
            [],
            11,
            12,
        );

        $observer->stepCompleted(
            '11->12',
            'skeleton',
            $context,
            StepResult::skipped(
                message: $message,
                data: [
                    'sync' => [
                        'status' => 'deferred',
                        'reason' => 'plan-mode-later-transition',
                        'message' => $message,
                    ],
                ],
            ),
        );

        self::assertStringContainsString('deferred: plan-mode-later-transition', $output->fetch());
    }

    /** @return list<StepInterface> */
    private function steps(): array
    {
        $skeleton = new SkeletonSyncStep(new SkeletonStep(new SkeletonRepository($this->snapshotDirectory)));
        $steps = [];

        foreach (UpgradePlan::canonicalStepNames() as $name) {
            $steps[] = $name === 'skeleton' ? $skeleton : new SkeletonPlanNoopStep($name);
        }

        return $steps;
    }

    /** @return array<string, string> */
    private function snapshot(string $directory): array
    {
        $files = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS));

        foreach ($iterator as $file) {
            if ($file instanceof \SplFileInfo && $file->isFile()) {
                $files[$file->getPathname()] = (string) file_get_contents($file->getPathname());
            }
        }

        ksort($files);

        return $files;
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

final class SkeletonPlanNoopStep implements StepInterface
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
