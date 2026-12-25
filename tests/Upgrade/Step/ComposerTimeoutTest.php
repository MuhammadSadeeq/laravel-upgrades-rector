<?php

declare(strict_types=1);

namespace MuhammadSadeeq\LaravelUpgradesRector\Tests\Upgrade\Step;

use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Dependency\ComposerProcessAdapter;
use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Orchestrator\UpgradePlan;
use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Process\ProcessRequest;
use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Process\ProcessResult;
use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Process\ProcessRunner;
use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Process\SymfonyProcessRunner;
use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Step\InstallStep;
use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Step\PostStep;
use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Step\UpgradeContext;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/** Large applications need far longer than the default process timeout. */
final class ComposerTimeoutTest extends TestCase
{
    private string $workingDirectory;

    protected function setUp(): void
    {
        $this->workingDirectory = sys_get_temp_dir().'/laravel-upgrade-timeout-'.bin2hex(random_bytes(8));
        mkdir($this->workingDirectory, 0777, true);
        file_put_contents($this->workingDirectory.'/composer.json', '{"require":{"php":"^8.2"}}');
    }

    protected function tearDown(): void
    {
        (new Process(['rm', '-rf', $this->workingDirectory]))->mustRun();
    }

    public function test_composer_solving_and_installing_get_at_least_thirty_minutes(): void
    {
        $runner = new TimeoutRecordingRunner;
        $composer = new ComposerProcessAdapter($runner);

        $composer->solverDryRun($this->workingDirectory);
        $composer->previewRequirements($this->workingDirectory, ['acme/a' => '^1.0']);
        $composer->previewRequirementsTogether($this->workingDirectory, ['require' => ['acme/a' => '^1.0']]);
        $composer->update($this->workingDirectory);
        $composer->dumpAutoload($this->workingDirectory);

        self::assertCount(5, $runner->requests);

        foreach ($runner->requests as $request) {
            self::assertGreaterThanOrEqual(1800.0, $request->timeout, implode(' ', $request->arguments));
        }
    }

    public function test_post_install_commands_get_at_least_thirty_minutes(): void
    {
        $runner = new TimeoutRecordingRunner;

        (new PostStep($runner))->execute($this->context());

        self::assertNotSame([], $runner->requests);

        foreach ($runner->requests as $request) {
            self::assertGreaterThanOrEqual(1800.0, $request->timeout, implode(' ', $request->arguments));
        }
    }

    public function test_a_timed_out_update_is_a_resumable_step_failure(): void
    {
        $result = (new InstallStep(new ComposerProcessAdapter(new TimingOutRunner)))->execute($this->context());

        self::assertTrue($result->isFailed());
        self::assertSame(3, $result->exitCode);
        self::assertStringContainsString('exceeded the timeout', $result->message);
        self::assertStringContainsString('run `continue`', $result->message);
    }

    private function context(): UpgradeContext
    {
        return new UpgradeContext($this->workingDirectory, new UpgradePlan(10, 11), 'timeout', []);
    }
}

/** @internal */
final class TimeoutRecordingRunner implements ProcessRunner
{
    /** @var list<ProcessRequest> */
    public array $requests = [];

    public function run(ProcessRequest $request): ProcessResult
    {
        $this->requests[] = $request;

        return new ProcessResult($request->arguments, 0);
    }
}

/** @internal */
final class TimingOutRunner implements ProcessRunner
{
    public function run(ProcessRequest $request): ProcessResult
    {
        return (new SymfonyProcessRunner)->run(new ProcessRequest(
            [PHP_BINARY, '-r', 'sleep(10);'],
            $request->workingDirectory,
            0.2,
        ));
    }
}
