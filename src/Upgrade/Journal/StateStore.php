<?php

declare(strict_types=1);

namespace MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Journal;

use JsonException;
use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Orchestrator\UpgradePlan;
use RuntimeException;

/**
 * Atomic journal for resumable upgrades.
 *
 * Plan-mode stores are intentionally memory-only: no directory creation,
 * temporary files, or state-file writes occur when $planMode is true.
 */
final class StateStore
{
    private const SCHEMA_VERSION = 1;

    public const STATUS_RUNNING = 'running';

    public const STATUS_FAILED = 'failed';

    public const STATUS_COMPLETED = 'completed';

    /** @var array<string, mixed>|null */
    private ?array $memoryState = null;

    public function __construct(
        private readonly string $workingDirectory,
        private readonly bool $planMode = false,
    ) {
        if ($workingDirectory === '') {
            throw new RuntimeException('An upgrade state working directory is required.');
        }
    }

    public function path(): string
    {
        return rtrim($this->workingDirectory, '/\\').'/.laravel-upgrade/state.json';
    }

    public function directory(): string
    {
        return dirname($this->path());
    }

    public function workingDirectory(): string
    {
        return $this->workingDirectory;
    }

    public function isPlanMode(): bool
    {
        return $this->planMode;
    }

    /**
     * Create or resume a journal for a plan.
     *
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    public function start(UpgradePlan $plan, ?string $runId = null, array $options = []): array
    {
        $this->assertOptionSelectionMatchesPlan($plan, $options);
        $existing = $this->load();

        if (! $this->planMode && is_file($this->path()) && $existing === null) {
            throw new RuntimeException('The upgrade state file is corrupt or has an unsupported schema.');
        }

        if ($existing !== null) {
            $existingTarget = $existing['target'] ?? null;
            $existingStatus = $existing['status'] ?? null;

            if (! is_int($existingTarget) || ! is_string($existingStatus)) {
                throw new RuntimeException('The upgrade state file is corrupt or has an unsupported schema.');
            }

            if ($existingStatus !== self::STATUS_COMPLETED && $existingTarget !== $plan->targetMajor) {
                throw new StateConflictException(sprintf(
                    'An active Laravel %d upgrade already exists; refusing to start Laravel %d.',
                    $existingTarget,
                    $plan->targetMajor,
                ));
            }

            if ($existingStatus !== self::STATUS_COMPLETED && $existingTarget === $plan->targetMajor) {
                $this->assertStrictModeCompatible($options, $existing);
                $this->assertPlanSelectionCompatible($plan, $existing);

                if ($options !== []) {
                    $existing['options'] = array_replace(
                        is_array($existing['options'] ?? null) ? $existing['options'] : [],
                        $this->operationalOptions($options),
                    );
                    $this->touch($existing);
                    $this->persist($existing);
                }

                return $existing;
            }
        }

        $now = $this->now();
        $transitions = $plan->transitions();
        $state = [
            'schemaVersion' => self::SCHEMA_VERSION,
            'runId' => $runId ?? $this->newRunId(),
            'target' => $plan->targetMajor,
            'currentMajor' => $plan->currentMajor,
            'currentTransition' => $transitions === []
                ? null
                : UpgradePlan::transitionLabel($plan->currentMajor, $transitions[0]),
            'fromStepTransition' => $plan->fromStep !== null && $transitions !== []
                ? UpgradePlan::transitionLabel($plan->currentMajor, $transitions[0])
                : null,
            'completedSteps' => [],
            'changedFiles' => [],
            'findingsCount' => 0,
            'options' => $this->initialOptions($plan, $options),
            'status' => $plan->isNoOp() ? self::STATUS_COMPLETED : self::STATUS_RUNNING,
            'startedAt' => $now,
            'updatedAt' => $now,
            'timestamps' => [
                'startedAt' => $now,
                'updatedAt' => $now,
            ],
        ];

        if (! $plan->isNoOp()) {
            $this->persist($state);
        } elseif ($this->planMode) {
            $this->memoryState = $state;
        }

        return $state;
    }

    /**
     * Update only safe, operational options on an active journal. This is
     * used by continue to persist explicit overrides without accepting
     * arbitrary input (or secrets) into state.json.
     *
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    public function updateOptions(UpgradePlan $plan, array $options): array
    {
        $this->assertOptionSelectionMatchesPlan($plan, $options);
        $state = $this->requireState($plan);
        $this->assertStrictModeCompatible($options, $state);
        $this->assertPlanSelectionCompatible($plan, $state);
        $state['options'] = array_replace(
            is_array($state['options'] ?? null) ? $state['options'] : [],
            $this->operationalOptions($options),
        );
        $this->touch($state);
        $this->persist($state);

        return $state;
    }

    /**
     * Remove exactly this store's state file. The command exposes this only
     * behind an explicit --reset option.
     */
    public function reset(): void
    {
        if ($this->planMode || ! is_file($this->path())) {
            return;
        }

        if (! unlink($this->path())) {
            throw new RuntimeException('Unable to reset the upgrade journal.');
        }
    }

