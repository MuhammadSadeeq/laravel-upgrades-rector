<?php

declare(strict_types=1);

namespace MuhammadSadeeq\LaravelUpgradesRector\Tests\PHPStan\Rules;

use MuhammadSadeeq\LaravelUpgradesRector\PHPStan\Rules\CarbonIntervalEmptyDefaultRule;

/** @extends Laravel11RuleTestCase<CarbonIntervalEmptyDefaultRule> */
final class CarbonIntervalEmptyDefaultRuleTest extends Laravel11RuleTestCase
{
    private const MESSAGE = 'A CarbonInterval created without arguments is empty in Carbon 3; it was one year in Carbon 2.';

    private const TIP = 'Pass the duration explicitly, for example CarbonInterval::year(), if one year was intended.';

    protected function getRule(): CarbonIntervalEmptyDefaultRule
    {
        return new CarbonIntervalEmptyDefaultRule;
    }

    public function test_argumentless_intervals_are_reported(): void
    {
        $this->analyse([__DIR__.'/Fixture/carbon-interval-empty.php'], array_map(
            static fn (int $line): array => [self::MESSAGE, $line, self::TIP],
            [7, 8, 9],
        ));
    }

    public function test_explicit_durations_and_other_intervals_are_safe(): void
    {
        $this->analyse([__DIR__.'/Fixture/carbon-interval-empty-safe.php'], []);
    }
}
