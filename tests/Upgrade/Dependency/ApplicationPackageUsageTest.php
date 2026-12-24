<?php

declare(strict_types=1);

namespace MuhammadSadeeq\LaravelUpgradesRector\Tests\Upgrade\Dependency;

use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Console\Application;
use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Dependency\CompatibilityMatrix;
use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Dependency\ComposerProcessAdapter;
use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Dependency\ConstraintPlanner;
use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Dependency\DependencyDecision;
use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Orchestrator\UpgradePlan;
use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Process\SymfonyProcessRunner;
use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Step\DependencyStep;
use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Step\UpgradeContext;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * A package the framework no longer needs must survive the upgrade when the
 * application's own code uses it.
 */
final class ApplicationPackageUsageTest extends TestCase
{
    private const MANIFEST = [
        'type' => 'project',
        'require' => [
            'php' => '^8.2',
            'doctrine/dbal' => '^3.0',
            'spatie/once' => '^3.0',
        ],
    ];

    private string $project;

    private string $outside;

    protected function setUp(): void
    {
        $this->project = sys_get_temp_dir().'/laravel-upgrades-usage-'.bin2hex(random_bytes(8));
        $this->outside = $this->project.'-outside';
        mkdir($this->project, 0777, true);
        mkdir($this->outside, 0777, true);
    }

    protected function tearDown(): void
    {
        (new Process(['rm', '-rf', $this->project, $this->outside]))->mustRun();
    }

    /** @return iterable<string, array{string, string}> */
    public static function dbalUsages(): iterable
    {
        yield 'imported class' => [
            'app/Services/Schema.php',
            "<?php\nnamespace App\\Services;\nuse Doctrine\\DBAL\\DriverManager;\nDriverManager::getConnection([]);\n",
        ];
        yield 'fully qualified name in a module' => [
            'modules/Billing/src/Report.php',
            "<?php\n\$type = new \\Doctrine\\DBAL\\Types\\StringType();\n",
        ];
        yield 'aliased group import' => [
            'src/Types.php',
            "<?php\nuse Doctrine\\DBAL\\{Types\\Type as DbalType, Connection};\nDbalType::addType('enum', 'x');\n",
        ];
        yield 'namespace import' => [
            'packages/acme/src/Types.php',
            "<?php\nnamespace Acme;\nuse Doctrine\\DBAL;\nclass Types extends DBAL\\Types\\Type {}\n",
        ];
        yield 'class name string' => [
            'config/database.php',
            "<?php\nreturn ['connections' => ['mysql' => ['driverClass' => 'Doctrine\\\\DBAL\\\\Driver\\\\PDO\\\\MySQL\\\\Driver']]];\n",
        ];
        yield 'blade view' => [
            'resources/views/vendor/admin/types.blade.php',
            "<ul>{{ \\Doctrine\\DBAL\\Types\\Type::getTypeRegistry()->getMap() }}</ul>\n",
        ];
        yield 'unparseable file' => [
            'app/Broken.php',
            "<?php\nuse Doctrine\\DBAL\\Connection;\nclass Broken {\n",
        ];
    }

    #[DataProvider('dbalUsages')]
    public function test_dbal_is_kept_when_the_application_uses_it(string $path, string $contents): void
    {
        $this->write($path, $contents);

        $decision = $this->decision('doctrine/dbal');

        self::assertSame(DependencyDecision::ACTION_KEEP, $decision->action, $decision->reason);
        self::assertStringContainsString($path, $decision->reason);
    }

    /** @return iterable<string, array{string, string}> */
    public static function harmlessDbalMentions(): iterable
    {
        yield 'comments only' => [
            'app/Models/User.php',
            "<?php\n// Doctrine\\DBAL\\Connection\n/** @var \\Doctrine\\DBAL\\Connection \$connection */\n\$connection = null;\n",
        ];
        yield 'unused import' => [
            'app/Models/User.php',
            "<?php\nuse Doctrine\\DBAL\\Connection;\nclass User {}\n",
        ];
        yield 'obsolete dbal.types configuration' => [
            'config/database.php',
            "<?php\nuse Doctrine\\DBAL\\Types\\StringType;\nreturn ['dbal' => ['types' => ['enum' => StringType::class, 'set' => \\Doctrine\\DBAL\\Types\\TextType::class]]];\n",
        ];
        yield 'blade comment' => [
            'resources/views/a.blade.php',
            "{{-- Doctrine\\DBAL\\Connection --}}\n<p></p>\n",
        ];
        yield 'error message string' => [
            'app/Errors.php',
            "<?php\nreturn 'Doctrine\\\\DBAL\\\\Connection is no longer needed.';\n",
        ];
        yield 'native column change in a migration' => [
            'database/migrations/2023_01_01_000000_change_users.php',
            "<?php\nuse Illuminate\\Support\\Facades\\Schema;\nSchema::table('users', fn (\$table) => \$table->string('name', 50)->change());\n",
        ];
    }

