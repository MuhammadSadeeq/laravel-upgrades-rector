<?php

declare(strict_types=1);

namespace MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Skeleton;

use JsonException;
use RuntimeException;

/**
 * Owns the on-disk protocol for resolving skeleton merge conflicts.
 *
 * A .merged file is user-editable, so its contents are deliberately not
 * hashed. The sidecar records the exact transition and merge inputs that made
 * the artifact applicable. This prevents a resolution from being consumed
 * after the project or snapshots have changed.
 */
final class SkeletonConflictResolver
{
    private const FORMAT = 1;

    /**
     * @return array{status: 'none'|'ready'|'applied'|'blocked', content: ?string, reason: ?string}
     */
    public function inspect(
        string $projectDirectory,
        string $relative,
        int $fromMajor,
        int $targetMajor,
        string $projectContents,
        string $baseContents,
        string $targetContents,
    ): array {
        $paths = $this->paths($projectDirectory, $relative);

        if ($paths === null) {
            return ['status' => 'blocked', 'content' => null, 'reason' => 'unsafe artifact path'];
        }

        $artifactExists = is_file($paths['artifact']) && ! is_link($paths['artifact']);
        $metadataExists = is_file($paths['metadata']) && ! is_link($paths['metadata']);
        $artifactPresent = file_exists($paths['artifact']) || is_link($paths['artifact']);
        $metadataPresent = file_exists($paths['metadata']) || is_link($paths['metadata']);

        if (! $artifactPresent && ! $metadataPresent) {
            return ['status' => 'none', 'content' => null, 'reason' => null];
        }

        if (! $artifactExists && $metadataExists) {
            $metadataContents = file_get_contents($paths['metadata']);

            if ($metadataContents === false) {
                return ['status' => 'blocked', 'content' => null, 'reason' => 'unreadable resolution provenance'];
            }

            try {
                $metadata = json_decode($metadataContents, true, 512, JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                return ['status' => 'blocked', 'content' => null, 'reason' => 'malformed resolution provenance'];
            }

            // Applied checkpoints belong to one transition. A later
            // transition must be free to inspect the same project file again.
            if (is_array($metadata)
                && $this->isAppliedCheckpointData($metadata)
                && ($metadata['projectPath'] ?? null) === $relative
                && ($metadata['fromMajor'] ?? null) === $fromMajor
                && ($metadata['targetMajor'] ?? null) === $targetMajor
                && ($metadata['baseSha256'] ?? null) === hash('sha256', $baseContents)
                && ($metadata['targetSha256'] ?? null) === hash('sha256', $targetContents)
                && ($metadata['appliedProjectSha256'] ?? null) === hash('sha256', $projectContents)) {
                return ['status' => 'applied', 'content' => null, 'reason' => null];
            }

            if (is_array($metadata) && $this->isAppliedCheckpointData($metadata)) {
                return ['status' => 'none', 'content' => null, 'reason' => null];
            }

            return ['status' => 'blocked', 'content' => null, 'reason' => 'missing resolution artifact for provenance sidecar'];
        }

        if (! $artifactExists || ! $metadataExists) {
            return ['status' => 'blocked', 'content' => null, 'reason' => 'missing or unsafe provenance sidecar'];
        }

        $metadataContents = file_get_contents($paths['metadata']);
        $artifactContents = file_get_contents($paths['artifact']);

        if ($metadataContents === false || $artifactContents === false) {
            return ['status' => 'blocked', 'content' => null, 'reason' => 'unreadable resolution artifact'];
        }

        try {
            $metadata = json_decode($metadataContents, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return ['status' => 'blocked', 'content' => null, 'reason' => 'malformed resolution provenance'];
        }

        if (! is_array($metadata)) {
            return ['status' => 'blocked', 'content' => null, 'reason' => 'malformed resolution provenance'];
        }

        $metadataObject = [];

        foreach ($metadata as $key => $value) {
            if (! is_string($key)) {
                return ['status' => 'blocked', 'content' => null, 'reason' => 'malformed resolution provenance'];
            }

            $metadataObject[$key] = $value;
        }

        if (! $this->validMetadata(
            $metadataObject,
            $relative,
            $fromMajor,
            $targetMajor,
            $projectContents,
            $baseContents,
            $targetContents,
        )) {
            return ['status' => 'blocked', 'content' => null, 'reason' => 'stale or malformed resolution provenance'];
        }

        if ($this->hasConflictMarkers($artifactContents)) {
            return ['status' => 'blocked', 'content' => null, 'reason' => 'resolution still contains conflict markers'];
        }

        return ['status' => 'ready', 'content' => $artifactContents, 'reason' => null];
    }

    /**
     * Discover merge artifacts before a synchronizer branches on project or
     * snapshot file existence. This keeps a pending resolution from silently
     * disappearing when a user deletes a file or an upstream snapshot removes
     * it on a later retry.
     *
     * @return array{paths: list<string>, unsafe: list<string>}
     */
    public function discover(string $projectDirectory): array
    {
        $projectDirectory = rtrim($projectDirectory, '/');
        $upgradeDirectory = $projectDirectory.'/.laravel-upgrade';
        $mergeDirectory = $upgradeDirectory.'/merge';

        if (is_link($projectDirectory) || is_link($upgradeDirectory)) {
            return ['paths' => [], 'unsafe' => ['.laravel-upgrade']];
        }

        if (is_link($mergeDirectory)) {
            return ['paths' => [], 'unsafe' => ['.laravel-upgrade/merge']];
        }

        if (! is_dir($mergeDirectory)) {
            return ['paths' => [], 'unsafe' => []];
        }

        $paths = [];
        $unsafe = [];

        try {
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($mergeDirectory, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::SELF_FIRST,
            );
        } catch (\UnexpectedValueException) {
            return ['paths' => [], 'unsafe' => ['.laravel-upgrade/merge']];
        }

        try {
            foreach ($iterator as $fileInfo) {
                /** @var \SplFileInfo $fileInfo */
                $absolute = $fileInfo->getPathname();
                $relative = str_replace(
                    '\\',
                    '/',
                    substr($absolute, strlen($mergeDirectory) + 1),
                );

                if (is_link($absolute)) {
                    $unsafe[] = $relative;

                    continue;
                }

                if (! $fileInfo->isFile()) {
                    if (str_ends_with($relative, '.merged') || str_ends_with($relative, '.merged.json')) {
                        $unsafe[] = $relative;
                    }

                    continue;
                }

                $candidate = null;

                if (str_ends_with($relative, '.merged.json')) {
                    $candidate = substr($relative, 0, -strlen('.merged.json'));
                } elseif (str_ends_with($relative, '.merged')) {
                    $candidate = substr($relative, 0, -strlen('.merged'));
                }

                if (! is_string($candidate) || $candidate === '') {
                    continue;
                }

                if ($this->paths($projectDirectory, $candidate) === null) {
                    $unsafe[] = $relative;

                    continue;
                }

                $paths[] = $candidate;
            }
        } catch (\UnexpectedValueException) {
            return ['paths' => [], 'unsafe' => ['.laravel-upgrade/merge']];
        }

        $paths = array_values(array_unique($paths));
        $unsafe = array_values(array_unique($unsafe));
        sort($paths);
        sort($unsafe);

        return ['paths' => $paths, 'unsafe' => $unsafe];
    }

    public function hasPendingArtifact(string $projectDirectory, string $relative): bool
    {
        $paths = $this->paths($projectDirectory, $relative);

        return $paths !== null && (file_exists($paths['artifact']) || is_link($paths['artifact']));
    }

    /**
     * Stores a newly generated conflict without replacing an existing artifact.
     *
     * @return 'created'|'preserved'|'rejected'
     */
    public function record(
        string $projectDirectory,
        string $relative,
        int $fromMajor,
        int $targetMajor,
        string $projectContents,
        string $baseContents,
        string $targetContents,
        string $conflictContents,
        bool $dryRun = false,
    ): string {
        if ($dryRun) {
            return 'preserved';
        }

        $paths = $this->paths($projectDirectory, $relative);

        if ($paths === null) {
            return 'rejected';
        }

        if (file_exists($paths['artifact']) || is_link($paths['artifact'])) {
            return 'preserved';
        }

        if (file_exists($paths['metadata']) || is_link($paths['metadata'])) {
            if (is_link($paths['metadata']) || ! $this->isAppliedCheckpoint($paths['metadata'])) {
                return 'preserved';
            }
        }

        $metadata = [
            'format' => self::FORMAT,
            'projectPath' => $relative,
            'fromMajor' => $fromMajor,
            'targetMajor' => $targetMajor,
            'projectSha256' => hash('sha256', $projectContents),
            'baseSha256' => hash('sha256', $baseContents),
            'targetSha256' => hash('sha256', $targetContents),
        ];

        try {
            $metadataContents = json_encode($metadata, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT)."\n";
        } catch (JsonException $exception) {
            throw new RuntimeException('Could not encode skeleton conflict provenance.', 0, $exception);
        }

        $this->write($paths['artifact'], $conflictContents);
        $this->write($paths['metadata'], $metadataContents);

        return 'created';
    }

    /**
     * Records a successful apply and removes the editable artifact.
     */
    public function markApplied(string $projectDirectory, string $relative, string $appliedContents): void
    {
        $paths = $this->paths($projectDirectory, $relative);

        if ($paths === null) {
            throw new RuntimeException('Cannot consume a skeleton resolution outside the project merge directory.');
        }

        if (is_link($paths['artifact']) || is_link($paths['metadata'])) {
            throw new RuntimeException('Cannot consume a skeleton resolution through a symlink.');
        }

        if (! is_file($paths['metadata'])) {
            throw new RuntimeException(sprintf('Could not find skeleton resolution provenance "%s".', $relative));
        }

        $metadataContents = file_get_contents($paths['metadata']);

        if ($metadataContents === false) {
            throw new RuntimeException(sprintf('Could not read skeleton resolution provenance "%s".', $relative));
        }

        try {
            $metadata = json_decode($metadataContents, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new RuntimeException(sprintf('Could not decode skeleton resolution provenance "%s".', $relative), 0, $exception);
        }

        if (! is_array($metadata)) {
            throw new RuntimeException(sprintf('Skeleton resolution provenance "%s" is malformed.', $relative));
        }

        $metadata['state'] = 'applied';
        $metadata['appliedProjectSha256'] = hash('sha256', $appliedContents);

        try {
            $updatedMetadata = json_encode($metadata, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT)."\n";
        } catch (JsonException $exception) {
            throw new RuntimeException(sprintf('Could not encode skeleton resolution provenance "%s".', $relative), 0, $exception);
        }

        $this->write($paths['metadata'], $updatedMetadata);

        if (is_file($paths['artifact']) && ! unlink($paths['artifact'])) {
            throw new RuntimeException(sprintf('Could not remove resolved skeleton artifact "%s".', $relative));
        }
    }

    /**
     * @return array{artifact: string, metadata: string}|null
     */
    private function paths(string $projectDirectory, string $relative): ?array
    {
        $relative = str_replace('\\', '/', $relative);

        if ($relative === '' || str_starts_with($relative, '/') || str_contains($relative, "\0")) {
            return null;
        }

        $parts = explode('/', $relative);

        foreach ($parts as $part) {
            if ($part === '' || $part === '.' || $part === '..') {
                return null;
            }
        }

        $mergeDirectory = rtrim($projectDirectory, '/').'/.laravel-upgrade/merge';
        $artifact = $mergeDirectory.'/'.$relative.'.merged';
        $metadata = $artifact.'.json';

        foreach ([$projectDirectory, rtrim($projectDirectory, '/').'/.laravel-upgrade', $mergeDirectory] as $directory) {
            if (is_link($directory)) {
                return null;
            }
        }

        $cursor = $mergeDirectory;

        foreach (array_slice($parts, 0, -1) as $part) {
            $cursor .= '/'.$part;

            if (is_link($cursor)) {
                return null;
            }
        }

        $projectCursor = rtrim($projectDirectory, '/');

        foreach ($parts as $part) {
            $projectCursor .= '/'.$part;

            if (is_link($projectCursor)) {
                return null;
            }
        }

        if (is_link($artifact) || is_link($metadata)) {
            return null;
        }

        return ['artifact' => $artifact, 'metadata' => $metadata];
    }

    /**
     * @param  array<string, mixed>  $metadata
     */
    private function validMetadata(
        array $metadata,
        string $relative,
        int $fromMajor,
        int $targetMajor,
        string $projectContents,
        string $baseContents,
        string $targetContents,
    ): bool {
        $expected = [
            'format' => self::FORMAT,
            'projectPath' => $relative,
            'fromMajor' => $fromMajor,
            'targetMajor' => $targetMajor,
            'projectSha256' => hash('sha256', $projectContents),
            'baseSha256' => hash('sha256', $baseContents),
            'targetSha256' => hash('sha256', $targetContents),
        ];

        foreach ($expected as $key => $value) {
            if (! array_key_exists($key, $metadata) || $metadata[$key] !== $value) {
                return false;
            }
        }

        if (array_key_exists('state', $metadata) || array_key_exists('appliedProjectSha256', $metadata)) {
            return false;
        }

        return true;
    }

    private function hasConflictMarkers(string $contents): bool
    {
        return preg_match('/^[ \t]*(?:<<<<<<<|=======|>>>>>>>|\|\|\|\|\|\|\|)(?:[ \t].*)?[ \t]*\r?$/m', $contents) === 1;
    }

    private function isAppliedCheckpoint(string $path): bool
    {
        $contents = file_get_contents($path);

        if ($contents === false) {
            return false;
        }

        try {
            $metadata = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return false;
        }

        return is_array($metadata) && $this->isAppliedCheckpointData($metadata);
    }

    /** @param array<mixed, mixed> $metadata */
    private function isAppliedCheckpointData(array $metadata): bool
    {
        return ($metadata['format'] ?? null) === self::FORMAT
            && ($metadata['state'] ?? null) === 'applied'
            && is_string($metadata['projectPath'] ?? null)
            && is_string($metadata['projectSha256'] ?? null)
            && is_string($metadata['baseSha256'] ?? null)
            && is_string($metadata['targetSha256'] ?? null)
            && is_int($metadata['fromMajor'] ?? null)
            && is_int($metadata['targetMajor'] ?? null)
            && is_string($metadata['appliedProjectSha256'] ?? null);
    }

    private function write(string $path, string $contents): void
    {
        $directory = dirname($path);

        if (! is_dir($directory) && (! mkdir($directory, 0777, true) && ! is_dir($directory))) {
            throw new RuntimeException(sprintf('Could not create skeleton merge directory "%s".', $directory));
        }

        if (is_link($directory) || is_link($path)) {
            throw new RuntimeException(sprintf('Refusing to write skeleton resolution through symlink "%s".', $path));
        }

        $temporaryPath = tempnam($directory, basename($path).'.tmp-');

        if ($temporaryPath === false) {
            throw new RuntimeException(sprintf('Could not create temporary skeleton resolution "%s".', $path));
        }

        try {
            $written = file_put_contents($temporaryPath, $contents, LOCK_EX);

            if ($written !== strlen($contents)) {
                throw new RuntimeException(sprintf('Could not write skeleton resolution "%s".', $path));
            }

            if (! chmod($temporaryPath, 0644) || ! rename($temporaryPath, $path)) {
                throw new RuntimeException(sprintf('Could not replace skeleton resolution "%s".', $path));
            }
        } finally {
            if (is_file($temporaryPath)) {
                unlink($temporaryPath);
            }
        }
    }
}
