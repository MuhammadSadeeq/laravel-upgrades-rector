<?php

declare(strict_types=1);

namespace MuhammadSadeeq\LaravelUpgradesRector\Tests\PHPStan\Rules;

use MuhammadSadeeq\LaravelUpgradesRector\PHPStan\Rules\CarbonUnitValueRule;

/** @extends Laravel11RuleTestCase<CarbonUnitValueRule> */
final class CarbonUnitValueRuleTest extends Laravel11RuleTestCase
{
    protected function getRule(): CarbonUnitValueRule
    {
        return new CarbonUnitValueRule;
    }

    public function test_numeric_strings_and_decimals_are_reported(): void
    {
        $string = '%s() throws a TypeError for a numeric string in Carbon 3.';
        $stringTip = 'Cast the value with (int) before passing it.';
        $decimal = '%s() applies the fraction of a decimal value in Carbon 3; Carbon 2 truncated it.';
        $decimalTip = 'Cast the value with (int) to keep the previous result.';

        $this->analyse([__DIR__.'/Fixture/carbon-unit-value.php'], [
            [sprintf($string, 'addDays'), 8, $stringTip],
            [sprintf($string, 'addMonthsNoOverflow'), 9, $stringTip],
            [sprintf($string, 'setYear'), 10, $stringTip],
            [sprintf($string, 'month'), 11, $stringTip],
            [sprintf($decimal, 'addDays'), 12, $decimalTip],
            [sprintf($decimal, 'subHours'), 13, $decimalTip],
            [sprintf($decimal, 'addWeek'), 14, $decimalTip],
        ]);
    }

    public function test_whole_numbers_tolerated_methods_and_other_receivers_are_safe(): void
    {
        $this->analyse([__DIR__.'/Fixture/carbon-unit-value-safe.php'], []);
    }
}
