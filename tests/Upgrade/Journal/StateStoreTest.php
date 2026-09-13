<?php

declare(strict_types=1);

namespace MuhammadSadeeq\LaravelUpgradesRector\Tests\Upgrade\Journal;

use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Journal\StateConflictException;
use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Journal\StateStore;
use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Orchestrator\UpgradePlan;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class StateStoreTest extends TestCase
{
    private string $workingDirectory;

    protected function setUp(): void
    {
        $this->workingDirectory = sys_get_temp_dir().'/laravel-upgrade-state-'.bin2hex(random_bytes(5));
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->workingDirectory);
    }

    public function test_journal_resumes_first_incomplete_step_and_tracks_transition(): void
    {
        $plan = new UpgradePlan(10, 11);
        $store = new StateStore($this->workingDirectory);
        $started = $store->start($plan, 'run-1');

        self::assertSame('run-1', $started['runId']);
        self::assertSame('10->11', $started['currentTransition']);
        self::assertSame('preflight', $store->firstIncompleteStep($plan));

        $store->recordCompletedStep($plan, 'preflight');
        self::assertSame('dependencies', $store->firstIncompleteStep($plan));

        $store->recordFailedStep($plan, 'dependencies', 'solver failed');
        $failed = $store->load();
        self::assertIsArray($failed);
        self::assertSame('failed', $failed['status']);
        self::assertSame('dependencies', $failed['failedStep']);
        self::assertSame('dependencies', $store->firstIncompleteStep($plan));
    }

    public function test_active_journal_refuses_a_different_target(): void
    {
        $store = new StateStore($this->workingDirectory);
        $store->start(new UpgradePlan(10, 11), 'run-1');

        $this->expectException(StateConflictException::class);
        $store->start(new UpgradePlan(10, 12), 'run-2');
    }

    public function test_completed_journal_is_cleared_only_after_every_step_finishes(): void
    {
        $plan = new UpgradePlan(10, 11);
        $store = new StateStore($this->workingDirectory);
        $store->start($plan, 'run-1');
        $store->recordCompletedStep($plan, 'preflight');

        self::assertFileExists($store->path());
        self::assertSame('dependencies', $store->firstIncompleteStep($plan));

        foreach (['dependencies', 'install', 'skeleton', 'code', 'advisories', 'post', 'verify', 'commit'] as $step) {
            $result = $store->recordCompletedStep($plan, $step);
        }

        self::assertSame('completed', $result['status']);
        self::assertNull($store->load());
        self::assertFileDoesNotExist($store->path());
    }

    public function test_skipping_commit_advances_a_single_transition_after_verify(): void
    {
        $plan = new UpgradePlan(10, 11, false, null, 'commit');
        $store = new StateStore($this->workingDirectory);
        $store->start($plan, 'run-1');

        $steps = $plan->stepsForTransition(11);
        $result = $store->recordCompletedStep($plan, $steps[0]);

        foreach (array_slice($steps, 1) as $step) {
            $result = $store->recordCompletedStep($plan, $step);
        }

        self::assertSame('completed', $result['status']);
        self::assertNull($store->load());
    }

    public function test_skipping_commit_advances_each_multi_major_transition(): void
    {
        $plan = new UpgradePlan(10, 12, false, null, 'commit');
        $store = new StateStore($this->workingDirectory);
        $store->start($plan, 'run-1');

        $steps = $plan->stepsForTransition(11);
        $state = $store->recordCompletedStep($plan, $steps[0]);

        foreach (array_slice($steps, 1) as $step) {
            $state = $store->recordCompletedStep($plan, $step);
        }

        self::assertSame('11->12', $state['currentTransition']);
        self::assertSame(11, $state['currentMajor']);

        $steps = $plan->stepsForTransition(12);
        $state = $store->recordCompletedStep($plan, $steps[0]);

        foreach (array_slice($steps, 1) as $step) {
            $state = $store->recordCompletedStep($plan, $step);
        }

        self::assertSame('completed', $state['status']);
        self::assertNull($store->load());
    }

    public function test_from_step_only_changes_the_first_transition_resume_point(): void
    {
        $plan = new UpgradePlan(10, 12, false, 'code');
        $store = new StateStore($this->workingDirectory);
        $store->start($plan, 'run-1');

        self::assertSame('code', $store->firstIncompleteStep($plan));

        $steps = $plan->stepsForTransition(11);

        foreach ($steps as $step) {
            $store->recordCompletedStep($plan, $step);
        }

        self::assertSame('preflight', $store->firstIncompleteStep($plan));
        self::assertSame($plan->canonicalSteps(), $plan->stepsForTransition(12));
    }

    public function test_from_step_is_bound_to_the_original_first_transition(): void
    {
        $plan = new UpgradePlan(10, 12, false, 'code');
        $store = new StateStore($this->workingDirectory);
        $state = $store->start($plan, 'run-1');

        self::assertSame('10->11', $state['fromStepTransition'] ?? null);
        self::assertSame('10->11', $store->originalFirstTransition($state));

        foreach ($plan->stepsForTransition(11) as $step) {
            $state = $store->recordCompletedStep($plan, $step);
        }

        self::assertSame('11->12', $state['currentTransition'] ?? null);
        self::assertSame('10->11', $state['fromStepTransition'] ?? null);

        // A schema-v1 journal created before the explicit binding metadata
        // remains recoverable when its completed-step keys identify the first
        // transition.
        unset($state['fromStepTransition']);
        file_put_contents($store->path(), json_encode($state, JSON_THROW_ON_ERROR));
        $legacyState = $store->load();
        self::assertIsArray($legacyState);
        self::assertSame('10->11', $store->originalFirstTransition($legacyState));
    }

    public function test_active_journal_rejects_a_changed_step_selection(): void
    {
        $store = new StateStore($this->workingDirectory);
        $store->start(new UpgradePlan(10, 11, false, 'code', 'commit'), 'run-1');
        $before = file_get_contents($store->path());
        self::assertIsString($before);

        try {
            $store->start(new UpgradePlan(10, 11, false, 'code'), 'run-2', ['noTests' => true]);
            self::fail('A changed step selection must be rejected.');
        } catch (StateConflictException) {
            // The journal must remain exactly as it was before the rejected
            // attempt, including operational options.
        }

        self::assertSame($before, file_get_contents($store->path()));
    }

    public function test_record_completed_step_rejects_an_incompatible_selection_before_mutation(): void
    {
        $store = new StateStore($this->workingDirectory);
        $store->start(new UpgradePlan(10, 11, false, 'code', 'commit'), 'run-1');
        $before = file_get_contents($store->path());
        self::assertIsString($before);

        try {
            $store->recordCompletedStep(new UpgradePlan(10, 11, false, 'code'), 'preflight');
            self::fail('An incompatible step selection must be rejected.');
        } catch (StateConflictException) {
            // The journal must remain byte-for-byte unchanged.
        }

        self::assertSame($before, file_get_contents($store->path()));
    }

    public function test_record_skipped_step_rejects_an_incompatible_selection_before_mutation(): void
    {
        $store = new StateStore($this->workingDirectory);
        $store->start(new UpgradePlan(10, 11, false, 'code', 'commit'), 'run-1');
        $before = file_get_contents($store->path());
        self::assertIsString($before);

        try {
            $store->recordSkippedStep(new UpgradePlan(10, 11, false, 'code'), 'preflight');
            self::fail('An incompatible step selection must be rejected.');
        } catch (StateConflictException) {
            // The journal must remain byte-for-byte unchanged.
        }

        self::assertSame($before, file_get_contents($store->path()));
    }

    public function test_record_failed_step_rejects_an_incompatible_selection_before_mutation(): void
    {
        $store = new StateStore($this->workingDirectory);
        $store->start(new UpgradePlan(10, 11, false, 'code', 'commit'), 'run-1');
        $before = file_get_contents($store->path());
        self::assertIsString($before);

        try {
            $store->recordFailedStep(new UpgradePlan(10, 11, false, 'code'), 'preflight', 'unexpected failure');
            self::fail('An incompatible step selection must be rejected.');
        } catch (StateConflictException) {
            // The journal must remain byte-for-byte unchanged.
        }

        self::assertSame($before, file_get_contents($store->path()));
    }

    public function test_empty_skip_step_string_matches_upgrade_plan_normalization(): void
    {
        $store = new StateStore($this->workingDirectory);
        $state = $store->start(new UpgradePlan(10, 11), 'run-1', ['skipSteps' => '']);

        $options = $state['options'] ?? null;
        self::assertIsArray($options);
        self::assertSame([], $options['skipSteps'] ?? null);
    }

    public function test_reordered_equivalent_skip_steps_are_compatible(): void
    {
        $store = new StateStore($this->workingDirectory);
        $store->start(new UpgradePlan(10, 11, false, null, 'commit,post'), 'run-1');

        $state = $store->start(
            new UpgradePlan(10, 11, false, null, 'post,commit'),
            'run-2',
            ['skipSteps' => ['post', 'commit']],
        );

        self::assertSame('running', $state['status']);
    }

    public function test_corrupt_state_is_not_accepted(): void
    {
        mkdir(dirname((new StateStore($this->workingDirectory))->path()), 0777, true);
        file_put_contents((new StateStore($this->workingDirectory))->path(), '{not-json');

        self::assertNull((new StateStore($this->workingDirectory))->load());

        $this->expectException(RuntimeException::class);
        (new StateStore($this->workingDirectory))->start(new UpgradePlan(10, 11));
    }

    public function test_legacy_failed_state_without_failed_step_files_remains_resumable(): void
    {
        $plan = new UpgradePlan(10, 11);
        $store = new StateStore($this->workingDirectory);
        $state = $store->start($plan, 'run-1');
        $state['status'] = StateStore::STATUS_FAILED;
        $state['failedStep'] = 'dependencies';
        $state['failureMessage'] = 'solver failed';
        unset($state['failedStepChangedFiles']);
        file_put_contents($store->path(), json_encode($state, JSON_THROW_ON_ERROR));

        self::assertIsArray($store->load());
        $resumed = $store->recordFailedStep($plan, 'dependencies', 'solver failed again', ['composer.json']);
        self::assertSame(['composer.json'], $resumed['failedStepChangedFiles'] ?? null);
    }

    public function test_malformed_failed_step_files_make_the_journal_unusable(): void
    {
        $plan = new UpgradePlan(10, 11);
        $store = new StateStore($this->workingDirectory);
        $state = $store->start($plan, 'run-1');
        $state['failedStepChangedFiles'] = ['composer.json' => true];
        file_put_contents($store->path(), json_encode($state, JSON_THROW_ON_ERROR));

        self::assertNull($store->load());
        $this->expectException(RuntimeException::class);
        $store->start($plan);
    }

    public function test_state_is_valid_json_with_no_leftover_atomic_temporary_file(): void
    {
        $store = new StateStore($this->workingDirectory);
        $store->start(new UpgradePlan(10, 11), 'run-1');

        $json = file_get_contents($store->path());
        self::assertIsString($json);
        self::assertIsArray(json_decode($json, true));
        self::assertSame([], glob($store->directory().'/state-*') ?: []);
    }

    public function test_plan_mode_never_creates_a_state_directory_or_file(): void
    {
        $store = new StateStore($this->workingDirectory, true);
        $plan = new UpgradePlan(10, 11, true);

        $store->start($plan, 'plan-run');
        $store->recordCompletedStep($plan, 'preflight');
        $store->recordFailedStep($plan, 'dependencies', 'preview');

        self::assertDirectoryDoesNotExist($store->directory());
        self::assertFileDoesNotExist($store->path());
    }

    public function test_plan_mode_ignores_existing_apply_state_even_when_active_or_corrupt(): void
    {
        $applyStore = new StateStore($this->workingDirectory);
        $applyStore->start(new UpgradePlan(10, 12), 'apply-run');
        $planStore = new StateStore($this->workingDirectory, true);
        $plan = new UpgradePlan(10, 11, true);

        self::assertSame('running', $planStore->start($plan, 'plan-run')['status']);
        self::assertSame('running', $planStore->load()['status'] ?? null);
        self::assertSame('10->11', $applyStore->load()['currentTransition'] ?? null);

        file_put_contents($applyStore->path(), '{corrupt');
        $isolated = new StateStore($this->workingDirectory, true);
        self::assertSame('running', $isolated->start($plan, 'second-plan')['status']);
        self::assertSame('{corrupt', file_get_contents($applyStore->path()));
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
