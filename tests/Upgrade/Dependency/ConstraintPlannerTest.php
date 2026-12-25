<?php

declare(strict_types=1);

namespace MuhammadSadeeq\LaravelUpgradesRector\Tests\Upgrade\Dependency;

use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Dependency\CompatibilityMatrix;
use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Dependency\ConstraintPlanner;
use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Dependency\DependencyDecision;
use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Dependency\IlluminateCompatibilityMap;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ConstraintPlannerTest extends TestCase
{
    private ConstraintPlanner $planner;

    protected function setUp(): void
    {
        $packageJsonPath = dirname(__DIR__, 3).'/resources/compat/packages.json';
        $removalsJsonPath = dirname(__DIR__, 3).'/resources/compat/removals.json';

        $this->planner = new ConstraintPlanner(
            new CompatibilityMatrix($packageJsonPath),
            $removalsJsonPath
        );
    }

    public function test_framework_below_target_is_bumped(): void
    {
        $decision = $this->decisionFor('laravel/framework', '^10.10', 11);

        self::assertSame(DependencyDecision::ACTION_BUMP, $decision->action);
        self::assertSame('^11.0.0', $decision->proposed);
    }

    public function test_framework_already_on_target_is_kept(): void
    {
        $decision = $this->decisionFor('laravel/framework', '^11.31', 11);

        self::assertSame(DependencyDecision::ACTION_KEEP, $decision->action);
        self::assertStringContainsString('already compatible', $decision->reason);
    }

    public function test_constraint_admitting_target_minimum_is_not_flattened(): void
    {
        // The old regex-based updater destroyed constraints like "^10.0 || ^11.0";
        // the semver planner keeps any constraint admitting versions for the target.
        $decision = $this->decisionFor('livewire/livewire', '^3.0.1', 11);

        self::assertSame(DependencyDecision::ACTION_KEEP, $decision->action);
    }

    public function test_constraint_stricter_than_the_matrix_minimum_is_never_lowered(): void
    {
        $decision = $this->decisionFor('laravel/framework', '^11.31', 11);

        self::assertSame(DependencyDecision::ACTION_KEEP, $decision->action);
    }

    public function test_constraint_below_target_is_bumped_even_when_disjunct(): void
    {
        $decision = $this->decisionFor('laravel/framework', '^10.0 || ^10.2', 11);

        self::assertSame(DependencyDecision::ACTION_BUMP, $decision->action);
        self::assertSame('^11.0.0', $decision->proposed);
    }

    public function test_php_floor_below_target_is_bumped_even_though_it_admits_the_floor(): void
    {
        // ^8.1 admits 8.2.0 but also allows running on 8.1, where Laravel 11 breaks.
        $decision = $this->decisionFor('php', '^8.1', 11);

        self::assertSame(DependencyDecision::ACTION_BUMP, $decision->action);
        self::assertSame('^8.2.0', $decision->proposed);
    }

    public function test_php_floor_at_or_above_target_is_kept(): void
    {
        self::assertSame(DependencyDecision::ACTION_KEEP, $this->decisionFor('php', '^8.2', 11)->action);
        self::assertSame(DependencyDecision::ACTION_KEEP, $this->decisionFor('php', '>=8.3', 13)->action);
    }

    public function test_unknown_package_is_flagged_instead_of_guessed(): void
    {
        $decision = $this->decisionFor('acme/unheard-of-package', '^1.0', 11);

        self::assertSame(DependencyDecision::ACTION_UNKNOWN, $decision->action);
        self::assertNull($decision->proposed);
    }

    public function test_spatie_shaped_library_manifest_plans_first_party_illuminate_components(): void
    {
        $manifest = [
            'require' => [
                'illuminate/auth' => '^12.0',
                'illuminate/container' => '^12.0',
                'illuminate/contracts' => '^12.0',
                'illuminate/database' => '^12.0',
            ],
        ];

        self::assertSame('widen', $this->planner->effectiveConstraintPolicy($manifest));
        $decisions = $this->byName($this->planner->planAll(13, $manifest, []));

        foreach (['illuminate/auth', 'illuminate/container', 'illuminate/contracts', 'illuminate/database'] as $package) {
            self::assertArrayHasKey($package, $decisions);
            self::assertSame(DependencyDecision::ACTION_BUMP, $decisions[$package]->action);
            self::assertSame('^12.0 || ^13.0', $decisions[$package]->proposed);
        }
    }

    public function test_library_auto_widen_is_idempotent_after_the_proposed_diff_is_applied(): void
    {
        $manifest = [
            'type' => 'library',
            'require' => ['illuminate/support' => '^12.0'],
        ];
        $first = $this->byName($this->planner->planAll(13, $manifest, []))['illuminate/support'];

        self::assertSame('widen', $this->planner->effectiveConstraintPolicy($manifest));
        self::assertSame('^12.0 || ^13.0', $first->proposed);

        $manifest['require']['illuminate/support'] = $first->proposed;
        $second = $this->byName($this->planner->planAll(13, $manifest, []))['illuminate/support'];

        self::assertSame(DependencyDecision::ACTION_KEEP, $second->action);
        self::assertNull($second->proposed);
    }

    public function test_explicit_replace_overrides_library_auto_widen(): void
    {
        $manifest = [
            'type' => 'library',
            'require' => ['illuminate/database' => '^12.0'],
        ];

        $decision = $this->byName($this->planner->planAll(13, $manifest, [], 'replace'))['illuminate/database'];

        self::assertSame(DependencyDecision::ACTION_BUMP, $decision->action);
        self::assertSame('^13.0', $decision->proposed);
        self::assertSame('replace', $this->planner->effectiveConstraintPolicy($manifest, 'replace'));
    }

    public function test_explicit_project_manifest_keeps_replace_as_the_default(): void
    {
        $manifest = [
            'type' => 'project',
            'require' => ['illuminate/contracts' => '^12.0'],
        ];

        $decision = $this->byName($this->planner->planAll(13, $manifest, []))['illuminate/contracts'];

        self::assertSame('replace', $this->planner->effectiveConstraintPolicy($manifest));
        self::assertSame(DependencyDecision::ACTION_BUMP, $decision->action);
        self::assertSame('^13.0', $decision->proposed);
    }

    public function test_explicit_widen_applies_to_an_application_manifest(): void
    {
        $manifest = [
            'type' => 'project',
            'require' => ['illuminate/contracts' => '^12.0'],
        ];

        $decision = $this->byName($this->planner->planAll(13, $manifest, [], 'widen'))['illuminate/contracts'];

        self::assertSame(DependencyDecision::ACTION_BUMP, $decision->action);
        self::assertSame('^12.0 || ^13.0', $decision->proposed);
    }

    public function test_widen_normalizes_single_pipe_and_deduplicates_existing_branches(): void
    {
        $manifest = [
            'type' => 'library',
            'require' => ['illuminate/contracts' => '^12.0|^12.0'],
        ];

        $decision = $this->byName($this->planner->planAll(13, $manifest, []))['illuminate/contracts'];

        self::assertSame('^12.0 || ^13.0', $decision->proposed);
    }

    public function test_malformed_library_constraint_is_flagged_instead_of_widened(): void
    {
        $decision = $this->byName($this->planner->planAll(13, [
            'type' => 'library',
            'require' => ['illuminate/contracts' => 'not-a-constraint'],
        ], []))['illuminate/contracts'];

        self::assertSame(DependencyDecision::ACTION_UNKNOWN, $decision->action);
        self::assertNull($decision->proposed);
        self::assertStringContainsString('malformed Composer constraint', $decision->reason);
    }

    public function test_malformed_constraint_is_also_flagged_under_explicit_replace(): void
    {
        $decision = $this->byName($this->planner->planAll(13, [
            'type' => 'project',
            'require' => ['illuminate/contracts' => 'not-a-constraint'],
        ], [], 'replace'))['illuminate/contracts'];

        self::assertSame(DependencyDecision::ACTION_UNKNOWN, $decision->action);
        self::assertNull($decision->proposed);
    }

    #[DataProvider('illuminateMajorProvider')]
    public function test_illuminate_map_matches_every_framework_replace_component(int $major): void
    {
        $lockPath = dirname(__DIR__, 3).sprintf('/tests/env/laravel-%d/composer.lock', $major);
        self::assertFileExists($lockPath);
        $lock = self::decodeObjectFile($lockPath);

        $packages = $lock['packages'] ?? null;

        if (! is_array($packages)) {
            self::fail('The Laravel lock fixture must contain a packages array.');
        }

        $framework = null;

        foreach ($packages as $package) {
            if (is_array($package) && ($package['name'] ?? null) === 'laravel/framework') {
                $framework = $package;

                break;
            }
        }

        self::assertIsArray($framework);
        self::assertIsArray($framework['replace'] ?? null);
        $replace = $framework['replace'];
        $expected = array_values(array_filter(
            array_keys($replace),
            static fn (mixed $package): bool => is_string($package) && str_starts_with($package, 'illuminate/'),
        ));

        self::assertSame($expected, IlluminateCompatibilityMap::packagesForMajor($major));
    }

    /** @return iterable<string, array{int}> */
    public static function illuminateMajorProvider(): iterable
    {
        yield 'Laravel 11' => [11];
        yield 'Laravel 12' => [12];
        yield 'Laravel 13' => [13];
    }

    /** @return array<string, mixed> */
    private static function decodeObjectFile(string $path): array
    {
        $decoded = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);

        if (! is_array($decoded)) {
            throw new \RuntimeException('The Laravel lock fixture must decode to an object.');
        }

        $object = [];

        foreach ($decoded as $key => $value) {
            if (! is_string($key)) {
                throw new \RuntimeException('The Laravel lock fixture must use string keys.');
            }

            $object[$key] = $value;
        }

        return $object;
    }

    public function test_illuminate_map_matches_real_framework_replace_components(): void
    {
        $manifest = [
            'type' => 'project',
            'require' => [
                'illuminate/image' => '^12.0',
                'illuminate/json-schema' => '^12.0',
                'illuminate/macroable' => '^12.0',
                'illuminate/reflection' => '^12.0',
                'illuminate/foundation' => '^12.0',
            ],
        ];
        $decisions = $this->byName($this->planner->planAll(13, $manifest, []));

        foreach (['illuminate/image', 'illuminate/json-schema', 'illuminate/macroable', 'illuminate/reflection'] as $package) {
            self::assertSame(DependencyDecision::ACTION_BUMP, $decisions[$package]->action);
            self::assertSame('^13.0', $decisions[$package]->proposed);
        }

        self::assertSame(DependencyDecision::ACTION_UNKNOWN, $decisions['illuminate/foundation']->action);
    }

    public function test_decision_records_the_authoritative_locked_version_for_guide_analysis(): void
    {
        $decision = $this->byName($this->planner->planAll(
            11,
            ['type' => 'project', 'require' => ['livewire/livewire' => '^2.0']],
            ['livewire/livewire' => ['name' => 'livewire/livewire', 'version' => 'v2.12.0']],
        ))['livewire/livewire'];

        self::assertSame(DependencyDecision::ACTION_BUMP, $decision->action);
        self::assertSame('v2.12.0', $decision->installed);
        self::assertSame('^3.0.0', $decision->proposed);
        self::assertSame('v2.12.0', $decision->toArray()['installed']);
    }

    public function test_decision_records_whether_version_came_from_lock_or_installed_metadata(): void
    {
        $lockDecision = $this->byName($this->planner->planAll(
            11,
            ['type' => 'project', 'require' => ['livewire/livewire' => '^2.0']],
            ['livewire/livewire' => ['name' => 'livewire/livewire', 'version' => 'v2.12.0', '_source' => 'lock']],
        ))['livewire/livewire'];
        $installedDecision = $this->byName($this->planner->planAll(
            11,
            ['type' => 'project', 'require' => ['livewire/livewire' => '^2.0']],
            ['livewire/livewire' => ['name' => 'livewire/livewire', 'version' => 'v2.12.0', '_source' => 'installed']],
        ))['livewire/livewire'];

        self::assertSame('lock', $lockDecision->installedSource);
        self::assertSame('installed', $installedDecision->installedSource);
        self::assertSame('installed', $installedDecision->toArray()['installedSource']);
    }

    public function test_require_dev_package_is_bumped_in_section(): void
    {
        $manifest = [
            'type' => 'project',
            'require' => ['laravel/framework' => '^10.10'],
            'require-dev' => ['pestphp/pest' => '^1.22'],
        ];

        $byName = $this->byName($this->planner->planAll(12, $manifest, []));
        $pest = $byName['pestphp/pest'];

        self::assertSame(DependencyDecision::ACTION_BUMP, $pest->action);
        self::assertSame('require-dev', $pest->section);
        self::assertSame('^3.0.0', $pest->proposed);
    }

    public function test_removal_only_when_no_locked_package_requires_it(): void
    {
        $manifest = ['require' => ['doctrine/dbal' => '^3.6']];
        $lockedWithoutDependent = [
            'doctrine/orm' => ['name' => 'doctrine/orm', 'version' => '2.15.0'],
        ];
        $lockedWithDependent = [
            'acme/legacy' => [
                'name' => 'acme/legacy',
                'version' => '1.0.0',
                'require' => ['doctrine/dbal' => '^3.0'],
            ],
        ];

        $free = $this->byName($this->planner->planAll(11, $manifest, $lockedWithoutDependent));
        $used = $this->byName($this->planner->planAll(11, $manifest, $lockedWithDependent));

        self::assertSame(DependencyDecision::ACTION_REMOVE, $free['doctrine/dbal']->action);
        self::assertSame(DependencyDecision::ACTION_KEEP, $used['doctrine/dbal']->action);
        self::assertStringContainsString('acme/legacy', $used['doctrine/dbal']->reason);
    }

    public function test_removal_skips_transitive_dependencies(): void
    {
        $manifest = ['require' => ['laravel/framework' => '^10.10']];

        foreach ($this->planner->planAll(11, $manifest, []) as $decision) {
            self::assertNotSame(DependencyDecision::ACTION_REMOVE, $decision->action);
        }
    }

    /**
     * @param  list<DependencyDecision>  $decisions
     * @return array<string, DependencyDecision>
     */
    private function byName(array $decisions): array
    {
        $map = [];

        foreach ($decisions as $decision) {
            $map[$decision->package] = $decision;
        }

        return $map;
    }

    private function decisionFor(string $package, string $constraint, int $targetMajor): DependencyDecision
    {
        $manifest = ['type' => 'project', 'require' => [$package => $constraint]];

        foreach ($this->planner->planAll($targetMajor, $manifest, []) as $decision) {
            if ($decision->package === $package) {
                return $decision;
            }
        }

        self::fail(sprintf('No decision was produced for "%s".', $package));
    }
}
