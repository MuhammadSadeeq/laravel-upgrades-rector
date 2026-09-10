<?php

declare(strict_types=1);

namespace MuhammadSadeeq\LaravelUpgradesRector\Tests\PHPStan;

use LogicException;
use MuhammadSadeeq\LaravelUpgradesRector\PHPStan\UpgradeRuleMetadata;
use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Advisory\PhpStanConfigGenerator;
use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Report\Finding;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

final class UpgradeRuleMetadataTest extends TestCase
{
    /**
     * Every configured package rule has a report-safe metadata entry, and
     * every Laravel guide link points at an anchor in the bundled snapshot.
     */
    public function test_registered_rules_have_valid_metadata_and_bundled_guide_anchors(): void
    {
        $ruleIds = $this->registeredRuleIdsFromNeon();
        $registeredIds = UpgradeRuleMetadata::registeredRuleIds();
        sort($ruleIds);
        sort($registeredIds);

        self::assertSame($ruleIds, $registeredIds);

        foreach ($registeredIds as $ruleId) {
            $metadata = UpgradeRuleMetadata::forIdentifier('laravelUpgrade.'.$ruleId);

            self::assertContains($metadata['severity'], [
                Finding::SEVERITY_HIGH,
                Finding::SEVERITY_MEDIUM,
                Finding::SEVERITY_LOW,
                Finding::SEVERITY_INFO,
            ]);
            self::assertMatchesRegularExpression('~^https?://[^\s]+$~', $metadata['guideUrl']);

            $this->assertBundledLaravelGuideAnchor($metadata['guideUrl']);
        }
    }

    public function test_unknown_package_rule_metadata_fails_closed(): void
    {
        $this->expectException(LogicException::class);

        UpgradeRuleMetadata::forIdentifier('laravelUpgrade.notRegistered');
    }

    public function test_passport_route_advisory_is_high_impact(): void
    {
        self::assertSame(
            Finding::SEVERITY_HIGH,
            UpgradeRuleMetadata::forIdentifier('laravelUpgrade.passportRoutesRemoved')['severity'],
        );
    }

    /**
     * This invokes a real registered PHPStan rule and the package formatter,
     * then checks the JSON crossing the same process boundary as AdvisoryStep.
     */
    public function test_real_phpstan_json_contains_complete_upgrade_metadata(): void
    {
        $root = dirname(__DIR__, 2);
        $workingDirectory = sys_get_temp_dir().'/laravel-upgrade-metadata-'.bin2hex(random_bytes(8));
        mkdir($workingDirectory, 0777, true);

        try {
            $config = (new PhpStanConfigGenerator($root))->generate(
                $workingDirectory,
                12,
                $workingDirectory.'/.laravel-upgrade',
            );
            $loader = $workingDirectory.'/loader.php';
            $envAutoload = $root.'/tests/env/laravel-12/vendor/autoload.php';
            $packageAutoload = $root.'/vendor/autoload.php';

            self::assertNotFalse(file_put_contents($loader, "<?php\nrequire ".var_export($packageAutoload, true).";\nrequire ".var_export($envAutoload, true).";\n"));

            $process = new Process([
                $root.'/vendor/bin/phpstan',
                'analyse',
                '-c',
                $config,
                '--autoload-file='.$loader,
                '--error-format=laravelUpgradeJson',
                '--no-progress',
                '--debug',
                '--memory-limit=-1',
                $root.'/tests/PHPStan/Rules/Fixture/has-uuids-positive.php',
            ], $workingDirectory, null, null, 90.0);
            $process->run();

            self::assertSame(1, $process->getExitCode(), $process->getErrorOutput());
            $output = $process->getOutput();
            $jsonStart = strpos($output, '{');
            self::assertNotFalse($jsonStart, $output);
            $decoded = json_decode(substr($output, $jsonStart), true, 512, JSON_THROW_ON_ERROR);
            self::assertIsArray($decoded);
            $files = $decoded['files'] ?? null;
            self::assertIsArray($files);

            $messages = [];
            foreach ($files as $file) {
                if (! is_array($file) || ! is_array($file['messages'] ?? null)) {
                    continue;
                }

                foreach ($file['messages'] as $message) {
                    if (is_array($message)) {
                        $messages[] = $message;
                    }
                }
            }

            $finding = null;
            foreach ($messages as $message) {
                if (($message['identifier'] ?? null) === 'laravelUpgrade.hasUuidsNowV7') {
                    $finding = $message;
                    break;
                }
            }

            self::assertIsArray($finding);
            $metadata = $finding['metadata'] ?? null;
            self::assertIsArray($metadata);
            self::assertSame(Finding::SEVERITY_MEDIUM, $metadata['severity'] ?? null);
            self::assertSame('high', $metadata['confidence'] ?? null);
            self::assertSame(
                'https://laravel.com/docs/12.x/upgrade#models-and-uuidv7',
                $metadata['guideUrl'] ?? null,
            );
        } finally {
            $this->removeDirectory($workingDirectory);
        }
    }

    /** @return list<string> */
    private function registeredRuleIdsFromNeon(): array
    {
        $ids = [];

        foreach ([11, 12, 13] as $major) {
            $contents = file_get_contents(dirname(__DIR__, 2).'/resources/phpstan/upgrade-'.$major.'.neon');
            self::assertIsString($contents);
            preg_match_all('/^\s*class:\s+([^\s]+)$/m', $contents, $matches);

            foreach ($matches[1] as $class) {
                if (! class_exists($class)) {
                    self::fail('Registered PHPStan rule does not exist: '.$class);
                }

                $reflection = new \ReflectionClass($class);
                $sourcePath = $reflection->getFileName();
                self::assertIsString($sourcePath);
                $source = file_get_contents($sourcePath);
                self::assertIsString($source);
                preg_match_all("/identifier\\('laravelUpgrade\\.([^']+)'\\)/", $source, $identifiers);
                $identifierLiterals = $identifiers[1];
                self::assertNotEmpty($identifierLiterals, $class.' must expose a literal upgrade identifier.');
                $ids = array_merge($ids, $identifierLiterals);
            }
        }

        $ids = array_values(array_unique($ids));

        return $ids;
    }

    private function assertBundledLaravelGuideAnchor(string $url): void
    {
        $parts = parse_url($url);

        if (($parts['host'] ?? null) !== 'laravel.com') {
            return;
        }

        $path = $parts['path'] ?? '';
        if (! preg_match('~/docs/(11|12|13)\.x/upgrade$~', $path, $majorMatch)) {
            return;
        }

        $fragment = $parts['fragment'] ?? '';
        self::assertNotSame('', $fragment);
        $guide = file_get_contents(dirname(__DIR__, 2).'/resources/guides/upgrade-'.$majorMatch[1].'.md');
        self::assertIsString($guide);
        self::assertStringContainsString('<a name="'.$fragment.'"></a>', $guide, $url);
    }

    private function removeDirectory(string $directory): void
    {
        if (! is_dir($directory)) {
            return;
        }

        $entries = scandir($directory);
        if ($entries === false) {
            return;
        }

        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }

            $path = $directory.'/'.$entry;
            is_dir($path) ? $this->removeDirectory($path) : unlink($path);
        }

        rmdir($directory);
    }
}
