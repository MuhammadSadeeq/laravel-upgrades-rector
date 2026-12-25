<?php

declare(strict_types=1);

namespace MuhammadSadeeq\LaravelUpgradesRector\Tests\Upgrade\Orchestrator;

use InvalidArgumentException;
use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Journal\StateStore;
use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Orchestrator\StrictUpgradePolicy;
use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Orchestrator\UpgradePlan;
use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Orchestrator\UpgradeRunner;
use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Report\Finding;
use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Report\UpgradeReportGenerator;
use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Step\StepInterface;
use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Step\StepResult;
use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Step\UpgradeContext;
use PHPUnit\Framework\TestCase;

final class StrictUpgradePolicyTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/laravel-upgrade-strict-'.bin2hex(random_bytes(5));
        mkdir($this->directory.'/app', 0777, true);
        file_put_contents($this->directory.'/app/Review.php', "<?php\n");
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->directory);
    }

    public function test_strict_start_rejects_incomplete_run_selections_but_allows_optional_skips(): void
    {
        $policy = new StrictUpgradePolicy;

        $rejections = 0;

        foreach ([
            ['noInstall' => true],
            ['noTests' => true],
        ] as $options) {
            try {
                $policy->validateStart(new UpgradePlan(10, 11), ['strict' => true] + $options);
            } catch (InvalidArgumentException) {
                $rejections++;
            }
        }

        self::assertSame(2, $rejections);

        $policy->validateStart(new UpgradePlan(10, 11, false, null, ['commit']), [
            'strict' => true,
            'noGit' => true,
            'noPint' => true,
        ]);
        $this->addToAssertionCount(1);

        foreach ([
            new UpgradePlan(10, 11, false, 'code'),
            new UpgradePlan(10, 11, false, null, ['post']),
        ] as $incompletePlan) {
            try {
                $policy->validateStart($incompletePlan, ['strict' => true]);
                self::fail('Strict mode accepted an incomplete plan.');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_review_only_finding_requires_current_token_and_acknowledgement_is_not_autofix(): void
    {
        $policy = new StrictUpgradePolicy;
        $context = $this->context('run-review');
        $finding = $this->finding('laravelUpgrade.review', Finding::SEVERITY_HIGH);
        $result = StepResult::successful(
            changedFiles: ['app/Review.php'],
            findingsCount: 1,
            message: 'advisories completed',
            data: ['findings' => [$finding]],
        );

        $stopped = $policy->review($context, 'advisories', $result);
        $stoppedPolicy = $this->policyData($stopped);

        self::assertNotNull($stopped);
        self::assertTrue($stopped->isFailed());
        self::assertSame('manual-review', $stoppedPolicy['check'] ?? null);
        $token = $this->firstToken($stoppedPolicy, 'requiredAcknowledgements');
        self::assertIsString($token);

        $acknowledged = $policy->review($context, 'advisories', $result, [$token]);

        self::assertNotNull($acknowledged);
        self::assertTrue($acknowledged->isSuccessful());
        $acknowledgedPolicy = $this->policyData($acknowledged);
        self::assertSame('acknowledged', $acknowledgedPolicy['status'] ?? null);
        $findings = $acknowledged->data['findings'] ?? [];
        self::assertIsArray($findings);
        $findingObject = $findings[0] ?? null;
        self::assertFalse($findingObject instanceof Finding && $findingObject->autoFixed);
        $acknowledgedFindings = $acknowledgedPolicy['acknowledgedFindings'] ?? [];
        self::assertIsArray($acknowledgedFindings);
        $acknowledgedFinding = $acknowledgedFindings[0] ?? [];
        self::assertIsArray($acknowledgedFinding);
        self::assertArrayNotHasKey('autoFixed', $acknowledgedFinding);

        $crossRun = $policy->review($this->context('different-run'), 'advisories', $result, [$token]);
        self::assertNotNull($crossRun);
        self::assertTrue($crossRun->isFailed());

        file_put_contents($this->directory.'/app/Review.php', "<?php\nchanged\n");
        $stale = $policy->review($context, 'advisories', $result, [$token]);
        self::assertNotNull($stale);
        self::assertTrue($stale->isFailed());
        self::assertNotSame([], $this->policyData($stale)['invalidAcknowledgements'] ?? []);
    }

    public function test_contract_and_post_findings_cannot_be_acknowledged(): void
    {
        $policy = new StrictUpgradePolicy;
        $context = $this->context('run-hard');
        $finding = $this->finding('laravelUpgrade.contractTodo', Finding::SEVERITY_HIGH, true);
        $result = StepResult::successful(data: ['findings' => [$finding]]);
        $stopped = $policy->review($context, 'advisories', $result);
        $stoppedPolicy = $this->policyData($stopped);

        self::assertNotNull($stopped);
        self::assertTrue($stopped->isFailed());
        $hardFindings = $stoppedPolicy['hardFindings'] ?? [];
        self::assertIsArray($hardFindings);
        self::assertCount(1, $hardFindings);
        self::assertSame([], $stoppedPolicy['requiredAcknowledgements'] ?? null);

        $token = $this->firstToken($stoppedPolicy, 'hardFindings');
        self::assertIsString($token);
        $stillStopped = $policy->review($context, 'advisories', $result, [$token]);
        self::assertNotNull($stillStopped);
        self::assertTrue($stillStopped->isFailed());

        $postFinding = $this->finding('laravelUpgrade.post.cache-clear', Finding::SEVERITY_MEDIUM, true);
        $postStopped = $policy->review($context, 'post', StepResult::successful(data: ['findings' => [$postFinding]]));
        self::assertNotNull($postStopped);
        self::assertTrue($postStopped->isFailed());
        $postPolicy = $this->policyData($postStopped);
        $postHardFindings = $postPolicy['hardFindings'] ?? [];
        self::assertIsArray($postHardFindings);
        self::assertCount(1, $postHardFindings);
    }

    public function test_strict_verification_requires_actual_successful_tests_evidence(): void
    {
        $policy = new StrictUpgradePolicy;
        $context = $this->context('run-tests');

        $skipped = $policy->review($context, 'verify', StepResult::successful(data: [
            'checks' => [['id' => 'tests', 'status' => 'skipped']],
        ]));
        $skippedPolicy = $this->policyData($skipped);
        self::assertNotNull($skipped);
        self::assertTrue($skipped->isFailed());
        $hardChecks = $skippedPolicy['hardChecks'] ?? [];
        self::assertIsArray($hardChecks);
        self::assertSame('skipped', is_array($hardChecks[0] ?? null) ? $hardChecks[0]['status'] ?? null : null);

        $passed = $policy->review($context, 'verify', StepResult::successful(data: [
            'checks' => [['id' => 'tests', 'status' => 'success']],
        ]));
        $passedPolicy = $this->policyData($passed);
        self::assertNotNull($passed);
        self::assertTrue($passed->isSuccessful());
        self::assertSame('passed', $passedPolicy['status'] ?? null);

        $failedExecutable = $policy->review($context, 'verify', StepResult::successful(data: [
            'checks' => [
                ['id' => 'composer-validate', 'status' => 'failed', 'exitCode' => 1],
                ['id' => 'tests', 'status' => 'success', 'exitCode' => 0],
            ],
        ]), ['not-a-valid-acknowledgement']);
        $failedExecutablePolicy = $this->policyData($failedExecutable);
        $failedChecks = $failedExecutablePolicy['hardChecks'] ?? [];

        self::assertNotNull($failedExecutable);
        self::assertTrue($failedExecutable->isFailed());
        self::assertIsArray($failedChecks);
        $failedCheck = $failedChecks[0] ?? null;
        self::assertIsArray($failedCheck);
        self::assertSame('composer-validate', $failedCheck['id'] ?? null);
        self::assertSame([], $failedExecutablePolicy['requiredAcknowledgements'] ?? null);

        $optionalSkipped = $policy->review($context, 'verify', StepResult::successful(data: [
            'checks' => [
                ['id' => 'optional-static-analysis', 'status' => 'skipped', 'reason' => 'not-configured'],
                ['id' => 'tests', 'status' => 'success', 'exitCode' => 0],
            ],
        ]));

        self::assertNotNull($optionalSkipped);
        self::assertTrue($optionalSkipped->isSuccessful());
        self::assertSame('passed', $this->policyData($optionalSkipped)['status'] ?? null);
    }

    public function test_acknowledgement_token_changes_when_in_project_symlink_target_changes(): void
    {
        $targetA = $this->directory.'/app/ReviewTargetA.php';
        $targetB = $this->directory.'/app/ReviewTargetB.php';
        $link = $this->directory.'/app/LinkedReview.php';
        file_put_contents($targetA, "<?php\nreturn 'a';\n");
        file_put_contents($targetB, "<?php\nreturn 'b';\n");
        self::assertTrue(symlink($targetA, $link));

        $finding = Finding::fromArray(array_replace(
            $this->finding('laravelUpgrade.review', Finding::SEVERITY_HIGH)->toArray(),
            ['file' => 'app/LinkedReview.php'],
        ));
        $policy = new StrictUpgradePolicy;
        $context = $this->context('run-symlink');
        $result = StepResult::successful(data: ['findings' => [$finding]]);
        $stopped = $policy->review($context, 'advisories', $result);
        $token = $this->firstToken($this->policyData($stopped), 'requiredAcknowledgements');
        self::assertIsString($token);

        self::assertTrue(unlink($link));
        self::assertTrue(symlink($targetB, $link));

        $stale = $policy->review($context, 'advisories', $result, [$token]);

        self::assertNotNull($stale);
        self::assertTrue($stale->isFailed());
        self::assertNotSame([], $this->policyData($stale)['invalidAcknowledgements'] ?? []);
    }

    public function test_strict_runner_records_review_stop_then_resumes_and_consumes_acknowledgement(): void
    {
        $store = new StateStore($this->directory);
        $steps = $this->steps();
        $plan = new UpgradePlan(10, 11);
        $runner = new UpgradeRunner($store, $steps, null, null, new UpgradeReportGenerator);

        $first = $runner->run($plan, ['strict' => true, 'noGit' => true]);

        self::assertFalse($first->success);
        self::assertSame('advisories', $first->failedStep);
        $state = $store->load();
        self::assertIsArray($state);
        self::assertSame('failed', $state['status'] ?? null);
        $firstResult = $first->stepResults[5]->result;
        $token = $this->firstToken($this->policyData($firstResult), 'requiredAcknowledgements');
        self::assertIsString($token);

        $resumedSteps = $this->steps();
        $resumed = (new UpgradeRunner($store, $resumedSteps, null, null, new UpgradeReportGenerator))->run(
            $plan,
            ['strict' => true, 'noGit' => true, 'reviewAcknowledgements' => [$token]],
        );

        self::assertTrue($resumed->success, $resumed->failureMessage ?? 'strict continuation should complete');
        self::assertNull($store->load());
        self::assertSame(1, $resumedSteps[5]->calls);
        self::assertSame('acknowledged', $this->policyData($resumed->stepResults[0]->result)['status'] ?? null);

        $report = $this->stringMap(json_decode(
            (string) file_get_contents($this->directory.'/.laravel-upgrade/report.json'),
            true,
            512,
            JSON_THROW_ON_ERROR,
        ));
        $advisoryReport = $this->reportStep($report, 'advisories');
        self::assertSame('ok', $advisoryReport['status'] ?? null);
        $advisoryData = $this->stringMap($advisoryReport['data'] ?? []);
        $advisoryPolicy = $this->stringMap($advisoryData['strictPolicy'] ?? []);
        self::assertSame('acknowledged', $advisoryPolicy['status'] ?? null);
        $reportFindings = $report['findings'] ?? [];
        self::assertIsArray($reportFindings);
        $reportFinding = $this->stringMap($reportFindings[0] ?? []);
        self::assertFalse($reportFinding['autoFixed'] ?? false);
        self::assertStringContainsString(
            'review acknowledged; not automatically fixed',
            (string) file_get_contents($this->directory.'/UPGRADE-REPORT.md'),
        );
    }

    public function test_hard_contract_stop_repeats_until_producer_clears_the_finding(): void
    {
        $store = new StateStore($this->directory);
        $steps = $this->steps(hardAdvisory: true);
        $plan = new UpgradePlan(10, 11);

        $first = (new UpgradeRunner($store, $steps, null, null, new UpgradeReportGenerator))->run($plan, [
            'strict' => true,
            'noGit' => true,
        ]);
        self::assertFalse($first->success);
        self::assertSame('advisories', $first->failedStep);

        $repeated = (new UpgradeRunner($store, $steps, null, null, new UpgradeReportGenerator))->run($plan, [
            'strict' => true,
            'noGit' => true,
        ]);
        self::assertFalse($repeated->success);
        self::assertSame('advisories', $repeated->failedStep);

        $steps[5]->findingMode = 'none';
        $fixed = (new UpgradeRunner($store, $steps, null, null, new UpgradeReportGenerator))->run($plan, [
            'strict' => true,
            'noGit' => true,
        ]);
        self::assertTrue($fixed->success, $fixed->failureMessage ?? 'cleared contract finding should allow continuation');
        self::assertNull($store->load());
    }

    /** @return list<StrictProbeStep> */
    private function steps(bool $hardAdvisory = false): array
    {
        $steps = [];

        foreach (UpgradePlan::canonicalStepNames() as $name) {
            $steps[] = new StrictProbeStep($name, $hardAdvisory ? 'hard' : 'review');
        }

        return $steps;
    }

    private function context(string $runId): UpgradeContext
    {
        return new UpgradeContext(
            $this->directory,
            new UpgradePlan(10, 11),
            $runId,
            ['strict' => true],
            activeFromMajor: 10,
            activeToMajor: 11,
        );
    }

    private function finding(string $ruleId, string $severity, bool $requiresAction = false): Finding
    {
        return new Finding(
            id: 'f-review',
            ruleId: $ruleId,
            severity: $severity,
            laravelVersion: 11,
            file: 'app/Review.php',
            line: 1,
            message: 'Review this finding.',
            action: 'Review the application.',
            guideUrl: '',
            requiresAction: $requiresAction,
        );
    }

    /** @param array<string, mixed> $report
     * @return array<string, mixed>
     */
    private function reportStep(array $report, string $name): array
    {
        $steps = $report['steps'] ?? [];

        if (! is_array($steps)) {
            return [];
        }

        foreach ($steps as $step) {
            if (! is_array($step)) {
                continue;
            }

            $record = [];

            foreach ($step as $key => $value) {
                if (is_string($key)) {
                    $record[$key] = $value;
                }
            }

            if (($record['name'] ?? null) === $name) {
                return $record;
            }
        }

        return [];
    }

    /** @return array<string, mixed> */
    private function policyData(?StepResult $result): array
    {
        if ($result === null || ! is_array($result->data['strictPolicy'] ?? null)) {
            return [];
        }

        $policy = [];

        foreach ($result->data['strictPolicy'] as $key => $value) {
            if (is_string($key)) {
                $policy[$key] = $value;
            }
        }

        return $policy;
    }

    /** @param array<string, mixed> $policy
     */
    private function firstToken(array $policy, string $key): ?string
    {
        $findings = $policy[$key] ?? [];

        if (! is_array($findings) || ! is_array($findings[0] ?? null)) {
            return null;
        }

        return is_string($findings[0]['token'] ?? null) ? $findings[0]['token'] : null;
    }

    /** @return array<string, mixed> */
    private function stringMap(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }

        $mapped = [];

        foreach ($value as $key => $item) {
            if (is_string($key)) {
                $mapped[$key] = $item;
            }
        }

        return $mapped;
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
            if ($fileInfo->isDir() && ! $fileInfo->isLink()) {
                rmdir($fileInfo->getPathname());
            } else {
                unlink($fileInfo->getPathname());
            }
        }

        rmdir($directory);
    }
}

/** @internal */
final class StrictProbeStep implements StepInterface
{
    public int $calls = 0;

    public function __construct(
        private readonly string $stepName,
        public string $findingMode = 'review',
    ) {}

    public function name(): string
    {
        return $this->stepName;
    }

    public function execute(UpgradeContext $context): StepResult
    {
        $this->calls++;

        if ($this->stepName === 'advisories' && $this->findingMode !== 'none') {
            $finding = new Finding(
                id: 'f-review',
                ruleId: $this->findingMode === 'hard' ? 'laravelUpgrade.contractTodo' : 'laravelUpgrade.review',
                severity: Finding::SEVERITY_HIGH,
                laravelVersion: $context->toMajor(),
                file: 'app/Review.php',
                line: 1,
                message: 'Review this finding.',
                action: 'Review the application.',
                guideUrl: '',
            );

            return StepResult::successful(
                findingsCount: 1,
                changedFiles: ['app/Review.php'],
                data: ['findings' => [$finding]],
            );
        }

        if ($this->stepName === 'verify') {
            return StepResult::successful(data: [
                'checks' => [['id' => 'tests', 'status' => 'success']],
            ]);
        }

        return StepResult::successful();
    }
}
