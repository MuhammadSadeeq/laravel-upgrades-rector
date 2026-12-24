<?php

declare(strict_types=1);

namespace MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Step;

use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Dependency\ComposerProcessAdapter;
use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Dependency\ConstraintPlanner;
use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Dependency\DependencyDecision;
use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Dependency\ManifestReader;
use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Dependency\PackageGuideAnalyzer;
use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Dependency\PackageGuideCatalog;
use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Process\ProcessResult;
use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Report\Finding;
use Throwable;

/** Computes and, when requested, applies Composer dependency decisions. */
final class DependencyStep implements StepInterface
{
    private const MAX_DIAGNOSTIC_OUTPUT_BYTES = 8192;

    public function __construct(
        private readonly ConstraintPlanner $planner,
        private readonly ComposerProcessAdapter $composer,
        private readonly ManifestReader $manifestReader = new ManifestReader,
        ?PackageGuideAnalyzer $packageGuideAnalyzer = null,
    ) {
        $this->packageGuideAnalyzer = $packageGuideAnalyzer ?? new PackageGuideAnalyzer(
            new PackageGuideCatalog(dirname(__DIR__, 3).'/resources/compat/package-guides.json'),
        );
    }

    private readonly PackageGuideAnalyzer $packageGuideAnalyzer;

    public function name(): string
    {
        return 'dependencies';
    }

