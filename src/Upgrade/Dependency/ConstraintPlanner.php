<?php

declare(strict_types=1);

namespace MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Dependency;

use Composer\Semver\Intervals;
use Composer\Semver\VersionParser;
use InvalidArgumentException;
use MuhammadSadeeq\LaravelUpgradesRector\Support\Compat\CompatFileLoader;

/**
 * Decides, per direct dependency, whether the current constraint already
 * admits versions that support the target major, must be replaced, or can be
 * removed. All version comparisons run through composer/semver.
 *
 * Semantics:
 * - regular packages are kept when their constraint intersects with
 *   ">= matrix-minimum" (i.e. some installable version supports the target);
 *   anything else is bumped to `^<minimum>`, or widened with the existing
 *   branches when the effective policy is `widen`;
 * - the `php` platform requirement additionally must not admit ANY version
 *   below the required floor (e.g. `^8.1` becomes `^8.2` even though `^8.1`
 *   admits 8.2), matching the upgrade guides;
 * - removals happen only when nothing else locked requires the package and the
 *   application's own code does not use it.
 */
final class ConstraintPlanner
{
    private const PLATFORM_PACKAGE = 'php';

    /**
     * Namespaces whose use by the application keeps a removable package.
     *
     * @var array<string, string>
     */
    private const PACKAGE_NAMESPACES = [
        'doctrine/dbal' => 'Doctrine\\DBAL\\',
        'spatie/once' => 'Spatie\\Once\\',
    ];

    public function __construct(
        private readonly CompatibilityMatrix $matrix,
        private readonly string $removalsJsonPath,
        private readonly ApplicationUsageFinder $usageFinder = new ApplicationUsageFinder,
    ) {}

    /**
     * @param  array<string, mixed>  $manifest  decoded composer.json
     * @param  array<string, array<string, mixed>>  $lockedPackages  decoded composer.lock entries keyed by name
     * @param  string|null  $projectDirectory  scanned for application code that uses a removable package
     * @return list<DependencyDecision>
     */
    public function planAll(
        int $targetMajor,
        array $manifest,
        array $lockedPackages,
        ?string $constraintPolicy = null,
        ?string $projectDirectory = null,
    ): array {
        $constraintPolicy = $this->effectiveConstraintPolicy($manifest, $constraintPolicy);
        $decisions = $this->planRemovals($targetMajor, $manifest, $lockedPackages, $projectDirectory);

        $handledByRemovalPolicy = [];

        foreach ($decisions as $decision) {
            $handledByRemovalPolicy[$decision->package] = true;
        }

        return array_merge(
            $decisions,
            $this->plan($targetMajor, $manifest, $handledByRemovalPolicy, $lockedPackages, $constraintPolicy)
        );
    }

    /**
     * Resolve the policy used for a manifest. D1 requires library packages to
     * remain installable for both their previous and target Laravel majors;
     * an explicit CLI policy still overrides that default.
     *
     * @param  array<string, mixed>  $manifest
     */
    public function effectiveConstraintPolicy(array $manifest, ?string $constraintPolicy = null): string
    {
        if ($constraintPolicy === null || trim($constraintPolicy) === '') {
            $type = $manifest['type'] ?? null;
            $isLibrary = $type === null || (is_string($type) && trim($type) === '') || $type === 'library';

            return $isLibrary ? 'widen' : 'replace';
        }

        $constraintPolicy = trim($constraintPolicy);

        if (! in_array($constraintPolicy, ['replace', 'widen'], true)) {
            throw new InvalidArgumentException('Constraint policy must be either replace or widen.');
        }

        return $constraintPolicy;
    }

    /**
     * Return the compatibility floor used for a package in a target major.
     *
     * Dependency recovery uses this for Composer's platform diagnostics so
     * the reported `why-not php` query is tied to the same matrix as planning.
     */
    public function minimumVersionFor(string $package, int $targetMajor): ?string
    {
        return $this->matrix->minimumVersionFor($package, $targetMajor);
    }

    /**
     * @param  array<string, mixed>  $manifest
     * @param  array<string, true>  $skipPackages
     * @param  array<string, array<string, mixed>>  $lockedPackages
     * @return list<DependencyDecision>
     */
    public function plan(
        int $targetMajor,
        array $manifest,
        array $skipPackages = [],
        array $lockedPackages = [],
        ?string $constraintPolicy = null,
    ): array {
        $constraintPolicy = $this->effectiveConstraintPolicy($manifest, $constraintPolicy);
        $decisions = [];

        foreach (['require', 'require-dev'] as $section) {
            $constraints = $manifest[$section] ?? null;

            if (! is_array($constraints)) {
                continue;
            }

            foreach ($constraints as $package => $constraint) {
                if (! is_string($package) || ! is_string($constraint)) {
                    continue;
                }

                if (isset($skipPackages[$package])) {
                    continue;
                }

                $decisions[] = $this->planPackage(
                    $targetMajor,
                    $this->matrix,
                    $package,
                    $section,
                    $constraint,
                    $lockedPackages,
                    $constraintPolicy,
                );
            }
        }

        return $decisions;
    }

