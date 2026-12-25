<?php

declare(strict_types=1);

namespace MuhammadSadeeq\LaravelUpgradesRector\Tests\Upgrade\Skeleton;

use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Skeleton\SkeletonConflictResolver;
use PHPUnit\Framework\TestCase;

final class SkeletonConflictResolverTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/laravel-upgrade-resolution-'.bin2hex(random_bytes(6));
        mkdir($this->directory, 0777, true);
    }

    protected function tearDown(): void
    {
        $this->remove($this->directory);
    }

    public function test_crlf_whitespace_and_diff3_markers_remain_blocking(): void
    {
        $resolver = new SkeletonConflictResolver;
        $artifact = "  ||||||| base\r\nours\r\n  =======\r\ntheirs\r\n>>>>>>> theirs\r\n";

        self::assertSame('created', $resolver->record(
            $this->directory,
            'custom.txt',
            10,
            11,
            "ours\n",
            "base\n",
            "theirs\n",
            $artifact,
        ));

        $result = $resolver->inspect(
            $this->directory,
            'custom.txt',
            10,
            11,
            "ours\n",
            "base\n",
            "theirs\n",
        );

        self::assertSame('blocked', $result['status']);
        self::assertSame('resolution still contains conflict markers', $result['reason']);
    }

    public function test_metadata_only_pending_or_malformed_provenance_blocks_without_regenerating(): void
    {
        $resolver = new SkeletonConflictResolver;
        $artifactPath = $this->directory.'/.laravel-upgrade/merge/custom.txt.merged';
        $metadataPath = $artifactPath.'.json';

        $resolver->record($this->directory, 'custom.txt', 10, 11, 'ours', 'base', 'theirs', 'generated');
        self::assertTrue(unlink($artifactPath));

        $missingArtifact = $resolver->inspect($this->directory, 'custom.txt', 10, 11, 'ours', 'base', 'theirs');
        self::assertSame('blocked', $missingArtifact['status']);
        self::assertSame('missing resolution artifact for provenance sidecar', $missingArtifact['reason']);

        file_put_contents($metadataPath, '{bad json');
        $malformed = $resolver->inspect($this->directory, 'custom.txt', 10, 11, 'ours', 'base', 'theirs');
        self::assertSame('blocked', $malformed['status']);
        self::assertSame('malformed resolution provenance', $malformed['reason']);
        self::assertFileDoesNotExist($artifactPath);
    }

    public function test_traversal_and_symlinked_artifact_parents_are_rejected(): void
    {
        $resolver = new SkeletonConflictResolver;
        $outside = $this->directory.'/outside';
        mkdir($outside, 0777, true);
        mkdir($this->directory.'/.laravel-upgrade/merge', 0777, true);
        self::assertTrue(symlink($outside, $this->directory.'/.laravel-upgrade/merge/nested'));

        self::assertSame('rejected', $resolver->record(
            $this->directory,
            'nested/custom.txt',
            10,
            11,
            'ours',
            'base',
            'theirs',
            'resolution',
        ));
        self::assertSame([], array_values(array_diff(scandir($outside) ?: [], ['.', '..'])));
        self::assertSame('rejected', $resolver->record(
            $this->directory,
            '../outside.txt',
            10,
            11,
            'ours',
            'base',
            'theirs',
            'resolution',
        ));
    }

    public function test_discovery_rejects_a_symlinked_upgrade_directory_before_traversal(): void
    {
        $resolver = new SkeletonConflictResolver;
        $outside = $this->directory.'/outside-upgrade';
        mkdir($outside.'/merge', 0777, true);
        file_put_contents($outside.'/merge/custom.txt.merged', 'resolution');
        self::assertTrue(symlink($outside, $this->directory.'/.laravel-upgrade'));

        self::assertSame(
            ['paths' => [], 'unsafe' => ['.laravel-upgrade']],
            $resolver->discover($this->directory),
        );
    }

    public function test_applied_receipt_is_idempotent_and_allows_a_later_transition(): void
    {
        $resolver = new SkeletonConflictResolver;
        $resolver->record($this->directory, 'custom.txt', 10, 11, 'ours', 'base', 'theirs', 'generated');

        $ready = $resolver->inspect($this->directory, 'custom.txt', 10, 11, 'ours', 'base', 'theirs');
        self::assertSame('ready', $ready['status']);
        $resolver->markApplied($this->directory, 'custom.txt', 'resolved');

        $applied = $resolver->inspect($this->directory, 'custom.txt', 10, 11, 'resolved', 'base', 'theirs');
        self::assertSame('applied', $applied['status']);
        self::assertFileDoesNotExist($this->directory.'/.laravel-upgrade/merge/custom.txt.merged');

        self::assertSame('created', $resolver->record(
            $this->directory,
            'custom.txt',
            11,
            12,
            'resolved',
            'theirs',
            'target 12',
            'new conflict',
        ));
        self::assertFileExists($this->directory.'/.laravel-upgrade/merge/custom.txt.merged');
    }

    private function remove(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            @unlink($path);

            return;
        }

        if (! is_dir($path)) {
            return;
        }

        foreach (scandir($path) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }

            $this->remove($path.'/'.$entry);
        }

        @rmdir($path);
    }
}