    public function execute(UpgradeContext $context): StepResult
    {
        try {
            $manifest = $this->manifestReader->readComposerJson($context->workingDirectory);
            $lockedPackages = $this->manifestReader->readLockedPackages($context->workingDirectory);
        } catch (Throwable $exception) {
            return $this->failure('Could not read Composer metadata: '.$exception->getMessage());
        }

        try {
            $requestedPolicy = $context->option('constraintPolicy');
            $requestedPolicy = is_string($requestedPolicy) && trim($requestedPolicy) !== ''
                ? trim($requestedPolicy)
                : null;
            $constraintPolicy = $this->planner->effectiveConstraintPolicy($manifest, $requestedPolicy);
            $decisions = $this->planner->planAll(
                $context->toMajor(),
                $manifest,
                $lockedPackages,
                $constraintPolicy,
                $context->workingDirectory,
            );
            $guideAnalysis = $this->packageGuideAnalyzer->analyze(
                $decisions,
                $context->toMajor(),
                $context->workingDirectory,
            );
        } catch (Throwable $exception) {
            return $this->failure('Could not load package upgrade guidance: '.$exception->getMessage());
        }

        $decisionData = array_map(
            static fn (DependencyDecision $decision): array => $decision->toArray(),
            $decisions,
        );
        $guideFindings = array_map(
            static fn (Finding $finding): array => $finding->toArray(),
            $guideAnalysis->findings,
        );

        $composerBinary = $this->composerBinary($context);

        if ($context->isPlanMode()) {
            return $this->previewPlan(
                $context,
                $decisions,
                $decisionData,
                $composerBinary,
                $guideFindings,
                $guideAnalysis->guides,
                $constraintPolicy,
            );
        }

        $processes = [];
        $manifestMutated = false;
        $removeBySection = ['require' => [], 'require-dev' => []];

        foreach ($decisions as $decision) {
            if ($decision->action === DependencyDecision::ACTION_REMOVE) {
                $removeBySection[$decision->section][] = $decision->package;
            }
        }

        foreach ($removeBySection as $section => $packages) {
            if ($packages === []) {
                continue;
            }

            try {
                $results = $this->composer->removePackages(
                    $context->workingDirectory,
                    $packages,
                    $section === 'require-dev',
                    $composerBinary,
                );
            } catch (Throwable $exception) {
                return $this->failure('Composer dependency removal failed: '.$exception->getMessage(), $decisionData, $processes);
            }

            foreach ($results as $result) {
                $processes[] = $this->processData($result);

                if (! $result->isSuccessful()) {
                    return $this->failure('Composer dependency removal failed.', $decisionData, $processes, [
                        'manifestMutated' => $manifestMutated,
                    ]);
                }

                $manifestMutated = true;
            }
        }

        foreach ($decisions as $decision) {
            if ($decision->action !== DependencyDecision::ACTION_BUMP || $decision->proposed === null) {
                continue;
            }

            try {
                $results = $this->composer->requirePackages(
                    $context->workingDirectory,
                    [$decision->package => $decision->proposed],
                    $decision->section === 'require-dev',
                    $composerBinary,
                );
            } catch (Throwable $exception) {
                return $this->failure('Composer dependency update failed: '.$exception->getMessage(), $decisionData, $processes);
            }

            foreach ($results as $result) {
                $processes[] = $this->processData($result);

                if (! $result->isSuccessful()) {
                    return $this->failure('Composer dependency update failed.', $decisionData, $processes, [
                        'manifestMutated' => $manifestMutated,
                    ]);
                }

                $manifestMutated = true;
            }
        }

        try {
            $validation = $this->composer->validate($context->workingDirectory, $composerBinary);
            $processes[] = $this->processData($validation);

            if (! $validation->isSuccessful()) {
                return $this->failure('composer.json failed after dependency changes.', $decisionData, $processes, [
                    'manifestMutated' => $manifestMutated,
                ]);
            }

            $solver = $this->composer->solverDryRun($context->workingDirectory, $composerBinary);
            $processes[] = $this->processData($solver);

            if (! $solver->isSuccessful()) {
                $diagnostics = $this->solverDiagnostics($context, $composerBinary);
                $solverFinding = $this->solverFinding($context, $solver, $diagnostics);
                $findings = array_merge($guideFindings, [$solverFinding]);

                return StepResult::failed(
                    message: 'Composer solver dry-run failed; the dependency proposal remains in composer.json. Resolve the reported constraints and run `continue`.',
                    changedFiles: $manifestMutated ? ['composer.json'] : [],
                    findingsCount: count($findings),
                    data: [
                        'decisions' => $decisionData,
                        'processes' => $processes,
                        'manifestMutated' => $manifestMutated,
                        'constraintPolicy' => $constraintPolicy,
                        'solverFailure' => true,
                        'dependencyDiagnostics' => $diagnostics,
                        'findings' => $findings,
                        'packageGuides' => $guideAnalysis->guides,
                    ],
                    exitCode: 3,
                );
            }
        } catch (Throwable $exception) {
            return $this->failure('Composer dependency validation failed: '.$exception->getMessage(), $decisionData, $processes, [
                'manifestMutated' => $manifestMutated,
            ]);
        }

        return StepResult::successful(
            message: 'Dependency decisions applied.',
            changedFiles: $manifestMutated ? ['composer.json'] : [],
            findingsCount: count($guideFindings),
            data: [
                'decisions' => $decisionData,
                'processes' => $processes,
                'manifestMutated' => $manifestMutated,
                'constraintPolicy' => $constraintPolicy,
                'findings' => $guideFindings,
                'packageGuides' => $guideAnalysis->guides,
            ],
        );
    }

