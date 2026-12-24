<?php

declare(strict_types=1);

namespace MuhammadSadeeq\LaravelUpgradesRector\Tests\Upgrade\Step;

use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Orchestrator\UpgradePlan;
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

    public function test_a_plan_artifact_does_not_dirty_a_project_nested_in_its_repository(): void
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

        $result = $this->preflight(['git' => true, 'sqliteConfigured' => false]);

        self::assertTrue($result->isSuccessful(), $result->message.' '.json_encode($result->data));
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
        return (new PreflightStep(new SymfonyProcessRunner, curlVersion: '8.0.0'))->execute(new UpgradeContext(
            $this->repository.'/apps/web',
            new UpgradePlan(10, 11),
            'preflight',
            $options,
        ));
    }
}
