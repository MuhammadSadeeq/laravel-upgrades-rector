<?php

declare(strict_types=1);

namespace MuhammadSadeeq\LaravelUpgradesRector\Tests\PHPStan\Rules;

use MuhammadSadeeq\LaravelUpgradesRector\PHPStan\Rules\CarbonSignedFloatDiffAliasRule;

/** @extends Laravel11RuleTestCase<CarbonSignedFloatDiffAliasRule> */
final class CarbonSignedFloatDiffAliasRuleTest extends Laravel11RuleTestCase
{
    private const TIP = 'Use the matching diffIn*($date, true) method, or diffInUTC*($date, true) for Real methods.';

    protected function getRule(): CarbonSignedFloatDiffAliasRule
    {
        return new CarbonSignedFloatDiffAliasRule;
    }

    public function test_aliases_without_an_absolute_argument_are_reported(): void
    {
        $message = '%s() returns a signed value in Carbon 3; Carbon 2 returned an absolute value by default.';

        $this->analyse([__DIR__.'/Fixture/carbon-float-diff-alias.php'], [
            [sprintf($message, 'floatDiffInDays'), 8, self::TIP],
            [sprintf($message, 'floatDiffInRealHours'), 9, self::TIP],
            [sprintf($message, 'diffInRealMinutes'), 10, self::TIP],
            [sprintf($message, 'floatDiffInSeconds'), 11, self::TIP],
        ]);
    }

    public function test_explicit_absolute_arguments_and_other_receivers_are_safe(): void
    {
        $this->analyse([__DIR__.'/Fixture/carbon-float-diff-alias-safe.php'], []);
    }
}
