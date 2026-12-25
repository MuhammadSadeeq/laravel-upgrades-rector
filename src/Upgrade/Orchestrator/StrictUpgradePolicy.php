<?php

declare(strict_types=1);

namespace MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Orchestrator;

use InvalidArgumentException;
use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Report\Finding;
use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Step\StepResult;
use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Step\UpgradeContext;

/**
 * The deliberately small policy boundary for unattended upgrade runs.
 *
 * Strict mode is opt-in. It does not make findings disappear: a review-only
 * finding can be acknowledged with its run/step/content-bound token, while
 * generated implementations and executable-check failures always require a
 * real fix.
 */
final class StrictUpgradePolicy
{
    public const OPTION = 'strict';

    public const ACKNOWLEDGEMENTS_OPTION = 'reviewAcknowledgements';

    /**
     * Validate options that would make a strict run incomplete before the
     * caller creates a journal or starts a mutating step.
     *
     * @param  array<string, mixed>  $options
     */
    public function validateStart(UpgradePlan $plan, array $options): void
    {
        $strict = $options[self::OPTION] ?? false;

        if (! is_bool($strict)) {
            throw new InvalidArgumentException('The strict option must be boolean.');
        }

        $acknowledgements = $this->acknowledgementTokens($options[self::ACKNOWLEDGEMENTS_OPTION] ?? []);

        if (! $strict) {
            if ($acknowledgements !== []) {
                throw new InvalidArgumentException('Finding acknowledgements require --strict.');
            }

            return;
        }

        if ($plan->isNoOp()) {
            return;
        }

        if ($plan->fromStep !== null) {
            throw new InvalidArgumentException('Strict mode cannot start from a partial --from-step; run every required step.');
        }

        if (($options['noInstall'] ?? false) === true) {
            throw new InvalidArgumentException('Strict mode requires dependency installation; remove --no-install.');
        }

        if (($options['noTests'] ?? false) === true) {
            throw new InvalidArgumentException('Strict mode requires application tests; remove --no-tests.');
        }

        $requiredSteps = UpgradePlan::canonicalStepNames();

        if (($options['noGit'] ?? false) === true) {
            $requiredSteps = array_values(array_diff($requiredSteps, ['commit']));
        }

        $skipped = array_values(array_intersect($plan->skipSteps, $requiredSteps));

        if ($skipped !== []) {
            throw new InvalidArgumentException(sprintf(
                'Strict mode cannot skip required step(s): %s.',
                implode(', ', $skipped),
            ));
        }
    }

    /**
     * Validate a continuation before its runtime is allowed to touch the
     * project. An explicit strict flag may only repeat the journal's choice;
     * omitted strict inherits that choice.
     *
     * @param  array<string, mixed>  $storedOptions
     * @param  array<string, mixed>  $overrides
     */
    public function validateResume(UpgradePlan $plan, array $storedOptions, array $overrides): void
    {
        $storedStrict = $storedOptions[self::OPTION] ?? false;

        if (! is_bool($storedStrict)) {
            throw new InvalidArgumentException('The upgrade journal has an invalid strict mode value.');
        }

        if (array_key_exists(self::OPTION, $overrides)
            && (! is_bool($overrides[self::OPTION]) || $overrides[self::OPTION] !== $storedStrict)) {
            throw new InvalidArgumentException('Strict mode is immutable for an active upgrade journal.');
        }

        $this->validateStart($plan, array_replace($storedOptions, $overrides));
    }

