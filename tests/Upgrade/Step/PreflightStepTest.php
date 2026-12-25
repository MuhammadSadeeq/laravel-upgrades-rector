<?php

declare(strict_types=1);

namespace MuhammadSadeeq\LaravelUpgradesRector\Tests\Upgrade\Step;

use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Orchestrator\UpgradePlan;
use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Process\ProcessRequest;
use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Process\ProcessResult;
use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Process\ProcessRunner;
use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Process\SymfonyProcessRunner;
use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Step\PreflightStep;
use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Step\StepResult;
use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Step\UpgradeContext;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/** Preflight against real project layouts, git and Composer. */
final class PreflightStepTest extends TestCase
{
    private string $repository;

    protected function setUp(): void
    {
        if ((new ExecutableFinder)->find('composer') === null) {
            self::markTestSkipped('No composer binary available on PATH.');
        }

        $this->repository = sys_get_temp_dir().'/laravel-upgrade-preflight-'.bin2hex(random_bytes(8));
        mkdir($this->repository.'/apps/web/config', 0777, true);
        file_put_contents($this->repository.'/apps/web/composer.json', '{"require":{"php":"^8.2"}}');
        file_put_contents($this->repository.'/apps/web/config/database.php', "<?php\nreturn ['connections' => ['sqlite' => ['driver' => 'sqlite']]];\n");
    }

    protected function tearDown(): void
    {
        if (isset($this->repository)) {
            (new Process(['rm', '-rf', $this->repository]))->mustRun();
        }
    }

    public function test_own_artifacts_do_not_dirty_a_project_nested_in_its_repository(): void
    {
        foreach ([
            ['init', '--quiet'],
            ['config', 'user.email', 'upgrade@example.com'],
            ['config', 'user.name', 'Upgrade'],
            ['config', 'commit.gpgsign', 'false'],
            ['add', '.'],
            ['commit', '--quiet', '-m', 'initial'],
        ] as $arguments) {
            (new Process(['git', ...$arguments], $this->repository))->mustRun();
        }

        mkdir($this->repository.'/apps/web/.laravel-upgrade');
        file_put_contents($this->repository.'/apps/web/.laravel-upgrade/plan.json', '{}');
        file_put_contents($this->repository.'/apps/web/UPGRADE-REPORT.md', '# Laravel Upgrade Report');

        $result = $this->preflight(['git' => true, 'sqliteConfigured' => false]);

        self::assertTrue($result->isSuccessful(), $result->message.' '.json_encode($result->data));
    }

    public function test_deprecation_notices_do_not_hide_tool_versions(): void
    {
        $notice = "Deprecated: Function example() is deprecated since 8.6 in /opt/tools/1.0.4/example.php on line 5\n";
        $runner = new class($notice) implements ProcessRunner
        {
            public function __construct(private readonly string $notice) {}

            public function run(ProcessRequest $request): ProcessResult
            {
                return match (true) {
                    in_array('--version', $request->arguments, true) => new ProcessResult($request->arguments, 0, $this->notice.'Composer version 2.10.2 2026-07-01 11:24:45'),
                    in_array('-r', $request->arguments, true) => new ProcessResult($request->arguments, 0, '3.51.0', $this->notice),
                    default => new ProcessResult($request->arguments, 0),
                };
            }
        };
        $project = $this->repository.'/apps/web';
        $plan = new UpgradePlan(10, 11);
        $result = (new PreflightStep($runner, phpVersionId: 80400))->execute(new UpgradeContext($project, $plan, 'run', ['sqliteConfigured' => true], 10, 11));

        self::assertTrue($result->isSuccessful(), $result->message);
        self::assertSame('2.10.2', $result->data['composer'] ?? null);
    }

    /** @return iterable<string, array{int, int, bool}> */
    public static function phpVersions(): iterable
    {
        yield 'Laravel 11 on PHP 8.5' => [80514, 11, true];
        yield 'Laravel 11 on PHP 8.6' => [80601, 11, false];
        yield 'Laravel 12 on PHP 8.5' => [80514, 12, true];
        yield 'Laravel 12 on PHP 8.6' => [80601, 12, false];
        yield 'Laravel 13 on PHP 8.6' => [80601, 13, true];
    }

    #[DataProvider('phpVersions')]
    public function test_a_php_version_that_breaks_the_target_laravel_version_is_rejected(int $phpVersionId, int $target, bool $passes): void
    {
        $step = new PreflightStep(new SymfonyProcessRunner, phpVersionId: $phpVersionId, curlVersion: '8.0.0');
        $result = $step->execute(new UpgradeContext(
            $this->repository.'/apps/web',
            new UpgradePlan($target - 1, $target),
            'preflight',
            ['sqliteConfigured' => false],
        ));

        self::assertSame($passes, $result->isSuccessful(), $result->message);

        if (! $passes) {
            self::assertSame('php', $result->data['check'] ?? null);
            self::assertStringContainsString("Laravel {$target} does not work on PHP 8.6", $result->message);
        }
    }

    /** @return iterable<string, array{string, bool}> */
    public static function environments(): iterable
    {
        yield 'mysql application' => ["DB_CONNECTION=mysql\n", true];
        yield 'quoted pgsql application' => ["DB_CONNECTION=\"pgsql\"\n", true];
        yield 'sqlite application' => ["DB_CONNECTION=sqlite\n", false];
        yield 'custom connection name' => ["DB_CONNECTION=tenant\n", false];
    }

    #[DataProvider('environments')]
    public function test_sqlite_is_not_required_when_the_environment_selects_another_database(string $environment, bool $passes): void
    {
        file_put_contents($this->repository.'/apps/web/.env', $environment);

        // An outdated SQLite, which only matters to applications that use it.
        $result = $this->preflight(['sqliteVersion' => '3.7.0']);

        self::assertSame($passes, $result->isSuccessful(), $result->message);
    }

    /** @param array<string, mixed> $options */
    private function preflight(array $options): StepResult
    {
        return (new PreflightStep(new SymfonyProcessRunner, phpVersionId: 80400, curlVersion: '8.0.0'))->execute(new UpgradeContext(
            $this->repository.'/apps/web',
            new UpgradePlan(10, 11),
            'preflight',
            $options,
        ));
    }
}
