<?php

declare(strict_types=1);

namespace MuhammadSadeeq\LaravelUpgradesRector\Tests\Upgrade\Skeleton;

use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Skeleton\NonPhpFileMerger;
use PHPUnit\Framework\TestCase;

final class NonPhpFileMergerTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/laravel-upgrade-non-php-'.bin2hex(random_bytes(6));
        mkdir($this->directory.'/from', 0777, true);
        mkdir($this->directory.'/to', 0777, true);
        mkdir($this->directory.'/project', 0777, true);
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->directory);
    }

    public function test_the_managed_ignore_entry_survives_an_upstream_gitignore_rewrite(): void
    {
        // Laravel 12 reorders .gitignore wholesale. The tool's own artifact
        // entry is package-owned, so it must not be mistaken for a user
        // customization and turned into a merge conflict.
        $from = "/vendor\n/node_modules\n.env\n";
        $to = "*.log\n.DS_Store\n.env\n/node_modules\n/vendor\n";
        file_put_contents($this->directory.'/from/.gitignore', $from);
        file_put_contents($this->directory.'/to/.gitignore', $to);
        file_put_contents($this->directory.'/project/.gitignore', $from.".laravel-upgrade/\n");

        $result = (new NonPhpFileMerger)->sync(
            $this->directory.'/project',
            $this->directory.'/from',
            $this->directory.'/to',
        );

        self::assertSame([], $result['conflicts']);

        $merged = (string) file_get_contents($this->directory.'/project/.gitignore');

        self::assertStringNotContainsString('<<<<<<<', $merged);
        self::assertSame(1, substr_count($merged, '.laravel-upgrade/'));
        self::assertStringContainsString('*.log', $merged);
    }

    public function test_phpunit_schema_uses_the_truthfully_detected_locked_major(): void
    {
        $from = '<phpunit xsi:noNamespaceSchemaLocation="https://schema.phpunit.de/10.0/phpunit.xsd" />';
        $to = '<phpunit xsi:noNamespaceSchemaLocation="https://schema.phpunit.de/12.0/phpunit.xsd" />';
        file_put_contents($this->directory.'/from/phpunit.xml', $from);
        file_put_contents($this->directory.'/to/phpunit.xml', $to);
        file_put_contents($this->directory.'/project/phpunit.xml', $from);
        file_put_contents($this->directory.'/project/composer.lock', json_encode([
            'packages-dev' => [['name' => 'phpunit/phpunit', 'version' => '11.5.0']],
        ], JSON_THROW_ON_ERROR));

        $result = (new NonPhpFileMerger)->sync(
            $this->directory.'/project',
            $this->directory.'/from',
            $this->directory.'/to',
        );

        self::assertSame(['phpunit.xml'], $result['changed']);
        self::assertSame(
            '<phpunit xsi:noNamespaceSchemaLocation="https://schema.phpunit.de/11.0/phpunit.xsd" />',
            file_get_contents($this->directory.'/project/phpunit.xml'),
        );
    }

    public function test_missing_phpunit_provenance_does_not_infer_target_schema(): void
    {
        $from = '<phpunit xsi:noNamespaceSchemaLocation="https://schema.phpunit.de/10.0/phpunit.xsd" />';
        $to = '<phpunit xsi:noNamespaceSchemaLocation="https://schema.phpunit.de/12.0/phpunit.xsd" />';
        file_put_contents($this->directory.'/from/phpunit.xml', $from);
        file_put_contents($this->directory.'/to/phpunit.xml', $to);
        file_put_contents($this->directory.'/project/phpunit.xml', $from);

        $result = (new NonPhpFileMerger)->sync(
            $this->directory.'/project',
            $this->directory.'/from',
            $this->directory.'/to',
        );

        self::assertSame([], $result['changed']);
        self::assertSame($from, file_get_contents($this->directory.'/project/phpunit.xml'));
    }

    public function test_installed_phpunit_metadata_wins_over_a_stale_lock(): void
    {
        $from = '<phpunit xsi:noNamespaceSchemaLocation="https://schema.phpunit.de/10.0/phpunit.xsd" />';
        $to = '<phpunit xsi:noNamespaceSchemaLocation="https://schema.phpunit.de/12.0/phpunit.xsd" />';
        file_put_contents($this->directory.'/from/phpunit.xml', $from);
        file_put_contents($this->directory.'/to/phpunit.xml', $to);
        file_put_contents($this->directory.'/project/phpunit.xml', $from);
        mkdir($this->directory.'/project/vendor/composer', 0777, true);
        file_put_contents($this->directory.'/project/vendor/composer/installed.json', json_encode([
            'packages-dev' => [['name' => 'phpunit/phpunit', 'version' => '12.0.0']],
        ], JSON_THROW_ON_ERROR));
        file_put_contents($this->directory.'/project/composer.lock', json_encode([
            'packages-dev' => [['name' => 'phpunit/phpunit', 'version' => '10.5.0']],
        ], JSON_THROW_ON_ERROR));

        (new NonPhpFileMerger)->sync(
            $this->directory.'/project',
            $this->directory.'/from',
            $this->directory.'/to',
        );

        self::assertSame(
            '<phpunit xsi:noNamespaceSchemaLocation="https://schema.phpunit.de/12.0/phpunit.xsd" />',
            file_get_contents($this->directory.'/project/phpunit.xml'),
        );
    }

    public function test_owned_file_is_copied_only_for_a_true_upstream_addition(): void
    {
        file_put_contents($this->directory.'/to/.gitignore', "target\n");
        chmod($this->directory.'/to/.gitignore', 0755);
        $result = (new NonPhpFileMerger)->sync(
            $this->directory.'/project',
            $this->directory.'/from',
            $this->directory.'/to',
        );

        self::assertContains('.gitignore', $result['changed']);
        self::assertSame("target\n", file_get_contents($this->directory.'/project/.gitignore'));
        self::assertSame(0755, fileperms($this->directory.'/project/.gitignore') & 0777);

        file_put_contents($this->directory.'/from/.editorconfig', "base\n");
        file_put_contents($this->directory.'/to/.editorconfig', "target\n");
        $result = (new NonPhpFileMerger)->sync(
            $this->directory.'/project',
            $this->directory.'/from',
            $this->directory.'/to',
        );

        self::assertFileDoesNotExist($this->directory.'/project/.editorconfig');
        self::assertNotContains('.editorconfig', $result['changed']);
    }

    public function test_vite_conflict_resolution_artifact_is_applied_on_continue(): void
    {
        file_put_contents($this->directory.'/from/vite.config.js', "const port = 3000;\n");
        file_put_contents($this->directory.'/to/vite.config.js', "const port = 5173;\n");
        file_put_contents($this->directory.'/project/vite.config.js', "const port = 4000;\n");

        $merger = new NonPhpFileMerger;
        $first = $merger->sync(
            $this->directory.'/project',
            $this->directory.'/from',
            $this->directory.'/to',
        );
        $artifact = $this->directory.'/project/.laravel-upgrade/merge/vite.config.js.merged';

        self::assertSame(['vite.config.js'], $first['conflicts']);
        self::assertFileExists($artifact);
        self::assertFileExists($artifact.'.json');

        file_put_contents($artifact, "const port = 4000;\nconst strict = true;\n");
        $second = $merger->sync(
            $this->directory.'/project',
            $this->directory.'/from',
            $this->directory.'/to',
        );

        self::assertSame([], $second['conflicts']);
        self::assertSame(['vite.config.js'], $second['changed']);
        self::assertSame(
            "const port = 4000;\nconst strict = true;\n",
            file_get_contents($this->directory.'/project/vite.config.js'),
        );
        self::assertFileDoesNotExist($artifact);
        self::assertFileExists($artifact.'.json');
    }

    public function test_gitignore_resolution_restores_the_managed_artifact_entry(): void
    {
        file_put_contents($this->directory.'/from/.gitignore', "APP_ENV=base\n");
        file_put_contents($this->directory.'/to/.gitignore', "APP_ENV=target\n");
        file_put_contents($this->directory.'/project/.gitignore', "APP_ENV=project\n.laravel-upgrade/\n");

        $merger = new NonPhpFileMerger;
        $first = $merger->sync(
            $this->directory.'/project',
            $this->directory.'/from',
            $this->directory.'/to',
        );
        $artifact = $this->directory.'/project/.laravel-upgrade/merge/.gitignore.merged';

        self::assertSame(['.gitignore'], $first['conflicts']);
        file_put_contents($artifact, "APP_ENV=resolved\n");

        $second = $merger->sync(
            $this->directory.'/project',
            $this->directory.'/from',
            $this->directory.'/to',
        );

        self::assertSame([], $second['conflicts']);
        self::assertSame("APP_ENV=resolved\n.laravel-upgrade/\n", file_get_contents($this->directory.'/project/.gitignore'));
    }

    public function test_pending_non_php_resolution_blocks_when_the_project_file_is_deleted(): void
    {
        file_put_contents($this->directory.'/from/vite.config.js', "const port = 3000;\n");
        file_put_contents($this->directory.'/to/vite.config.js', "const port = 5173;\n");
        file_put_contents($this->directory.'/project/vite.config.js', '');

        $merger = new NonPhpFileMerger;
        $merger->sync($this->directory.'/project', $this->directory.'/from', $this->directory.'/to');
        $artifact = $this->directory.'/project/.laravel-upgrade/merge/vite.config.js.merged';
        $artifactBefore = file_get_contents($artifact);
        $metadataBefore = file_get_contents($artifact.'.json');
        self::assertIsString($artifactBefore);
        self::assertIsString($metadataBefore);

        self::assertTrue(unlink($this->directory.'/project/vite.config.js'));
        $result = $merger->sync($this->directory.'/project', $this->directory.'/from', $this->directory.'/to');

        self::assertSame(['vite.config.js'], $result['conflicts']);
        self::assertFileDoesNotExist($this->directory.'/project/vite.config.js');
        self::assertSame($artifactBefore, file_get_contents($artifact));
        self::assertSame($metadataBefore, file_get_contents($artifact.'.json'));
    }

    public function test_pending_non_php_resolution_blocks_when_the_target_file_is_removed(): void
    {
        file_put_contents($this->directory.'/from/vite.config.js', "const port = 3000;\n");
        file_put_contents($this->directory.'/to/vite.config.js', "const port = 5173;\n");
        file_put_contents($this->directory.'/project/vite.config.js', "const port = 4000;\n");

        $merger = new NonPhpFileMerger;
        $merger->sync($this->directory.'/project', $this->directory.'/from', $this->directory.'/to');
        $artifact = $this->directory.'/project/.laravel-upgrade/merge/vite.config.js.merged';
        $artifactBefore = file_get_contents($artifact);
        $metadataBefore = file_get_contents($artifact.'.json');
        self::assertIsString($artifactBefore);
        self::assertIsString($metadataBefore);

        self::assertTrue(unlink($this->directory.'/to/vite.config.js'));
        $result = $merger->sync($this->directory.'/project', $this->directory.'/from', $this->directory.'/to');

        self::assertSame(['vite.config.js'], $result['conflicts']);
        self::assertSame("const port = 4000;\n", file_get_contents($this->directory.'/project/vite.config.js'));
        self::assertSame($artifactBefore, file_get_contents($artifact));
        self::assertSame($metadataBefore, file_get_contents($artifact.'.json'));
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
            if ($fileInfo->isDir()) {
                rmdir($fileInfo->getPathname());
            } else {
                unlink($fileInfo->getPathname());
            }
        }

        rmdir($directory);
    }
}