    #[DataProvider('harmlessDbalMentions')]
    public function test_dbal_is_removed_when_nothing_uses_it_at_runtime(string $path, string $contents): void
    {
        $this->write($path, $contents);

        $decision = $this->decision('doctrine/dbal');

        self::assertSame(DependencyDecision::ACTION_REMOVE, $decision->action, $decision->reason);
    }

    public function test_generated_and_third_party_directories_are_not_scanned(): void
    {
        $usage = "<?php\nnew \\Doctrine\\DBAL\\Types\\StringType();\n";

        foreach ([
            'vendor/acme/a.php',
            'node_modules/a.php',
            'storage/framework/views/a.php',
            'bootstrap/cache/a.php',
            '.laravel-upgrade/a.php',
            'packages/acme/vendor/acme/a.php',
            'packages/acme/vendor/composer/installed.php',
        ] as $path) {
            $this->write($path, $usage);
        }

        $this->write('packages/acme/vendor/composer/installed.json', '{}');
        file_put_contents($this->outside.'/Linked.php', $usage);
        symlink($this->outside, $this->project.'/linked');
        symlink($this->outside.'/Linked.php', $this->project.'/Linked.php');

        self::assertSame(DependencyDecision::ACTION_REMOVE, $this->decision('doctrine/dbal')->action);
    }

    public function test_the_native_once_helper_does_not_keep_spatie_once(): void
    {
        $this->write('app/Cache.php', "<?php\nuse Spatie\\Once\\Cache;\nreturn once(fn () => 1);\n");

        self::assertSame(DependencyDecision::ACTION_REMOVE, $this->decision('spatie/once')->action);
    }

    public function test_a_spatie_once_class_reference_keeps_the_package(): void
    {
        $this->write('app/Cache.php', "<?php\nuse Spatie\\Once\\Cache;\nCache::getInstance()->flush();\n");

        $decision = $this->decision('spatie/once');

        self::assertSame(DependencyDecision::ACTION_KEEP, $decision->action);
        self::assertStringContainsString('app/Cache.php', $decision->reason);
    }

    public function test_dependency_step_preview_keeps_a_used_package(): void
    {
        $this->writeUsingApplication();

        $result = (new DependencyStep(
            $this->planner(),
            new ComposerProcessAdapter(new SymfonyProcessRunner),
        ))->execute(new UpgradeContext($this->project, new UpgradePlan(10, 11, true), 'usage', []));

        $preview = $result->data['solverPreview'] ?? null;
        self::assertIsArray($preview);
        self::assertSame(['spatie/once'], $preview['removals'] ?? null);
    }

    public function test_deps_command_keeps_a_used_package(): void
    {
        if ((new ExecutableFinder)->find('composer') === null) {
            self::markTestSkipped('No composer binary available on PATH.');
        }

        $this->writeUsingApplication();
        $application = new Application;
        $application->setAutoExit(false);
        $output = new BufferedOutput;

        $application->run(new ArrayInput([
            'command' => 'deps',
            'target-major' => '11',
            '--working-dir' => $this->project,
        ]), $output);

        $manifest = (string) file_get_contents($this->project.'/composer.json');
        self::assertStringContainsString('doctrine/dbal', $manifest, $output->fetch());
        self::assertStringNotContainsString('spatie/once', $manifest);
    }

    private function writeUsingApplication(): void
    {
        $this->write('composer.json', (string) json_encode(
            self::MANIFEST + ['repositories' => [['packagist.org' => false]]],
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES,
        ));
        $this->write('app/Types.php', "<?php\n\\Doctrine\\DBAL\\Types\\Type::addType('enum', 'x');\n");
    }

    private function planner(): ConstraintPlanner
    {
        return new ConstraintPlanner(
            new CompatibilityMatrix(dirname(__DIR__, 3).'/resources/compat/packages.json'),
            dirname(__DIR__, 3).'/resources/compat/removals.json',
        );
    }

    private function decision(string $package): DependencyDecision
    {
        foreach ($this->planner()->planAll(11, self::MANIFEST, [], null, $this->project) as $decision) {
            if ($decision->package === $package) {
                return $decision;
            }
        }

        self::fail('No decision for '.$package);
    }

    private function write(string $path, string $contents): void
    {
        $absolute = $this->project.'/'.$path;

        if (! is_dir(dirname($absolute))) {
            mkdir(dirname($absolute), 0777, true);
        }

        file_put_contents($absolute, $contents);
    }
}
