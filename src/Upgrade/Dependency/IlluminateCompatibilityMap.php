<?php

declare(strict_types=1);

namespace MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Dependency;

/**
 * The first-party Illuminate packages are released on the corresponding
 * Laravel major line. Keep this map explicit so direct component requirements
 * do not depend on Packagist metadata (or on laravel/framework's replaces
 * entries) to establish their target-major floor.
 */
final class IlluminateCompatibilityMap
{
    /** @var array<int, array<string, true>> */
    private const COMPONENTS_BY_MAJOR = [
        11 => [
            'auth' => true,
            'broadcasting' => true,
            'bus' => true,
            'cache' => true,
            'collections' => true,
            'concurrency' => true,
            'conditionable' => true,
            'config' => true,
            'console' => true,
            'container' => true,
            'contracts' => true,
            'cookie' => true,
            'database' => true,
            'encryption' => true,
            'events' => true,
            'filesystem' => true,
            'hashing' => true,
            'http' => true,
            'log' => true,
            'macroable' => true,
            'mail' => true,
            'notifications' => true,
            'pagination' => true,
            'pipeline' => true,
            'process' => true,
            'queue' => true,
            'redis' => true,
            'routing' => true,
            'session' => true,
            'support' => true,
            'testing' => true,
            'translation' => true,
            'validation' => true,
            'view' => true,
        ],
        12 => [
            'auth' => true,
            'broadcasting' => true,
            'bus' => true,
            'cache' => true,
            'collections' => true,
            'concurrency' => true,
            'conditionable' => true,
            'config' => true,
            'console' => true,
            'container' => true,
            'contracts' => true,
            'cookie' => true,
            'database' => true,
            'encryption' => true,
            'events' => true,
            'filesystem' => true,
            'hashing' => true,
            'http' => true,
            'json-schema' => true,
            'log' => true,
            'macroable' => true,
            'mail' => true,
            'notifications' => true,
            'pagination' => true,
            'pipeline' => true,
            'process' => true,
            'queue' => true,
            'reflection' => true,
            'redis' => true,
            'routing' => true,
            'session' => true,
            'support' => true,
            'testing' => true,
            'translation' => true,
            'validation' => true,
            'view' => true,
        ],
        13 => [
            'auth' => true,
            'broadcasting' => true,
            'bus' => true,
            'cache' => true,
            'collections' => true,
            'concurrency' => true,
            'conditionable' => true,
            'config' => true,
            'console' => true,
            'container' => true,
            'contracts' => true,
            'cookie' => true,
            'database' => true,
            'encryption' => true,
            'events' => true,
            'filesystem' => true,
            'hashing' => true,
            'http' => true,
            'image' => true,
            'json-schema' => true,
            'log' => true,
            'macroable' => true,
            'mail' => true,
            'notifications' => true,
            'pagination' => true,
            'pipeline' => true,
            'process' => true,
            'queue' => true,
            'redis' => true,
            'reflection' => true,
            'routing' => true,
            'session' => true,
            'support' => true,
            'testing' => true,
            'translation' => true,
            'validation' => true,
            'view' => true,
        ],
    ];

    /**
     * @return list<string>
     */
    public static function packagesForMajor(int $targetMajor): array
    {
        $components = self::COMPONENTS_BY_MAJOR[$targetMajor] ?? [];

        return array_map(
            static fn (string $component): string => 'illuminate/'.$component,
            array_keys($components),
        );
    }

    public static function minimumVersionFor(string $package, int $targetMajor): ?string
    {
        if (! str_starts_with($package, 'illuminate/')) {
            return null;
        }

        $component = substr($package, strlen('illuminate/'));

        if (! isset(self::COMPONENTS_BY_MAJOR[$targetMajor][$component])) {
            return null;
        }

        // Illuminate's component versions track the Laravel major. Keep the
        // two-part form used by published package constraints (e.g. ^13.0).
        return $targetMajor.'.0';
    }
}
