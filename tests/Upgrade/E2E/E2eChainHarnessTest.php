<?php

declare(strict_types=1);

namespace MuhammadSadeeq\LaravelUpgradesRector\Tests\Upgrade\E2E;

use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\E2E\ChangedClassScanner;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

final class E2eChainHarnessTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $root = realpath(dirname(__DIR__, 3));

        if (! is_string($root)) {
            throw new \RuntimeException('Could not resolve the repository root.');
        }

        $this->root = $root;
    }

    public function test_chain_harness_has_a_non_network_help_path_and_valid_php(): void
    {
        self::assertFileExists($this->root.'/bin/e2e-chain');
        self::assertTrue(is_executable($this->root.'/bin/e2e-chain'));

        $lint = new Process([PHP_BINARY, '-l', $this->root.'/bin/e2e-chain']);
        $lint->mustRun();

        $help = new Process([PHP_BINARY, $this->root.'/bin/e2e-chain', '--help']);
        $help->mustRun();

        self::assertStringContainsString('Laravel 10 -> 11 -> 12 -> 13', $help->getOutput());
    }

    public function test_chain_harness_accepts_normalized_kernel_names_and_canonical_report_status(): void
    {
        $harness = (string) file_get_contents($this->root.'/bin/e2e-chain');

        self::assertStringContainsString('function chainKernelStructure', $harness);
        self::assertStringContainsString('new NameResolver', $harness);
        self::assertStringContainsString('($verify[\'status\'] ?? null) !== \'ok\'', $harness);
        self::assertStringContainsString('($tests[\'status\'] ?? null) !== \'success\'', $harness);
        $legacySourceAssertion = <<<'PHP'
str_contains($kernel, "'e2e-chain' => \\App\\Http\\Middleware\\E2eChainProbe::class")
PHP;
        self::assertStringNotContainsString(
            $legacySourceAssertion,
            $harness,
        );
    }

    public function test_chain_kernel_structure_checks_each_probe_location_semantically(): void
    {
        $fullyQualified = <<<'PHP'
<?php

namespace App\Http;

final class Kernel
{
    protected $middleware = [
        \App\Http\Middleware\E2eChainProbe::class,
    ];

    protected $middlewareGroups = [
        'web' => [
            \App\Http\Middleware\E2eChainProbe::class,
        ],
    ];

    protected $middlewareAliases = [
        'e2e-chain' => \App\Http\Middleware\E2eChainProbe::class,
    ];
}
PHP;
        $imported = <<<'PHP'
<?php

namespace App\Http;

use App\Http\Middleware\E2eChainProbe;

final class Kernel
{
    protected $middleware = [
        E2eChainProbe::class,
    ];

    protected $middlewareGroups = [
        'web' => [
            E2eChainProbe::class,
        ],
    ];

    protected $middlewareAliases = [
        'e2e-chain' => E2eChainProbe::class,
    ];
}
PHP;
        $missingGlobal = preg_replace(
            '/^        E2eChainProbe::class,\n/m',
            '',
            $imported,
            -1,
            $replacementCount,
        );
        self::assertIsString($missingGlobal);
        self::assertSame(1, $replacementCount);
        $missingWeb = preg_replace(
            '/^            E2eChainProbe::class,\n/m',
            '',
            $imported,
            -1,
            $replacementCount,
        );
        self::assertIsString($missingWeb);
        self::assertSame(1, $replacementCount);
        $wrongAlias = str_replace(
            "'e2e-chain' => E2eChainProbe::class",
            "'e2e-chain' => OtherMiddleware::class",
            $imported,
            $replacementCount,
        );
        self::assertSame(1, $replacementCount);

        $fixtures = [
            'fully-qualified' => $fullyQualified,
            'imported' => $imported,
            'missing-global' => $missingGlobal,
            'missing-web' => $missingWeb,
            'wrong-alias' => $wrongAlias,
        ];
        $expected = [
            'fully-qualified' => ['global' => true, 'web' => true, 'alias' => true],
            'imported' => ['global' => true, 'web' => true, 'alias' => true],
            'missing-global' => ['global' => false, 'web' => true, 'alias' => true],
            'missing-web' => ['global' => true, 'web' => false, 'alias' => true],
            'wrong-alias' => ['global' => true, 'web' => true, 'alias' => false],
        ];
        $runner = <<<'PHP'
$harnessPath = $argv[1];
$payload = $argv[2];
$harness = file_get_contents($harnessPath);
$start = strpos($harness, 'declare(strict_types=1);');
$end = strpos($harness, '$allocator = new E2eApplicationDirectoryAllocator');

if (! is_string($harness) || $start === false || $end === false || $end <= $start) {
    throw new RuntimeException('Could not isolate the chain harness definitions.');
}

$definitions = substr($harness, $start, $end - $start);
$definitions = str_replace('__DIR__', var_export(dirname($harnessPath), true), $definitions);
$argc = 1;
$argv = ['e2e-chain'];
eval($definitions);
$fixtures = json_decode(base64_decode($payload, true), true, 512, JSON_THROW_ON_ERROR);
$results = [];

foreach ($fixtures as $name => $source) {
    $results[$name] = chainKernelStructure($source);
}

echo json_encode($results, JSON_THROW_ON_ERROR);
PHP;
        // Older dependency releases emit deprecations on newer PHP; keep them
        // off stdout, which carries the JSON result.
        $process = new Process([
            PHP_BINARY,
            '-d',
            'display_errors=stderr',
            '-r',
            $runner,
            $this->root.'/bin/e2e-chain',
            base64_encode(json_encode($fixtures, JSON_THROW_ON_ERROR)),
        ], $this->root);
        $process->mustRun();

        self::assertSame(
            $expected,
            json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR),
        );
    }

    public function test_ci_runs_chain_on_pull_requests_and_pushes_with_cancellation(): void
    {
        $workflow = (string) file_get_contents($this->root.'/.github/workflows/e2e.yml');

        self::assertStringContainsString("  push:\n    branches: [main]", $workflow);
        self::assertStringContainsString("  pull_request:\n    branches: [main]", $workflow);
        self::assertStringContainsString('cancel-in-progress: true', $workflow);
        self::assertStringContainsString('php bin/e2e-chain', $workflow);
        self::assertStringContainsString("php-version: '8.4'", $workflow);
        self::assertStringContainsString('COMPOSER_NO_BLOCKING', $workflow);
        self::assertStringContainsString('COMPOSER_NO_AUDIT', $workflow);
    }

    public function test_ci_workflows_keep_manual_triggers_and_use_supported_composer_flags(): void
    {
        $e2e = (string) file_get_contents($this->root.'/.github/workflows/e2e.yml');
        $release = (string) file_get_contents($this->root.'/.github/workflows/release.yml');

        self::assertStringContainsString("  workflow_dispatch:\n", $e2e);
        self::assertStringContainsString("  workflow_dispatch:\n", $release);

        foreach ([$e2e, $release] as $workflow) {
            self::assertStringContainsString(
                'composer install --prefer-dist --no-interaction --no-progress',
                $workflow,
            );
            self::assertStringNotContainsString(
                'composer install --prefer-dist --no-interaction --no-progress --no-audit',
                $workflow,
            );
        }
    }

    public function test_no_ci_workflow_runs_on_a_schedule(): void
    {
        $workflows = glob($this->root.'/.github/workflows/*.yml');
        self::assertIsArray($workflows);
        self::assertNotEmpty($workflows);

        foreach ($workflows as $path) {
            self::assertDoesNotMatchRegularExpression('/^\s*schedule:/m', (string) file_get_contents($path), $path);
        }
    }

    public function test_changed_class_scanner_ignores_class_usages_and_anonymous_classes(): void
    {
        $source = <<<'PHP'
<?php

namespace App\Contracts {
    interface Contract {}
}

namespace App\Support {
    final class Concrete {}
    trait Shared {}
    enum Status: string { case Ready = 'ready'; }
    $anonymous = new class {};
    $className = Concrete::class;
}
PHP;

        self::assertNotEmpty(token_get_all($source, TOKEN_PARSE));
        self::assertSame([
            'App\\Contracts\\Contract',
            'App\\Support\\Concrete',
            'App\\Support\\Shared',
            'App\\Support\\Status',
        ], ChangedClassScanner::scan($source));
    }
}
