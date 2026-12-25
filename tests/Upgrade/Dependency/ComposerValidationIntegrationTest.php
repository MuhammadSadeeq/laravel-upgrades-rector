<?php

declare(strict_types=1);

namespace MuhammadSadeeq\LaravelUpgradesRector\Tests\Upgrade\Dependency;

use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Dependency\CompatibilityMatrix;
use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Dependency\ComposerCli;
use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Dependency\ComposerProcessAdapter;
use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Dependency\ConstraintPlanner;
use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Orchestrator\UpgradePlan;
use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Process\SymfonyProcessRunner;
use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Step\DependencyStep;
use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Step\PreflightStep;
use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Step\StepResult;
use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Step\UpgradeContext;
use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Step\VerifyStep;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * Runs every `composer validate` call site against the real Composer binary.
 * Applications are not published packages: warnings and publish-only errors
 * must not block them, while invalid manifests and stale locks still do.
 */
final class ComposerValidationIntegrationTest extends TestCase
{
    private const APPLICATION_MANIFEST = '{"require":{"php":"^8.1","acme/any":"*","acme/pinned":"1.2.3"},"version":"1.0.0","repositories":[{"packagist.org":false}]}';

    private string $workspace;

    private string $composerBinary;

    protected function setUp(): void
    {
        $composerBinary = (new ExecutableFinder)->find('composer');

        if ($composerBinary === null) {
            self::markTestSkipped('No composer binary available on PATH.');
        }

        $this->composerBinary = $composerBinary;
        $this->workspace = sys_get_temp_dir().'/laravel-upgrades-validate-'.bin2hex(random_bytes(8));
        mkdir($this->workspace, 0777, true);
    }

    protected function tearDown(): void
    {
        if (isset($this->workspace) && is_dir($this->workspace)) {
            (new Process(['rm', '-rf', $this->workspace]))->mustRun();
        }
    }

    public function test_preflight_accepts_a_private_application_and_keeps_the_warnings_visible(): void
    {
        $this->write('composer.json', self::APPLICATION_MANIFEST);

        $result = $this->preflight();

        self::assertTrue($result->isSuccessful(), $result->message.' '.json_encode($result->data));
        $validation = $result->data['composerValidate'] ?? null;
        self::assertIsArray($validation);
        self::assertSame(0, $validation['exitCode'] ?? null);
        self::assertIsString($validation['output'] ?? null);
        self::assertStringContainsString('No license specified', $validation['output']);
    }

    /** @return iterable<string, array{string}> */
    public static function invalidManifests(): iterable
    {
        yield 'broken JSON' => ['{"require":{'];
        yield 'require is a string' => ['{"require":"laravel/framework"}'];
        yield 'unparseable constraint' => ['{"require":{"php":"not-a-version"}}'];
    }

    #[DataProvider('invalidManifests')]
    public function test_every_call_site_still_rejects_an_invalid_manifest(string $manifest): void
    {
        $this->write('composer.json', $manifest);

        self::assertTrue($this->preflight()->isFailed());
        self::assertFalse((new ComposerProcessAdapter(new SymfonyProcessRunner))->validate($this->workspace, $this->composerBinary)->isSuccessful());
        self::assertNotSame(0, (new ComposerCli($this->workspace, $this->composerBinary))->validate()->exitCode);
        self::assertTrue($this->verify()->isFailed());
    }

    public function test_adapter_and_cli_accept_a_private_application(): void
    {
        $this->write('composer.json', self::APPLICATION_MANIFEST);

        $adapter = (new ComposerProcessAdapter(new SymfonyProcessRunner))->validate($this->workspace, $this->composerBinary);
        $cli = (new ComposerCli($this->workspace, $this->composerBinary))->validate();

        self::assertSame(0, $adapter->exitCode, $adapter->combinedOutput());
        self::assertSame(0, $cli->exitCode, $cli->output);
    }

    public function test_dependency_step_applies_changes_to_a_private_application(): void
    {
        $this->write('composer.json', '{"require":{"php":"^8.1"},"repositories":[{"packagist.org":false}]}');

        $step = new DependencyStep(
            new ConstraintPlanner(
                new CompatibilityMatrix(dirname(__DIR__, 3).'/resources/compat/packages.json'),
                dirname(__DIR__, 3).'/resources/compat/removals.json',
            ),
            new ComposerProcessAdapter(new SymfonyProcessRunner),
        );
        $result = $step->execute($this->context());

        self::assertTrue($result->isSuccessful(), $result->message.' '.json_encode($result->data));
        self::assertStringContainsString('^8.2.0', (string) file_get_contents($this->workspace.'/composer.json'));
    }

    public function test_verify_passes_with_a_fresh_lock_and_fails_with_a_stale_one(): void
    {
        $this->write('composer.json', '{"require":{"php":"^8.1"},"repositories":[{"packagist.org":false}]}');
        (new Process([$this->composerBinary, 'update', '--no-interaction', '--no-progress'], $this->workspace))->mustRun();

        $fresh = $this->verify();

        self::assertTrue($fresh->isSuccessful(), $fresh->message.' '.json_encode($fresh->data));

        $this->write('composer.json', '{"require":{"php":"^8.2"},"repositories":[{"packagist.org":false}]}');

        $stale = $this->verify();

        self::assertTrue($stale->isFailed());
        self::assertStringContainsString('lock file is not up to date', (string) json_encode($stale->data));
    }

    private function preflight(): StepResult
    {
        return (new PreflightStep(new SymfonyProcessRunner, phpVersionId: 80400, curlVersion: '8.0.0'))->execute($this->context());
    }

    private function verify(): StepResult
    {
        return (new VerifyStep(new SymfonyProcessRunner))->execute($this->context(['isLibrary' => true]));
    }

    /** @param array<string, mixed> $options */
    private function context(array $options = []): UpgradeContext
    {
        return new UpgradeContext(
            $this->workspace,
            new UpgradePlan(10, 11),
            'composer-validation',
            $options + ['composerBinary' => $this->composerBinary],
        );
    }

    private function write(string $path, string $contents): void
    {
        self::assertNotFalse(file_put_contents($this->workspace.'/'.$path, $contents));
    }
}