    /**
     * Whitelist values that are useful for resuming an upgrade. In
     * particular, arbitrary option names are not persisted because callers
     * may accidentally pass credentials or process environment data.
     *
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    public static function sanitizeOptions(array $options): array
    {
        $allowed = [
            'allowDirty', 'annotate', 'clearCache', 'composerBinary',
            'constraintPolicy', 'forceConfig', 'fromStep', 'git', 'noGit',
            'noInstall', 'noInteraction', 'noPint', 'noTests', 'pint',
            'phpstanBinary', 'phpstanPaths', 'rectorBinary', 'skipSteps',
            'solverDryRun', 'structure', 'slimConfig', 'workingDirectory', 'library',
            'verifyPhpstan', 'strict', 'reviewAcknowledgements',
        ];
        $safe = [];

        foreach ($allowed as $key) {
            if (! array_key_exists($key, $options)) {
                continue;
            }

            $value = $options[$key];

            if (is_bool($value) || is_int($value) || is_float($value) || is_string($value)) {
                $safe[$key] = $value;

                continue;
            }

            if (is_array($value) && self::isSafeOptionList($value)) {
                $safe[$key] = array_values($value);
            }
        }

        return $safe;
    }

    /**
     * @param  array<string, mixed>  $stored
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    public static function mergeOptions(array $stored, array $overrides): array
    {
        return array_replace(self::sanitizeOptions($stored), self::sanitizeOptions($overrides));
    }

    /** @return array<string, mixed> */
    public static function optionsFromState(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }

        $options = [];

        foreach ($value as $key => $option) {
            if (is_string($key)) {
                $options[$key] = $option;
            }
        }

