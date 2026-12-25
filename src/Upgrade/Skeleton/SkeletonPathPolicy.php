<?php

declare(strict_types=1);

namespace MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Skeleton;

/**
 * Identifies files that belong to the laravel/laravel repository rather than
 * to an application created from its skeleton.
 */
final class SkeletonPathPolicy
{
    /** @var list<string> */
    private const REPOSITORY_FILES = [
        'AGENTS.md',
        'CHANGELOG.md',
        'CLAUDE.md',
        '.npmrc',
    ];

    public static function isRepositoryOnly(string $relative): bool
    {
        $relative = str_replace('\\', '/', ltrim($relative, '/'));

        return in_array($relative, self::REPOSITORY_FILES, true)
            || str_starts_with($relative, '.github/');
    }
}