    /**
     * Plan mode previews all manifest changes through one isolated Composer
     * workspace. A single solver invocation is required because production
     * and development requirements can constrain one another.
     *
     * @param  list<DependencyDecision>  $decisions
     * @param  list<array<string, mixed>>  $decisionData
     * @param  list<array<string, mixed>>  $guideFindings
     * @param  list<array<string, mixed>>  $guideData
     */
    private function previewPlan(
        UpgradeContext $context,
        array $decisions,
        array $decisionData,
        ?string $composerBinary,
        array $guideFindings,
        array $guideData,
        string $constraintPolicy,
    ): StepResult {
        $bumps = ['require' => [], 'require-dev' => []];
        $removalsBySection = ['require' => [], 'require-dev' => []];
        $removals = [];

        foreach ($decisions as $decision) {
            if ($decision->action === DependencyDecision::ACTION_BUMP && $decision->proposed !== null) {
                $bumps[$decision->section][$decision->package] = $decision->proposed;
            }

            if ($decision->action === DependencyDecision::ACTION_REMOVE) {
                $removalsBySection[$decision->section][] = $decision->package;
                $removals[] = $decision->package;
            }
        }

        $processes = [];
        $hasPreviewChanges = $removals !== [] || $bumps['require'] !== [] || $bumps['require-dev'] !== [];

        if ($hasPreviewChanges) {
            try {
                $preview = $this->composer->previewRequirementsTogether(
                    $context->workingDirectory,
                    $bumps,
                    $removalsBySection,
                    $composerBinary,
                );
            } catch (Throwable $exception) {
                return $this->failure(
                    'Composer dependency preview failed: '.$exception->getMessage(),
                    $decisionData,
                    $processes,
                    [
                        'solverPreview' => [
                            'combined' => true,
                            'requirements' => $bumps,
                            'removals' => $removals,
                        ],
                        'constraintPolicy' => $constraintPolicy,
                        'findings' => $guideFindings,
                        'packageGuides' => $guideData,
                    ],
                );
            }

            $processes[] = $this->processData($preview);

            if (! $preview->isSuccessful()) {
                return $this->failure(
                    'Composer dependency preview failed.',
                    $decisionData,
                    $processes,
                    [
                        'solverPreview' => [
                            'combined' => true,
                            'requirements' => $bumps,
                            'removals' => $removals,
                        ],
                        'constraintPolicy' => $constraintPolicy,
                        'findings' => $guideFindings,
                        'packageGuides' => $guideData,
                    ],
                );
            }
        }

        if (! $hasPreviewChanges && $context->option('solverDryRun', false) === true) {
            try {
                $solver = $this->composer->solverDryRun($context->workingDirectory, $composerBinary);
            } catch (Throwable $exception) {
                return $this->failure(
                    'Composer solver dry-run failed: '.$exception->getMessage(),
                    $decisionData,
                    extra: [
                        'constraintPolicy' => $constraintPolicy,
                        'findings' => $guideFindings,
                        'packageGuides' => $guideData,
                    ],
                );
            }

            $processes[] = $this->processData($solver);

            if (! $solver->isSuccessful()) {
                return $this->failure('Composer solver dry-run failed.', $decisionData, $processes, [
                    'constraintPolicy' => $constraintPolicy,
                    'findings' => $guideFindings,
                    'packageGuides' => $guideData,
                ]);
            }
        }

        return StepResult::successful(
            message: 'Dependency decisions calculated; composer.json was not changed.',
            data: [
                'decisions' => $decisionData,
                'processes' => $processes,
                'solverPreview' => [
                    'combined' => $hasPreviewChanges,
                    'requirements' => $bumps,
                    'removals' => $removals,
                ],
                'constraintPolicy' => $constraintPolicy,
                'findings' => $guideFindings,
                'packageGuides' => $guideData,
            ],
            findingsCount: count($guideFindings),
        );
    }

    private function composerBinary(UpgradeContext $context): ?string
    {
        $binary = $context->option('composerBinary');

        return is_string($binary) && $binary !== '' ? $binary : null;
    }

    /**
     * Capture bounded, best-effort explanations after Composer rejects a
     * mutated manifest. A failed why-not command is itself useful evidence,
     * so it is recorded rather than replacing the original solver failure.
     *
     * @return list<array<string, mixed>>
     */
    private function solverDiagnostics(UpgradeContext $context, ?string $composerBinary): array
    {
        $queries = [
            ['package' => 'laravel/framework', 'constraint' => '^'.$context->toMajor().'.0'],
        ];
        $phpConstraint = $this->planner->minimumVersionFor('php', $context->toMajor());

        if ($phpConstraint !== null) {
            $queries[] = ['package' => 'php', 'constraint' => $phpConstraint];
        }

        $diagnostics = [];

        foreach ($queries as $query) {
            try {
                $result = $this->composer->whyNot(
                    $context->workingDirectory,
                    $query['package'],
                    $query['constraint'],
                    $composerBinary,
                );
                $process = $this->processData($result);
                $output = $process['output'] ?? '';
                $process['output'] = $this->boundedDiagnostic(is_string($output) ? $output : '');
                $diagnostics[] = $process + $query;
            } catch (Throwable $exception) {
                $diagnostics[] = $query + [
                    'command' => ['composer', 'why-not', $query['package'], $query['constraint']],
                    'exitCode' => null,
                    'output' => '',
                    'error' => $this->boundedDiagnostic(
                        $exception->getMessage() !== '' ? $exception->getMessage() : $exception::class,
                    ),
                ];
            }
        }

        return $diagnostics;
    }

