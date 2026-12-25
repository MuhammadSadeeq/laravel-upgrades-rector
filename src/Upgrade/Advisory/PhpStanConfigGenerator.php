<?php

declare(strict_types=1);

namespace MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Advisory;

use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\SupportPolicy;
use RuntimeException;

/**
 * Generates the per-run PHPStan configuration used by AdvisoryStep.
 *
 * The generated configuration is deliberately separate from the packaged
 * rule neon: the orchestrator can add project facts without modifying either
 * the package or the application's configuration. The application's general
 * PHPStan configuration is intentionally not included: its unrelated rules,
 * paths, and level must not leak into upgrade advisories.
 */
final class PhpStanConfigGenerator
{
    /** The newest PHP version that every supported PHPStan release accepts. */
    private const MAX_PHP_VERSION_ID = 80599;

    /** The newest PHP version accepted since PHPStan 2.3. */
    private const MAX_PHP_VERSION_ID_SINCE_2_3 = 80699;

    public function __construct(
        private readonly string $packageRoot = __DIR__.'/../../..',
        ?SupportPolicy $supportPolicy = null,
        private readonly int $phpVersionId = PHP_VERSION_ID,
    ) {
        $this->supportPolicy = $supportPolicy ?? SupportPolicy::default();
    }

    private readonly SupportPolicy $supportPolicy;

    /**
     * @param  list<string>  $databaseDrivers
     */
    public function generate(
        string $workingDirectory,
        int $targetMajor,
        string $outputDirectory,
        array $databaseDrivers = [],
        ?string $queueDefault = null,
        ?string $sessionSerialization = null,
        bool $localDiskRootConfigured = false,
        ?bool $localDiskIsDefault = null,
    ): string {
        if (! $this->supportPolicy->isSupportedTarget($targetMajor)) {
            throw new RuntimeException(sprintf('Unsupported Laravel advisory target %d.', $targetMajor));
        }

        $packageNeon = realpath($this->packageRoot.'/resources/phpstan/upgrade-'.$targetMajor.'.neon');

        if ($packageNeon === false || ! is_file($packageNeon)) {
            throw new RuntimeException(sprintf('Packaged PHPStan config for Laravel %d was not found.', $targetMajor));
        }

        if (! is_dir($outputDirectory) && ! mkdir($outputDirectory, 0777, true) && ! is_dir($outputDirectory)) {
            throw new RuntimeException(sprintf('Could not create PHPStan config directory "%s".', $outputDirectory));
        }

        $includes = [$packageNeon];

        $larastan = realpath($workingDirectory.'/vendor/larastan/larastan/extension.neon');

        if ($larastan !== false && is_file($larastan)) {
            $includes[] = $larastan;
        }

        $includeLines = implode("\n", array_map(
            fn (string $path): string => '    - '.$this->neonString($path),
            $includes,
        ));
        $drivers = $databaseDrivers === []
            ? '[]'
            : "\n".implode("\n", array_map(
                fn (string $driver): string => '            - '.$this->neonString($driver),
                $databaseDrivers,
            ));
        $serviceDrivers = $databaseDrivers === []
            ? '[]'
            : "\n".implode("\n", array_map(
                fn (string $driver): string => '                - '.$this->neonString($driver),
                $databaseDrivers,
            ));
        $queue = $queueDefault === null ? 'null' : $this->neonString($queueDefault);
        $serialization = $sessionSerialization === null ? 'null' : $this->neonString($sessionSerialization);
        $localDisk = $localDiskRootConfigured ? 'true' : 'false';
        $localDiskDefault = $localDiskIsDefault === null ? 'null' : ($localDiskIsDefault ? 'true' : 'false');
        $contextServices = $targetMajor === 11
            ? <<<NEON

services:
    afterCommitWithSyncQueueRule:
        arguments:
            queueDefault: {$queue}
    mariaDbUuidColumnRule:
        arguments:
            databaseDrivers: {$serviceDrivers}
    errorFormatter.laravelUpgradeJson:
        class: MuhammadSadeeq\LaravelUpgradesRector\PHPStan\JsonErrorFormatter
        arguments:
            pretty: false
NEON
            : ($targetMajor === 12 ? <<<NEON

services:
    localDiskDefaultRootRule:
        arguments:
            localDiskRootConfigured: {$localDisk}
            localDiskIsDefault: {$localDiskDefault}
    errorFormatter.laravelUpgradeJson:
        class: MuhammadSadeeq\LaravelUpgradesRector\PHPStan\JsonErrorFormatter
        arguments:
            pretty: false
NEON
                : <<<NEON

services:
    errorFormatter.laravelUpgradeJson:
        class: MuhammadSadeeq\LaravelUpgradesRector\PHPStan\JsonErrorFormatter
        arguments:
            pretty: false
NEON);
        $phpVersion = $this->phpVersion($workingDirectory);
        $contents = <<<NEON
includes:
{$includeLines}

parametersSchema:
    laravelUpgrade: structure({
        databaseDrivers: listOf(string()),
        queueDefault: schema(string(), nullable()),
        sessionSerialization: schema(string(), nullable()),
        localDiskRootConfigured: bool(),
        localDiskIsDefault: schema(bool(), nullable())
    })

parameters:
    phpVersion: {$phpVersion}
    laravelUpgrade:
        databaseDrivers: {$drivers}
        queueDefault: {$queue}
        sessionSerialization: {$serialization}
        localDiskRootConfigured: {$localDisk}
        localDiskIsDefault: {$localDiskDefault}
{$contextServices}

NEON;

        $path = rtrim($outputDirectory, '/\\').'/phpstan-'.$targetMajor.'.neon';

        if (file_put_contents($path, $contents) === false) {
            throw new RuntimeException(sprintf('Could not write PHPStan config "%s".', $path));
        }

        return $path;
    }

    /**
     * The project runs on the current PHP version. Without this setting,
     * PHPStan derives an older one from composer.json and reports newer syntax
     * as an error. It also refuses versions that it does not know yet.
     */
    private function phpVersion(string $workingDirectory): int
    {
        $phpStan = $this->installedPhpStanVersion($workingDirectory);
        $maximum = $phpStan !== null && version_compare($phpStan, '2.3.0', '>=')
            ? self::MAX_PHP_VERSION_ID_SINCE_2_3
            : self::MAX_PHP_VERSION_ID;

        return min($this->phpVersionId, $maximum);
    }

    private function installedPhpStanVersion(string $workingDirectory): ?string
    {
        $path = $workingDirectory.'/vendor/composer/installed.json';

        if (! is_file($path)) {
            return null;
        }

        $installed = json_decode((string) file_get_contents($path), true);
        $packages = is_array($installed) ? ($installed['packages'] ?? null) : null;

        if (! is_array($packages)) {
            return null;
        }

        foreach ($packages as $package) {
            if (! is_array($package) || ($package['name'] ?? null) !== 'phpstan/phpstan') {
                continue;
            }

            $version = $package['version'] ?? null;

            return is_string($version) ? ltrim($version, 'v') : null;
        }

        return null;
    }

    private function neonString(string $value): string
    {
        return "'".str_replace(['\\', "'"], ['\\\\', "\\'"], $value)."'";
    }
}