    /**
     * Evaluate one successful step after its ordinary checkpoint. A null
     * result means that the original result is safe to journal as completed.
     *
     * @param  list<string>  $acknowledgements
     */
    public function review(UpgradeContext $context, string $step, StepResult $result, array $acknowledgements = []): ?StepResult
    {
        if (! $this->enabled($context) || ! $result->isSuccessful()) {
            return null;
        }

        $findings = $this->findings($result->data['findings'] ?? []);
        $hardFindings = [];
        $reviewFindings = [];
        /** @var array<string, bool> $expectedTokens */
        $expectedTokens = [];

        foreach ($findings as $finding) {
            // The current producer has already established that this finding
            // was fixed. It must not turn a historical/advisory record into a
            // new strict review stop.
            if (($finding['autoFixed'] ?? false) === true) {
                continue;
            }

            $record = $this->findingRecord($context, $step, $finding);

            if ($this->isHardFinding($finding, $step)) {
                $hardFindings[] = $record;

                continue;
            }

            if (($finding['severity'] ?? null) === Finding::SEVERITY_HIGH
                || ($finding['requiresAction'] ?? false) === true) {
                $token = $record['token'] ?? null;

                if (! is_string($token)) {
                    continue;
                }

                $expectedTokens[$token] = true;
                $reviewFindings[] = $record;
            }
        }

        $hardChecks = $step === 'verify' ? $this->hardVerificationChecks($result->data['checks'] ?? []) : [];
        $expectedReviewTokens = array_keys($expectedTokens);
        $invalidAcknowledgements = array_values(array_diff($acknowledgements, $expectedReviewTokens));
        $acknowledged = array_values(array_filter(
            $reviewFindings,
            static fn (array $finding): bool => in_array($finding['token'], $acknowledgements, true),
        ));
        $unacknowledged = array_values(array_filter(
            $reviewFindings,
            static fn (array $finding): bool => ! in_array($finding['token'], $acknowledgements, true),
        ));

        if ($hardFindings !== [] || $hardChecks !== [] || $unacknowledged !== [] || $invalidAcknowledgements !== []) {
            $data = $result->data;
            $data['strictPolicy'] = [
                // The underlying producer completed successfully. The runner
                // is stopping only because strict policy requires a human
                // review; report reconciliation may therefore retain this
                // finding snapshot as authoritative without treating this as
                // an analysis failure.
                'originalStatus' => 'ok',
                'check' => 'manual-review',
                'status' => 'review-required',
                'hardFindings' => $hardFindings,
                'hardChecks' => $hardChecks,
                'reviewFindings' => $reviewFindings,
                'acknowledgedFindings' => $acknowledged,
                'requiredAcknowledgements' => $unacknowledged,
                'invalidAcknowledgements' => $invalidAcknowledgements,
            ];

            return StepResult::failed(
                message: $this->failureMessage($hardFindings, $hardChecks, $unacknowledged, $invalidAcknowledgements),
                changedFiles: $result->changedFiles,
                findingsCount: $result->findingsCount,
                data: $data,
                exitCode: 1,
            );
        }

        if ($reviewFindings !== []) {
            $data = $result->data;
            $data['strictPolicy'] = [
                'status' => 'acknowledged',
                'hardFindings' => [],
                'hardChecks' => [],
                'reviewFindings' => $reviewFindings,
                'acknowledgedFindings' => $acknowledged,
                'requiredAcknowledgements' => [],
                'invalidAcknowledgements' => [],
            ];

            return new StepResult(
                status: $result->status,
                changedFiles: $result->changedFiles,
                findingsCount: $result->findingsCount,
                message: $result->message.' Strict review acknowledgement recorded; findings remain documented for manual review.',
                data: $data,
                exitCode: $result->exitCode,
            );
        }

        if ($step === 'verify') {
            $data = $result->data;
            $data['strictPolicy'] = [
                'status' => 'passed',
                'hardFindings' => [],
                'hardChecks' => [],
                'reviewFindings' => [],
                'acknowledgedFindings' => [],
                'requiredAcknowledgements' => [],
                'invalidAcknowledgements' => [],
            ];

            return new StepResult(
                status: $result->status,
                changedFiles: $result->changedFiles,
                findingsCount: $result->findingsCount,
                message: $result->message,
                data: $data,
                exitCode: $result->exitCode,
            );
        }

        return null;
    }