    /**
     * @param  list<array<string, mixed>>  $diagnostics
     * @return array<string, mixed>
     */
    private function solverFinding(UpgradeContext $context, ProcessResult $solver, array $diagnostics): array
    {
        $evidence = ['solver: '.$this->singleLine($solver->combinedOutput(), 1200)];

        foreach ($diagnostics as $diagnostic) {
            $package = is_string($diagnostic['package'] ?? null) ? $diagnostic['package'] : 'unknown';
            $output = is_string($diagnostic['output'] ?? null) ? $diagnostic['output'] : '';
            $error = is_string($diagnostic['error'] ?? null) ? $diagnostic['error'] : '';
            $detail = $output !== '' ? $output : $error;

            if ($detail !== '') {
                $evidence[] = $package.': '.$this->singleLine($detail, 600);
            }
        }

        $message = sprintf(
            'Composer rejected the Laravel %d dependency proposal. Blocker/output: %s The edited composer.json was retained for review.',
            $context->toMajor(),
            implode(' | ', $evidence),
        );

        return (new Finding(
            id: 'dependency-solver-'.$context->toMajor(),
            ruleId: 'laravelUpgrade.dependencySolver',
            severity: Finding::SEVERITY_HIGH,
            laravelVersion: $context->toMajor(),
            file: 'composer.json',
            line: 1,
            message: $message,
            action: sprintf(
                'Use the why-not diagnostics to resolve the blocking package/PHP constraint, then run `vendor/bin/laravel-upgrade continue` (or `continue --no-git` if appropriate).',
            ),
            guideUrl: 'https://getcomposer.org/doc/03-cli.md#prohibits',
            autoFixed: false,
            confidence: 'high',
        ))->toArray();
    }

    private function singleLine(string $value, int $limit): string
    {
        $value = trim((string) preg_replace('/\s+/', ' ', $value));

        if (strlen($value) <= $limit) {
            return $value !== '' ? $value : 'No output was returned.';
        }

        $suffix = '...';

        return substr($value, 0, $limit - strlen($suffix)).$suffix;
    }

    /**
     * Keep diagnostic payloads useful without allowing Composer output to
     * grow the canonical report without bound. substr() intentionally works
     * on bytes here: Composer output is opaque process text, not user-facing
     * UTF-8 that we should attempt to reinterpret.
     */
    private function boundedDiagnostic(string $value): string
    {
        if (strlen($value) <= self::MAX_DIAGNOSTIC_OUTPUT_BYTES) {
            return $value;
        }

        $suffix = "\n...[truncated]";
        $available = self::MAX_DIAGNOSTIC_OUTPUT_BYTES - strlen($suffix);

        return substr($value, 0, $available).$suffix;
    }

    /**
     * @param  list<array<string, mixed>>  $decisions
     * @param  list<array<string, mixed>>  $processes
     * @param  array<string, mixed>  $extra
     */
    private function failure(
        string $message,
        array $decisions = [],
        array $processes = [],
        array $extra = [],
    ): StepResult {
        return StepResult::failed(
            message: $message,
            data: array_merge(['decisions' => $decisions, 'processes' => $processes], $extra),
            exitCode: 3,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function processData(ProcessResult $result): array
    {
        return [
            'command' => $result->arguments,
            'exitCode' => $result->exitCode,
            'output' => $result->combinedOutput(),
        ];
    }
}
