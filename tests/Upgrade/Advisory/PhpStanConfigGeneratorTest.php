<?php

declare(strict_types=1);

namespace MuhammadSadeeq\LaravelUpgradesRector\Tests\Upgrade\Advisory;

use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Advisory\PhpStanConfigGenerator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

final class PhpStanConfigGeneratorTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/phpstan-config-generator-'.uniqid('', true);
        mkdir($this->directory, 0777, true);
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->directory);
    }

    public function test_after_commit_service_override_is_generated_only_for_laravel_11(): void
    {
        $generator = new PhpStanConfigGenerator(dirname(__DIR__, 3));

        foreach ([11, 12, 13] as $targetMajor) {
            $path = $generator->generate(
                $this->directory,
                $targetMajor,
                $this->directory.'/generated-'.$targetMajor,
                queueDefault: 'sync',
            );
            $contents = (string) file_get_contents($path);

            self::assertStringContainsString(
                'errorFormatter.laravelUpgradeJson:',
                $contents,
                'Advisory JSON must preserve RuleError metadata across the process boundary.',
            );
            self::assertStringContainsString(
                'MuhammadSadeeq\\LaravelUpgradesRector\\PHPStan\\JsonErrorFormatter',
                $contents,
            );

            if ($targetMajor === 11) {
                self::assertStringContainsString('afterCommitWithSyncQueueRule:', $contents);
                self::assertStringContainsString("queueDefault: 'sync'", $contents);
            } else {
                self::assertStringNotContainsString('afterCommitWithSyncQueueRule:', $contents);
            }
        }
    }

    /** @return iterable<string, array{int, string|null, int}> */
    public static function phpVersions(): iterable
    {
        yield 'running version' => [80412, '2.4.1', 80412];
        yield 'PHP 8.6 with a PHPStan that knows it' => [80601, '2.3.0', 80601];
        yield 'PHP 8.6 with an older PHPStan' => [80601, 'v2.2.12', 80599];
        yield 'PHP 8.6 with an unknown PHPStan' => [80601, null, 80599];
        yield 'PHP newer than every PHPStan' => [80700, '2.4.1', 80699];
    }

    #[DataProvider('phpVersions')]
    public function test_project_code_is_analysed_as_the_running_php_version(int $running, ?string $phpStan, int $expected): void
    {
        if ($phpStan !== null) {
            mkdir($this->directory.'/vendor/composer', 0777, true);
            file_put_contents(
                $this->directory.'/vendor/composer/installed.json',
                json_encode(['packages' => [['name' => 'phpstan/phpstan', 'version' => $phpStan]]], JSON_THROW_ON_ERROR),
            );
        }

        $path = (new PhpStanConfigGenerator(dirname(__DIR__, 3), phpVersionId: $running))
            ->generate($this->directory, 13, $this->directory.'/generated');

        self::assertStringContainsString("\n    phpVersion: {$expected}\n", (string) file_get_contents($path));
    }

    public function test_syntax_of_the_running_php_version_is_not_reported_when_composer_allows_older_versions(): void
    {
        if (PHP_VERSION_ID < 80400) {
            self::markTestSkipped('Property hooks need PHP 8.4.');
        }

        $root = dirname(__DIR__, 3);
        file_put_contents($this->directory.'/composer.json', '{"require": {"php": "^8.2"}, "config": {"platform": {"php": "8.2.0"}}}');
        file_put_contents($this->directory.'/Hooked.php', "<?php\n\nfinal class Hooked\n{\n    public string \$name = '' { set => trim(\$value); }\n}\n");
        $config = (new PhpStanConfigGenerator($root))->generate($this->directory, 13, $this->directory.'/generated');

        $process = new Process(
            [PHP_BINARY, $root.'/vendor/bin/phpstan', 'analyse', '-c', $config, '--error-format=raw', '--no-progress', '--memory-limit=-1', $this->directory.'/Hooked.php'],
            $this->directory,
        );
        $process->run();

        self::assertSame(0, $process->getExitCode(), $process->getOutput().$process->getErrorOutput());
    }

    public function test_local_disk_context_is_generated_only_for_laravel_12(): void
    {
        $generator = new PhpStanConfigGenerator(dirname(__DIR__, 3));

        foreach ([11, 12, 13] as $targetMajor) {
            $path = $generator->generate(
                $this->directory,
                $targetMajor,
                $this->directory.'/local-disk-'.$targetMajor,
                localDiskRootConfigured: true,
                localDiskIsDefault: false,
            );
            $contents = (string) file_get_contents($path);

            if ($targetMajor === 12) {
                self::assertStringContainsString('localDiskDefaultRootRule:', $contents);
                self::assertStringContainsString('localDiskRootConfigured: true', $contents);
                self::assertStringContainsString('localDiskIsDefault: false', $contents);
            } else {
                self::assertStringNotContainsString('localDiskDefaultRootRule:', $contents);
            }
        }
    }

    public function test_maria_db_rule_receives_database_drivers_only_for_laravel_11(): void
    {
        $generator = new PhpStanConfigGenerator(dirname(__DIR__, 3));

        foreach ([11, 12, 13] as $targetMajor) {
            $path = $generator->generate(
                $this->directory,
                $targetMajor,
                $this->directory.'/maria-db-'.$targetMajor,
                databaseDrivers: ['mysql', 'mariadb'],
            );
            $contents = (string) file_get_contents($path);

            if ($targetMajor === 11) {
                self::assertStringContainsString('mariaDbUuidColumnRule:', $contents);
                self::assertStringContainsString('databaseDrivers:', $contents);
                self::assertStringContainsString("- 'mysql'", $contents);
                self::assertStringContainsString("- 'mariadb'", $contents);
            } else {
                self::assertStringNotContainsString('mariaDbUuidColumnRule:', $contents);
            }
        }
    }

    private function removeDirectory(string $directory): void
    {
        foreach (glob($directory.'/*') ?: [] as $path) {
            if (is_dir($path)) {
                $this->removeDirectory($path);
            } else {
                @unlink($path);
            }
        }

        @rmdir($directory);
    }
}