    /** @param array<string, array<string, mixed>> $lockedPackages */
    private function planPackage(
        int $targetMajor,
        CompatibilityMatrix $matrix,
        string $package,
        string $section,
        string $currentConstraint,
        array $lockedPackages,
        string $constraintPolicy,
    ): DependencyDecision {
        $installed = $this->installedVersion($package, $lockedPackages);
        $installedSource = $this->installedSource($package, $lockedPackages);
        // The php platform requirement is compared against the matrix floor.
        $minimum = $matrix->minimumVersionFor($package, $targetMajor);

        if ($minimum === null) {
            return new DependencyDecision(
                $package,
                $section,
                $currentConstraint,
                null,
                DependencyDecision::ACTION_UNKNOWN,
                'no compatibility data — verify against the package\'s own documentation',
                $installed,
                $installedSource,
            );
        }

        if (! $this->isValidConstraint($currentConstraint)) {
            return new DependencyDecision(
                $package,
                $section,
                $currentConstraint,
                null,
                DependencyDecision::ACTION_UNKNOWN,
                sprintf('malformed Composer constraint "%s" — verify manually', $currentConstraint),
                $installed,
                $installedSource,
            );
        }

        if ($this->isCompatible($package, $minimum, $currentConstraint)) {
            return new DependencyDecision(
                $package,
                $section,
                $currentConstraint,
                null,
                DependencyDecision::ACTION_KEEP,
                sprintf('already compatible (%s admits %s)', $currentConstraint, $minimum),
                $installed,
                $installedSource,
            );
        }

        $proposed = $this->proposedConstraint(
            $package,
            $minimum,
            $currentConstraint,
            $constraintPolicy,
        );

        return new DependencyDecision(
            $package,
            $section,
            $currentConstraint,
            $proposed,
            DependencyDecision::ACTION_BUMP,
            $constraintPolicy === 'widen' && $package !== self::PLATFORM_PACKAGE
                ? sprintf('widened with %s for Laravel %d', $proposed, $targetMajor)
                : sprintf('requires %s for Laravel %d', $minimum, $targetMajor),
            $installed,
            $installedSource,
        );
    }

    private function proposedConstraint(
        string $package,
        string $minimum,
        string $currentConstraint,
        string $constraintPolicy,
    ): string {
        $targetConstraint = '^'.$minimum;

        if ($constraintPolicy !== 'widen' || $package === self::PLATFORM_PACKAGE) {
            return $targetConstraint;
        }

        return $this->widenConstraint($currentConstraint, $targetConstraint);
    }

    private function widenConstraint(string $currentConstraint, string $targetConstraint): string
    {
        $rawBranches = preg_split('/\s*\|\|?\s*/', trim($currentConstraint)) ?: [];
        $branches = [];

        foreach ($rawBranches as $rawBranch) {
            $branch = trim($rawBranch);

            if ($branch === '') {
                continue;
            }

            foreach ($branches as $existingBranch) {
                if ($this->constraintsEquivalent($existingBranch, $branch)) {
                    continue 2;
                }
            }

            $branches[] = $branch;
        }

        foreach ($branches as $branch) {
            if ($this->constraintsEquivalent($branch, $targetConstraint)) {
                return implode(' || ', $branches);
            }
        }

        $branches[] = $targetConstraint;

        return implode(' || ', $branches);
    }

    private function constraintsEquivalent(string $left, string $right): bool
    {
        $parser = new VersionParser;

        try {
            $leftIntervals = $parser->parseConstraints($left);
            $rightIntervals = $parser->parseConstraints($right);

            return Intervals::isSubsetOf($leftIntervals, $rightIntervals)
                && Intervals::isSubsetOf($rightIntervals, $leftIntervals);
        } catch (\UnexpectedValueException) {
            return preg_replace('/\s+/', ' ', trim($left)) === preg_replace('/\s+/', ' ', trim($right));
        }
    }

    private function isValidConstraint(string $constraint): bool
    {
        try {
            (new VersionParser)->parseConstraints($constraint);

            return true;
        } catch (\UnexpectedValueException) {
            return false;
        }
    }

