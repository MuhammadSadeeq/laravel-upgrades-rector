<?php

declare(strict_types=1);

namespace MuhammadSadeeq\LaravelUpgradesRector\Tests\Upgrade\Release;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * Guards the export-ignore rules that shape the Composer dist archive.
 */
final class DistArchiveTest extends TestCase
{
    /**
     * Resources that are absent from the archive on purpose: maintainer guide
     * snapshots, and repository-only files that the .gitattributes vendored
     * with each skeleton already exports without.
     */
    private const OMITTED_RESOURCES = '~^resources/(guides/|skeletons/\d+/(\.github/|CHANGELOG\.md$|\.styleci\.yml$))~';

    public function test_every_runtime_file_is_exported(): void
    {
        $omitted = array_filter(
            $this->omittedFiles(),
            static fn (string $file): bool => preg_match('~^(src|config|resources)/|^(composer\.json|bin/laravel-upgrade)$~', $file) === 1
                && preg_match(self::OMITTED_RESOURCES, $file) !== 1,
        );

        self::assertSame([], array_values($omitted));
    }

    public function test_development_files_are_not_exported(): void
    {
        $omitted = $this->omittedFiles();

        foreach (['tests/bootstrap.php', '.github/workflows/tests.yml', 'phpunit.xml', 'phpstan.neon', 'CONTRIBUTING.md', 'bin/e2e'] as $file) {
            self::assertContains($file, $omitted);
        }
    }

    /** @return list<string> Tracked files that `git archive` leaves out. */
    private function omittedFiles(): array
    {
        $root = dirname(__DIR__, 3);

        if (! file_exists($root.'/.git')) {
            self::markTestSkipped('Export rules can only be checked in a git checkout.');
        }

        $files = array_values(array_filter(explode("\0", $this->git($root, ['ls-files', '-z']))));
        $paths = [];

        foreach ($files as $file) {
            for ($path = $file; $path !== '.'; $path = dirname($path)) {
                $paths[$path] = true;
            }
        }

        $attributes = explode("\0", $this->git(
            $root,
            ['check-attr', '--stdin', '-z', 'export-ignore'],
            implode("\0", array_keys($paths))."\0",
        ));
        $ignored = [];

        foreach (array_chunk($attributes, 3) as $record) {
            if (($record[2] ?? null) === 'set') {
                $ignored[$record[0]] = true;
            }
        }

        return array_values(array_filter($files, static function (string $file) use ($ignored): bool {
            for ($path = $file; $path !== '.'; $path = dirname($path)) {
                if (isset($ignored[$path])) {
                    return true;
                }
            }

            return false;
        }));
    }

    /** @param list<string> $arguments */
    private function git(string $root, array $arguments, ?string $input = null): string
    {
        $process = new Process(['git', ...$arguments], $root, null, $input);
        $process->mustRun();

        return $process->getOutput();
    }
}