    /** @param  UpgradeContext|array<string, mixed>  $contextOrOptions */
    public function enabled(UpgradeContext|array $contextOrOptions): bool
    {
        if ($contextOrOptions instanceof UpgradeContext) {
            return ! $contextOrOptions->isPlanMode() && $contextOrOptions->option(self::OPTION, false) === true;
        }

        return ($contextOrOptions[self::OPTION] ?? false) === true;
    }

    /** @return list<string> */
    public function acknowledgementTokens(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }

        $tokens = [];

        foreach ($value as $item) {
            if (! is_string($item)) {
                continue;
            }

            foreach (explode(',', $item) as $token) {
                $token = trim($token);

                if ($token !== '' && ! in_array($token, $tokens, true)) {
                    $tokens[] = $token;
                }
            }
        }

        return $tokens;
    }

    /** @param array<string, mixed> $finding */
    private function isHardFinding(array $finding, string $step): bool
    {
        $ruleId = is_string($finding['ruleId'] ?? null) ? $finding['ruleId'] : '';

        if ($ruleId === 'laravelUpgrade.contractTodo'
            || str_starts_with($ruleId, 'laravelUpgrade.post.')
            || str_starts_with($ruleId, 'laravelUpgrade.verify.')) {
            return true;
        }

        // A failed skeleton conflict is normally already a failed step. Keep
        // this explicit for custom producers that report it on a successful
        // wrapper step instead.
        return $step === 'skeleton' && $ruleId === 'laravelUpgrade.skeletonMergeConflict';
    }

    /** @return list<array<string, mixed>> */
    private function hardVerificationChecks(mixed $value): array
    {
        /** @var list<array<string, mixed>> $checks */
        $checks = [];

        if (! is_array($value)) {
            return [[
                'id' => 'tests',
                'status' => 'missing',
                'reason' => 'strict mode requires an actual successful application test check',
            ]];
        }

        /** @var list<array<string, mixed>> $records */
        $records = [];

        foreach ($value as $key => $check) {
            if (is_array($check)) {
                $record = [];
                foreach ($check as $checkKey => $checkValue) {
                    if (is_string($checkKey)) {
                        $record[$checkKey] = $checkValue;
                    }
                }

                if (! array_key_exists('id', $record) && is_string($key)) {
                    $record['id'] = $key;
                }

                $records[] = $record;
            } elseif (is_string($key)) {
                $records[] = [
                    'id' => $key,
                    'status' => $check === true ? 'success' : 'failed',
                ];
            }
        }

        $testCheck = null;

        foreach ($records as $record) {
            if (($record['id'] ?? null) === 'tests') {
                $testCheck = $record;

                continue;
            }

            $status = is_string($record['status'] ?? null)
                ? strtolower($record['status'])
                : '';
            $exitCode = $record['exitCode'] ?? null;

            if (in_array($status, ['failed', 'failure', 'error'], true)
                || (is_int($exitCode) && $exitCode !== 0)) {
                $checks[] = $record + [
                    'reason' => 'strict mode rejects an unsuccessful executable verification check',
                ];
            }
        }

        if (! is_array($testCheck)
            || ($testCheck['status'] ?? null) !== 'success'
            || (is_int($testCheck['exitCode'] ?? null) && $testCheck['exitCode'] !== 0)) {
            $checks[] = is_array($testCheck)
                ? $testCheck + ['reason' => 'strict mode requires an actual successful application test check']
                : [
                    'id' => 'tests',
                    'status' => 'missing',
                    'reason' => 'strict mode requires an actual successful application test check',
                ];
        }

        return $checks;
    }

    /** @param array<string, mixed> $finding
     * @return array<string, mixed>
     */
    private function findingRecord(UpgradeContext $context, string $step, array $finding): array
    {
        $identity = Finding::identityFromArray($finding);
        $identityHash = hash('sha256', $identity);
        $sourceHash = $this->sourceHash($context->workingDirectory, $finding['file'] ?? null);
        $token = hash('sha256', implode("\0", [
            $context->runId,
            $context->fromMajor().'-'.$context->toMajor(),
            $step,
            $identityHash,
            $sourceHash,
        ]));

        return [
            'token' => $token,
            'findingId' => is_string($finding['id'] ?? null) ? $finding['id'] : null,
            'identity' => $identityHash,
            'ruleId' => is_string($finding['ruleId'] ?? null) ? $finding['ruleId'] : '',
            'file' => is_string($finding['file'] ?? null) ? $finding['file'] : '',
            'line' => is_int($finding['line'] ?? null) ? $finding['line'] : 0,
            'sourceSha256' => $sourceHash,
        ];
    }

    private function sourceHash(string $workingDirectory, mixed $file): string
    {
        if (! is_string($file) || $file === '' || str_contains($file, "\0")) {
            return hash('sha256', 'unsafe-source');
        }

        $project = realpath($workingDirectory);

        if ($project === false || ! is_dir($project)) {
            return hash('sha256', 'unsafe-source');
        }

        $relative = str_replace('\\', '/', $file);
        $path = $relative;

        if (! str_starts_with($relative, '/')) {
            $parts = explode('/', $relative);

            foreach ($parts as $part) {
                if ($part === '' || $part === '.' || $part === '..') {
                    return hash('sha256', 'unsafe-source');
                }
            }

            $path = $project.'/'.$relative;
        }

        $resolved = realpath($path);

        if ($resolved === false || ! $this->within($project, $resolved)) {
            return hash('sha256', 'unsafe-source');
        }

        if (! is_file($resolved) || ! is_readable($resolved)) {
            return hash('sha256', "missing-source\0".$relative);
        }

        $contents = file_get_contents($resolved);

        return $contents === false
            ? hash('sha256', "unreadable-source\0".$relative)
            : hash('sha256', ($resolved !== $path ? $resolved."\0" : '').$contents);
    }

    private function within(string $project, string $path): bool
    {
        $project = rtrim($project, '/').'/';

        return $path === rtrim($project, '/') || str_starts_with($path, $project);
    }

    /** @return list<array<string, mixed>> */
    private function findings(mixed $value): array
    {
        if ($value instanceof Finding) {
            return [$value->toArray()];
        }

        if (! is_array($value)) {
            return [];
        }

        $stringKeyed = [];

        foreach ($value as $key => $child) {
            if (is_string($key)) {
                $stringKeyed[$key] = $child;
            }
        }

        if (is_string($stringKeyed['ruleId'] ?? null) && array_key_exists('message', $stringKeyed)) {
            return [Finding::fromArray($stringKeyed)->toArray()];
        }

        $findings = [];

        foreach ($value as $child) {
            foreach ($this->findings($child) as $finding) {
                $findings[] = $finding;
            }
        }

        return $findings;
    }

    /** @param list<array<string, mixed>> $hardFindings
     * @param  list<array<string, mixed>>  $hardChecks
     * @param  list<array<string, mixed>>  $unacknowledged
     * @param  list<string>  $invalidAcknowledgements
     */
    private function failureMessage(array $hardFindings, array $hardChecks, array $unacknowledged, array $invalidAcknowledgements): string
    {
        $reasons = [];

        if ($hardFindings !== []) {
            $reasons[] = count($hardFindings).' finding(s) require an actual fix';
        }

        if ($hardChecks !== []) {
            $reasons[] = 'required verification evidence is missing or unsuccessful';
        }

        if ($unacknowledged !== []) {
            $reasons[] = sprintf(
                '%d review finding(s) need explicit acknowledgement token(s): %s',
                count($unacknowledged),
                implode(', ', array_map(
                    static fn (array $finding): string => is_string($finding['token'] ?? null) ? $finding['token'] : 'unknown',
                    $unacknowledged,
                )),
            );
        }

        if ($invalidAcknowledgements !== []) {
            $reasons[] = 'acknowledgement token(s) are stale or do not match current findings';
        }

        return 'Strict mode stopped for review: '.implode('; ', $reasons).'.';
    }
}