    /**
     * Removals are only safe when no other locked package requires the package
     * and the application does not use it itself.
     *
     * @param  array<string, mixed>  $manifest
     * @param  array<string, array<string, mixed>>  $lockedPackages
     * @return list<DependencyDecision>
     */
    public function planRemovals(
        int $targetMajor,
        array $manifest,
        array $lockedPackages,
        ?string $projectDirectory = null,
    ): array {
        $decisions = [];
        $removals = $this->removalsFor($targetMajor);

        foreach ($removals as $package) {
            $section = $this->directSection($manifest, $package);

            if ($section === null) {
                continue;
            }

            $keepReason = $this->keepReason($package, $lockedPackages, $projectDirectory);

            if ($keepReason !== null) {
                $decisions[] = new DependencyDecision(
                    $package,
                    $section,
                    $this->currentConstraint($manifest, $package),
                    null,
                    DependencyDecision::ACTION_KEEP,
                    $keepReason,
                    $this->installedVersion($package, $lockedPackages),
                    $this->installedSource($package, $lockedPackages),
                );

                continue;
            }

            $decisions[] = new DependencyDecision(
                $package,
                $section,
                $this->currentConstraint($manifest, $package),
                null,
                DependencyDecision::ACTION_REMOVE,
                'no longer needed for Laravel '.$targetMajor.' and unused by other packages',
                $this->installedVersion($package, $lockedPackages),
                $this->installedSource($package, $lockedPackages),
            );
        }

        return $decisions;
    }

    /** @param  array<string, array<string, mixed>>  $lockedPackages */
    private function keepReason(string $package, array $lockedPackages, ?string $projectDirectory): ?string
    {
        $requiredBy = $this->lockedRequirers($package, $lockedPackages);

        if ($requiredBy !== []) {
            return 'kept — still required by '.implode(', ', $requiredBy);
        }

        $namespace = self::PACKAGE_NAMESPACES[$package] ?? null;

        if ($namespace === null || $projectDirectory === null) {
            return null;
        }

        $files = $this->usageFinder->filesUsing($projectDirectory, $namespace);

        return $files === [] ? null : 'kept — used by the application in '.implode(', ', $files);
    }

    private function isCompatible(string $package, string $minimum, string $currentConstraint): bool
    {
        $parser = new VersionParser;

        try {
            $parsed = $parser->parseConstraints($currentConstraint);
            // Both sides must go through VersionParser so that dev-precision
            // bounds are normalized consistently.
            $floor = $parser->parseConstraints('>='.$minimum);
        } catch (\UnexpectedValueException) {
            return false;
        }

        if ($package === self::PLATFORM_PACKAGE) {
            // Compatible only when nothing below the floor is admitted
            // (e.g. `^8.1` must be raised even though it admits 8.2).
            return Intervals::isSubsetOf($parsed, $floor);
        }

        // Compatible when at least one admitted version reaches the minimum;
        // constraints stricter than the matrix floor (e.g. `^11.31`) are kept.
        return Intervals::haveIntersections($parsed, $floor);
    }

    /**
     * @return list<string>
     */
    private function removalsFor(int $targetMajor): array
    {
        $data = CompatFileLoader::load($this->removalsJsonPath, 'removals');

        $forMajor = $data[(string) $targetMajor] ?? null;

        if (! is_array($forMajor)) {
            return [];
        }

        /** @var list<string> */
        return array_values(array_filter($forMajor, 'is_string'));
    }

    /**
     * @param  array<string, mixed>  $manifest
     */
    private function directSection(array $manifest, string $package): ?string
    {
        foreach (['require', 'require-dev'] as $section) {
            $constraints = $manifest[$section] ?? null;

            if (is_array($constraints) && array_key_exists($package, $constraints)) {
                return $section;
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $manifest
     */
    private function currentConstraint(array $manifest, string $package): ?string
    {
        foreach (['require', 'require-dev'] as $section) {
            $constraints = $manifest[$section] ?? null;

            if (is_array($constraints) && is_string($constraints[$package] ?? null)) {
                return $constraints[$package];
            }
        }

        return null;
    }

    /**
     * Lock or Composer installed metadata is the authoritative installed
     * version source available to the planner. A manifest constraint alone
     * cannot prove a package major, so unknown/unlocked versions deliberately
     * remain null.
     *
     * @param  array<string, array<string, mixed>>  $lockedPackages
     */
    private function installedVersion(string $package, array $lockedPackages): ?string
    {
        $version = $lockedPackages[$package]['version'] ?? null;

        return is_string($version) && trim($version) !== '' ? trim($version) : null;
    }

    /**
     * @param  array<string, array<string, mixed>>  $lockedPackages
     */
    private function installedSource(string $package, array $lockedPackages): ?string
    {
        $source = $lockedPackages[$package]['_source'] ?? null;

        return $source === 'lock' || $source === 'installed' ? $source : null;
    }

    /**
     * Locked packages (excluding the package itself) whose require section
     * mentions the given package.
     *
     * @param  array<string, array<string, mixed>>  $lockedPackages
     * @return list<string>
     */
    private function lockedRequirers(string $package, array $lockedPackages): array
    {
        $requirers = [];

        foreach ($lockedPackages as $name => $details) {
            if ($name === $package || ! is_array($details)) {
                continue;
            }

            $requires = $details['require'] ?? null;

            if (! is_array($requires)) {
                continue;
            }

            if (array_key_exists($package, $requires)) {
                $requirers[] = (string) $name;
            }
        }

        sort($requirers);

        return $requirers;
    }
}