        return self::sanitizeOptions($options);
    }

    /**
     * Return the transition to which an original --from-step was bound.
     *
     * Journals written before this metadata existed can still be resumed when
     * their completed-step keys identify an earlier transition. An ambiguous
     * journal deliberately returns null so callers can resume the full active
     * transition instead of silently skipping required work.
     *
     * @param  array<string, mixed>  $state
     */
    public function originalFirstTransition(array $state): ?string
    {
        $recorded = $state['fromStepTransition'] ?? null;

        if (is_string($recorded) && preg_match('/^(\d+)->(\d+)$/', $recorded, $matches) === 1
            && (int) $matches[2] === (int) $matches[1] + 1) {
            return $recorded;
        }

        $completed = $state['completedSteps'] ?? null;

        if (! is_array($completed)) {
            return null;
        }

        $firstTransition = null;
        $firstFromMajor = null;
        $activeFromMajor = null;

        $active = $state['currentTransition'] ?? null;

        if (is_string($active)
            && preg_match('/^(\d+)->(\d+)$/', $active, $activeMatches) === 1) {
            $activeFromMajor = (int) $activeMatches[1];
        }

        foreach (array_keys($completed) as $transition) {
            if (! is_string($transition)
                || preg_match('/^(\d+)->(\d+)$/', $transition, $matches) !== 1
                || (int) $matches[2] !== (int) $matches[1] + 1) {
                continue;
            }

            $fromMajor = (int) $matches[1];

            if ($firstFromMajor === null || $fromMajor < $firstFromMajor) {
                $firstFromMajor = $fromMajor;
                $firstTransition = $transition;
            }
        }

        // A legacy journal with only the active transition recorded does not
        // prove that this was the original first transition. Treat it as
        // ambiguous and resume the complete active sequence.
        if ($firstFromMajor !== null && $activeFromMajor !== null && $firstFromMajor >= $activeFromMajor) {
            return null;
        }

        return $firstTransition;
    }

    /** @param array<mixed> $values */
    private static function isSafeOptionList(array $values): bool
    {
        foreach ($values as $key => $value) {
            if (! is_int($key)
                || (! is_string($value) && ! is_int($value) && ! is_bool($value) && ! (is_array($value) && self::isSafeOptionList($value)))) {
                return false;
            }
        }

        return true;
    }

    /**
     * Load and validate a journal. Missing and malformed journals both return
     * null so callers can present a safe "no resume state" result.
     *
     * @return array<string, mixed>|null
     */
    public function load(): ?array
    {
        // A preview is deliberately an in-memory journal. Never inspect an
        // apply journal in the same project: it could otherwise cause a plan
        // to resume/conflict based on unrelated on-disk state.
        if ($this->planMode) {
            return $this->memoryState;
        }

        if (! is_file($this->path())) {
            return null;
        }

        $json = file_get_contents($this->path());

        if (! is_string($json) || trim($json) === '') {
            return null;
        }

        try {
            $state = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

        if (! is_array($state)) {
            return null;
        }

        $stringKeyState = [];

        foreach ($state as $key => $value) {
            if (! is_string($key)) {
                return null;
            }

            $stringKeyState[$key] = $value;
        }

        return $this->isValidState($stringKeyState) ? $stringKeyState : null;
    }

    /**
     * Record a successful canonical step in the current transition.
     *
     * @param  list<string>  $changedFiles
     * @return array<string, mixed>
     */
    public function recordCompletedStep(
        UpgradePlan $plan,
        string $step,
        array $changedFiles = [],
        int $findingsCount = 0,
    ): array {
        return $this->recordStep($plan, $step, 'completed', '', $changedFiles, $findingsCount);
    }

    /**
     * Record a deliberately skipped step so resume state remains deterministic.
     *
     * @return array<string, mixed>
     */
    public function recordSkippedStep(UpgradePlan $plan, string $step, string $message = 'Skipped by plan'): array
    {
        return $this->recordStep($plan, $step, 'skipped', $message);
    }

    /**
     * @param  list<string>  $changedFiles
     * @return array<string, mixed>
     */
    private function recordStep(
        UpgradePlan $plan,
        string $step,
        string $stepStatus,
        string $stepMessage,
        array $changedFiles = [],
        int $findingsCount = 0,
    ): array {
        if ($findingsCount < 0) {
            throw new RuntimeException('A step finding count cannot be negative.');
        }

        foreach ($changedFiles as $changedFile) {
            if (! is_string($changedFile)) {
                throw new RuntimeException('A changed file path must be a string.');
            }
        }

        $state = $this->requireState($plan);
        $this->assertCanonicalStep($plan, $step);

        $transition = $this->currentTransition($state);
        $completedSteps = $this->completedSteps($state);
        $completedSteps[$transition] ??= [];
        $completedSteps[$transition][$step] = [
            'status' => $stepStatus,
            'message' => $stepMessage,
            'completedAt' => $this->now(),
            'changedFiles' => array_values($changedFiles),
            'findingsCount' => $findingsCount,
        ];
        $state['completedSteps'] = $completedSteps;
        $state['changedFiles'] = array_values(array_unique(array_merge(
            $this->changedFiles($state),
            $changedFiles,
        )));
        $state['findingsCount'] = $this->findingsCount($state) + $findingsCount;
        $state['status'] = self::STATUS_RUNNING;
        unset($state['failedStep'], $state['failedStepChangedFiles'], $state['failureMessage']);
        $this->touch($state);

        [, $transitionTarget] = $this->parseTransition($transition);
        $selectedSteps = $plan->stepsForTransition($transitionTarget);
        $allSelectedStepsComplete = true;

        foreach ($selectedSteps as $selectedStep) {
            if (! array_key_exists($selectedStep, $completedSteps[$transition])) {
                $allSelectedStepsComplete = false;
                break;
            }
        }

        if ($allSelectedStepsComplete) {
            $state['currentMajor'] = $transitionTarget;
            $nextTransition = $this->nextTransition($plan, $transitionTarget);

            if ($nextTransition === null) {
                $state['currentTransition'] = null;
                $state['status'] = self::STATUS_COMPLETED;
            } else {
                $state['currentTransition'] = $nextTransition;
            }
        }

        $this->persist($state);

        if ($state['status'] === self::STATUS_COMPLETED) {
            $this->clearCompleted();
        }

        return $state;
    }

    /**
     * Record a failed step while leaving the journal available for continue.
     *
     * Failed-step files are kept separately from the aggregate changed-file
     * list so a resumed attempt can retain this step's proposal without
     * attributing earlier-step files to its report entry.
     *
     * @param  list<string>  $changedFiles
     * @return array<string, mixed>
     */
    public function recordFailedStep(
        UpgradePlan $plan,
        string $step,
        string $message = '',
        array $changedFiles = [],
    ): array {
        $state = $this->requireState($plan);
        $this->assertCanonicalStep($plan, $step);

        foreach ($changedFiles as $changedFile) {
            if (! is_string($changedFile)) {
                throw new RuntimeException('A changed file path must be a string.');
            }
        }

        $previousStepFiles = $state['failedStep'] ?? null;
        $previousStepFiles = $previousStepFiles === $step
            ? $this->failedStepChangedFiles($state)
            : [];
        $failedStepFiles = array_values(array_unique(array_merge($previousStepFiles, $changedFiles)));
        $state['status'] = self::STATUS_FAILED;
        $state['failedStep'] = $step;
        $state['failedStepChangedFiles'] = $failedStepFiles;
        $state['failureMessage'] = $message;
        $state['changedFiles'] = array_values(array_unique(array_merge(
            $this->changedFiles($state),
            $changedFiles,
        )));
        $this->touch($state);
        $this->persist($state);

        return $state;
    }

    /**
     * Return the first selected step not recorded for the active transition.
     */
    public function firstIncompleteStep(UpgradePlan $plan): ?string
    {
        if ($plan->isNoOp()) {
            return null;
        }

        $state = $this->load();

        if ($state === null) {
            return $plan->steps()[0] ?? null;
        }

        if ($state['status'] === self::STATUS_COMPLETED) {
            return null;
        }

        $transition = $this->currentTransition($state);
        [, $transitionTarget] = $this->parseTransition($transition);
        $completedSteps = $this->completedSteps($state);
        $completed = $completedSteps[$transition] ?? [];

        foreach ($plan->stepsForTransition($transitionTarget) as $step) {
            if (! array_key_exists($step, $completed)) {
                return $step;
            }
        }

        // A malformed or stale journal should never make the runner skip all
        // work; the first canonical step is the safe fallback.
        return $plan->steps()[0] ?? null;
    }

    /**
     * Remove a journal only when its latest state is actually completed.
     */
    public function clearCompleted(): void
    {
        if ($this->planMode) {
            return;
        }

        $state = $this->load();

        if ($state === null) {
            return;
        }

        if ($state['status'] !== self::STATUS_COMPLETED) {
            throw new RuntimeException('An incomplete upgrade journal cannot be cleared.');
        }

        if (is_file($this->path()) && ! unlink($this->path())) {
            throw new RuntimeException('Unable to clear the completed upgrade journal.');
        }
    }

    /**
     * @param  array<string, mixed>  $state
     */
    private function persist(array $state): void
    {
        if ($this->planMode) {
            $this->memoryState = $state;

            return;
        }

        if (! is_dir($this->directory()) && ! mkdir($this->directory(), 0777, true) && ! is_dir($this->directory())) {
            throw new RuntimeException('Unable to create the upgrade journal directory.');
        }

        try {
            $json = json_encode($state, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR)."\n";
        } catch (JsonException $exception) {
            throw new RuntimeException('Unable to encode the upgrade journal.', 0, $exception);
        }

        $temporaryPath = tempnam($this->directory(), 'state-');

        if ($temporaryPath === false) {
            throw new RuntimeException('Unable to create an atomic upgrade journal temporary file.');
        }

        try {
            $bytes = file_put_contents($temporaryPath, $json, LOCK_EX);

            if ($bytes !== strlen($json)) {
                throw new RuntimeException('Unable to write the complete upgrade journal.');
            }

            if (! rename($temporaryPath, $this->path())) {
                throw new RuntimeException('Unable to atomically replace the upgrade journal.');
            }
        } finally {
            if (is_file($temporaryPath)) {
                unlink($temporaryPath);
            }
        }
    }

    /**
     * @param  array<string, mixed>  $state
     */
    private function isValidState(array $state): bool
    {
        if (($state['schemaVersion'] ?? null) !== self::SCHEMA_VERSION
            || ! is_string($state['runId'] ?? null)
            || $state['runId'] === ''
            || ! is_int($state['target'] ?? null)
            || ! is_int($state['currentMajor'] ?? null)
            || ! (is_string($state['currentTransition'] ?? null) || $state['currentTransition'] === null)
            || ! is_array($state['completedSteps'] ?? null)
            || ! in_array($state['status'] ?? null, [self::STATUS_RUNNING, self::STATUS_FAILED, self::STATUS_COMPLETED], true)
            || ! is_string($state['startedAt'] ?? null)
            || ! is_string($state['updatedAt'] ?? null)
            || ! is_array($state['timestamps'] ?? null)
            || ! is_string($state['timestamps']['startedAt'] ?? null)
            || ! is_string($state['timestamps']['updatedAt'] ?? null)) {
            return false;
        }

        if (array_key_exists('fromStepTransition', $state)
            && $state['fromStepTransition'] !== null
            && (! is_string($state['fromStepTransition'])
                || preg_match('/^(\d+)->(\d+)$/', $state['fromStepTransition'], $matches) !== 1
                || (int) $matches[2] !== (int) $matches[1] + 1)) {
            return false;
        }

        foreach ($state['completedSteps'] as $transition => $steps) {
            if (! is_string($transition)
                || preg_match('/^\d+->\d+$/', $transition) !== 1
                || ! is_array($steps)) {
                return false;
            }

            foreach ($steps as $step => $stepResult) {
                if (! is_string($step)
                    || ! UpgradePlan::isCanonicalStep($step)
                    || ! is_array($stepResult)
                    || ! in_array($stepResult['status'] ?? null, ['completed', 'skipped'], true)
                    || ! is_string($stepResult['message'] ?? null)
                    || ! is_string($stepResult['completedAt'] ?? null)
                    || ! is_array($stepResult['changedFiles'] ?? null)
                    || ! is_int($stepResult['findingsCount'] ?? null)
                    || $stepResult['findingsCount'] < 0) {
                    return false;
                }

                foreach ($stepResult['changedFiles'] as $changedFile) {
                    if (! is_string($changedFile)) {
                        return false;
                    }
                }
            }
        }

        if (! is_array($state['changedFiles'] ?? null)
            || ! is_int($state['findingsCount'] ?? null)
            || $state['findingsCount'] < 0) {
            return false;
        }

        if (array_key_exists('failedStepChangedFiles', $state)
            && ! self::isStringList($state['failedStepChangedFiles'])) {
            return false;
        }

        if (array_key_exists('options', $state)
            && (! is_array($state['options']) || ! self::isSafeOptionList(array_values($state['options'])))) {
            return false;
        }

        if (is_array($state['options'])
            && array_key_exists('strict', $state['options'])
            && ! is_bool($state['options']['strict'])) {
            return false;
        }

        foreach ($state['changedFiles'] as $changedFile) {
            if (! is_string($changedFile)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Ensure a resumed journal is evaluated with the same selected steps it
     * used when it was created. A skipped entry is still a journaled result,
     * so silently changing --from-step or --skip-step would reinterpret work
     * that has already been recorded.
     *
     * @param  array<string, mixed>  $state
     */
    private function assertPlanSelectionCompatible(UpgradePlan $plan, array $state): void
    {
        if (($state['status'] ?? null) === self::STATUS_COMPLETED) {
            return;
        }

        $activeTransition = $state['currentTransition'] ?? null;

        if (! is_string($activeTransition)
            || preg_match('/^(\d+)->(\d+)$/', $activeTransition, $matches) !== 1) {
            throw new StateConflictException('The active upgrade journal has no valid transition for plan selection.');
        }

        $transitionTarget = (int) $matches[2];

        try {
            $requestedSteps = $plan->stepsForTransition($transitionTarget);
        } catch (\Throwable $exception) {
            throw new StateConflictException('The requested plan does not contain the journal\'s active transition.');
        }

        $storedOptions = self::optionsFromState($state['options'] ?? null);
        $storedSkipSteps = $this->selectionSkipSteps($storedOptions['skipSteps'] ?? []);

        $storedOriginalFromStep = $storedOptions['fromStep'] ?? null;

        if ($storedOriginalFromStep !== null && ! is_string($storedOriginalFromStep)) {
            throw new StateConflictException('The active upgrade journal has an invalid from-step selection.');
        }

        $storedOriginalFromStep = $storedOriginalFromStep === null
            ? null
            : trim($storedOriginalFromStep);

        $storedFromStep = $storedOriginalFromStep;
        $originalTransition = $this->originalFirstTransition($state);

        if ($storedFromStep !== null && $originalTransition !== $activeTransition) {
            $storedFromStep = null;
        }

        try {
            $storedPlan = new UpgradePlan(
                $plan->currentMajor,
                $plan->targetMajor,
                false,
                $storedFromStep,
                $storedSkipSteps,
                $plan->supportPolicy(),
            );
            $storedSkipSteps = $this->canonicalSkipSteps($storedPlan);
            $storedSteps = $storedPlan->stepsForTransition($transitionTarget);
        } catch (\Throwable $exception) {
            throw new StateConflictException('The active upgrade journal has an invalid step selection.', 0, $exception);
        }

        $requestedSkipSteps = $this->canonicalSkipSteps($plan);

        if ($storedSkipSteps !== $requestedSkipSteps || $storedSteps !== $requestedSteps) {
            throw new StateConflictException(sprintf(
                'The active upgrade journal was created with a different step selection for %s; refusing to reinterpret completed or skipped work.',
                $activeTransition,
            ));
        }
    }

    /**
     * Validate selection fields supplied as runtime options against the plan.
     * These fields are immutable journal metadata; operational overrides are
     * intentionally handled separately.
     *
     * @param  array<string, mixed>  $options
     */
    private function assertOptionSelectionMatchesPlan(UpgradePlan $plan, array $options): void
    {
        $safeOptions = self::sanitizeOptions($options);

        if (array_key_exists('strict', $safeOptions) && ! is_bool($safeOptions['strict'])) {
            throw new StateConflictException('The strict option must be boolean.');
        }

        if (array_key_exists('fromStep', $safeOptions)) {
            $requestedFromStep = $safeOptions['fromStep'];

            if (! is_string($requestedFromStep) || trim($requestedFromStep) !== $plan->fromStep) {
                throw new StateConflictException('The from-step option does not match the requested upgrade plan.');
            }
        }

        if (array_key_exists('skipSteps', $safeOptions)) {
            $rawSkipSteps = $this->selectionSkipSteps($safeOptions['skipSteps']);

            try {
                $requestedPlan = new UpgradePlan(
                    $plan->currentMajor,
                    $plan->targetMajor,
                    false,
                    null,
                    $rawSkipSteps,
                    $plan->supportPolicy(),
                );
            } catch (\Throwable $exception) {
                throw new StateConflictException('The skip-step options do not match the requested upgrade plan.', 0, $exception);
            }

            if ($this->canonicalSkipSteps($requestedPlan) !== $this->canonicalSkipSteps($plan)) {
                throw new StateConflictException('The skip-step options do not match the requested upgrade plan.');
            }
        }
    }

    /**
     * Strict mode is a run-selection decision, not an operational override.
     * An omitted value inherits the journal; an explicit value must match it.
     *
     * @param  array<string, mixed>  $options
     * @param  array<string, mixed>  $state
     */
    private function assertStrictModeCompatible(array $options, array $state): void
    {
        $safeOptions = self::sanitizeOptions($options);

        if (! array_key_exists('strict', $safeOptions)) {
            return;
        }

        $requested = $safeOptions['strict'];
        $storedOptions = self::optionsFromState($state['options'] ?? null);
        $stored = $storedOptions['strict'] ?? false;

        if (! is_bool($requested) || ! is_bool($stored) || $requested !== $stored) {
            throw new StateConflictException('Strict mode is immutable for an active upgrade journal.');
        }
    }

    /**
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    private function initialOptions(UpgradePlan $plan, array $options): array
    {
        $safeOptions = self::sanitizeOptions($options);
        $strict = $safeOptions['strict'] ?? false;
        unset($safeOptions['fromStep'], $safeOptions['skipSteps'], $safeOptions['reviewAcknowledgements']);

        if ($plan->fromStep !== null) {
            $safeOptions['fromStep'] = $plan->fromStep;
        }

        // Keep an explicit empty list so the journal's plan selection is
        // unambiguous even when the runner was called without run options.
        $safeOptions['skipSteps'] = $plan->skipSteps;
        $safeOptions['strict'] = $strict;

        return $safeOptions;
    }

    /**
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    private function operationalOptions(array $options): array
    {
        $safeOptions = self::sanitizeOptions($options);
        unset($safeOptions['fromStep'], $safeOptions['skipSteps'], $safeOptions['strict'], $safeOptions['reviewAcknowledgements']);

        return $safeOptions;
    }

    /**
     * @return list<string>
     */
    private function canonicalSkipSteps(UpgradePlan $plan): array
    {
        return array_values(array_filter(
            UpgradePlan::canonicalStepNames(),
            static fn (string $step): bool => in_array($step, $plan->skipSteps, true),
        ));
    }

    /**
     * @return string|list<string>
     */
    private function selectionSkipSteps(mixed $value): string|array
    {
        if (is_string($value)) {
            return $value;
        }

        if (! is_array($value)) {
            throw new StateConflictException('The active upgrade journal has an invalid step selection.');
        }

        $steps = [];

        foreach ($value as $key => $step) {
            if (! is_int($key) || ! is_string($step)) {
                throw new StateConflictException('The active upgrade journal has an invalid step selection.');
            }

            $steps[] = $step;
        }

        return $steps;
    }

    /**
     * @return array<string, mixed>
     */
    private function requireState(UpgradePlan $plan): array
    {
        $state = $this->load();

        if ($state === null) {
            $state = $this->start($plan);
        }

        $target = $state['target'] ?? null;

        if (! is_int($target)) {
            throw new RuntimeException('The upgrade journal has no valid target major.');
        }

        if ($target !== $plan->targetMajor) {
            throw new StateConflictException(sprintf(
                'The journal targets Laravel %d, not Laravel %d.',
                $target,
                $plan->targetMajor,
            ));
        }

        $this->assertPlanSelectionCompatible($plan, $state);

        return $state;
    }

    private function assertCanonicalStep(UpgradePlan $plan, string $step): void
    {
        if (! in_array($step, $plan->canonicalSteps(), true)) {
            throw new RuntimeException(sprintf('Unknown upgrade step "%s".', $step));
        }
    }

    /**
     * @param  array<string, mixed>  $state
     */
    private function currentTransition(array $state): string
    {
        $transition = $state['currentTransition'] ?? null;

        if (! is_string($transition) || $transition === '') {
            throw new RuntimeException('The upgrade journal has no active transition.');
        }

        return $transition;
    }

    /**
     * @param  array<string, mixed>  $state
     * @return array<string, array<string, array{status: string, message: string, completedAt: string, changedFiles: list<string>, findingsCount: int}>>
     */
    private function completedSteps(array $state): array
    {
        $raw = $state['completedSteps'] ?? null;

        if (! is_array($raw)) {
            throw new RuntimeException('The upgrade journal has invalid completed steps.');
        }

        $completedSteps = [];

        foreach ($raw as $transition => $steps) {
            if (! is_string($transition) || ! is_array($steps)) {
                throw new RuntimeException('The upgrade journal has invalid completed steps.');
            }

            $completedSteps[$transition] = [];

            foreach ($steps as $step => $result) {
                if (! is_string($step) || ! is_array($result)) {
                    throw new RuntimeException('The upgrade journal has invalid completed steps.');
                }

                $completedAt = $result['completedAt'] ?? null;
                $status = $result['status'] ?? null;
                $message = $result['message'] ?? null;
                $changedFiles = $result['changedFiles'] ?? null;
                $findingsCount = $result['findingsCount'] ?? null;

                if (! is_string($status)
                    || ! is_string($message)
                    || ! is_string($completedAt)
                    || ! is_array($changedFiles)
                    || ! is_int($findingsCount)) {
                    throw new RuntimeException('The upgrade journal has invalid completed step metadata.');
                }

                $files = [];

                foreach ($changedFiles as $file) {
                    if (! is_string($file)) {
                        throw new RuntimeException('The upgrade journal has invalid changed file metadata.');
                    }

                    $files[] = $file;
                }

                $completedSteps[$transition][$step] = [
                    'status' => $status,
                    'message' => $message,
                    'completedAt' => $completedAt,
                    'changedFiles' => $files,
                    'findingsCount' => $findingsCount,
                ];
            }
        }

        return $completedSteps;
    }

    /**
     * @param  array<string, mixed>  $state
     * @return list<string>
     */
    private function changedFiles(array $state): array
    {
        $changedFiles = $state['changedFiles'] ?? null;

        if (! is_array($changedFiles)) {
            throw new RuntimeException('The upgrade journal has invalid changed files.');
        }

        $files = [];

        foreach ($changedFiles as $changedFile) {
            if (! is_string($changedFile)) {
                throw new RuntimeException('The upgrade journal has invalid changed files.');
            }

            $files[] = $changedFile;
        }

        return $files;
    }

    /**
     * @param  array<string, mixed>  $state
     * @return list<string>
     */
    private function failedStepChangedFiles(array $state): array
    {
        $changedFiles = $state['failedStepChangedFiles'] ?? [];

        if (! is_array($changedFiles)) {
            throw new RuntimeException('The upgrade journal has invalid failed-step changed files.');
        }

        $files = [];

        foreach ($changedFiles as $changedFile) {
            if (! is_string($changedFile)) {
                throw new RuntimeException('The upgrade journal has invalid failed-step changed files.');
            }

            $files[] = $changedFile;
        }

        return $files;
    }

    private static function isStringList(mixed $value): bool
    {
        if (! is_array($value)) {
            return false;
        }

        foreach ($value as $key => $item) {
            if (! is_int($key) || ! is_string($item)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  array<string, mixed>  $state
     */
    private function findingsCount(array $state): int
    {
        $findingsCount = $state['findingsCount'] ?? null;

        if (! is_int($findingsCount) || $findingsCount < 0) {
            throw new RuntimeException('The upgrade journal has an invalid findings count.');
        }

        return $findingsCount;
    }

    /**
     * @return array{0: int, 1: int}
     */
    private function parseTransition(string $transition): array
    {
        if (preg_match('/^(\d+)->(\d+)$/', $transition, $matches) !== 1) {
            throw new RuntimeException('The upgrade journal contains an invalid transition.');
        }

        return [(int) $matches[1], (int) $matches[2]];
    }

    private function nextTransition(UpgradePlan $plan, int $currentMajor): ?string
    {
        foreach ($plan->transitions() as $target) {
            if ($target > $currentMajor) {
                return UpgradePlan::transitionLabel($currentMajor, $target);
            }
        }

        return null;
    }

    private function now(): string
    {
        return gmdate(DATE_ATOM);
    }

    /**
     * @param  array<string, mixed>  $state
     */
    private function touch(array &$state): void
    {
        $now = $this->now();
        $state['updatedAt'] = $now;
        $state['timestamps'] = [
            'startedAt' => $state['startedAt'] ?? $now,
            'updatedAt' => $now,
        ];
    }

    private function newRunId(): string
    {
        return bin2hex(random_bytes(16));
    }
}
