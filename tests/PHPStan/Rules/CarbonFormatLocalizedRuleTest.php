<?php

declare(strict_types=1);

namespace MuhammadSadeeq\LaravelUpgradesRector\Tests\PHPStan\Rules;

use MuhammadSadeeq\LaravelUpgradesRector\PHPStan\Rules\CarbonFormatLocalizedRule;

/** @extends Laravel11RuleTestCase<CarbonFormatLocalizedRule> */
final class CarbonFormatLocalizedRuleTest extends Laravel11RuleTestCase
{
    protected function getRule(): CarbonFormatLocalizedRule
    {
        return new CarbonFormatLocalizedRule;
    }

    public function test_unsupported_strftime_tokens_are_reported_at_the_call_site(): void
    {
        $this->analyse([__DIR__.'/Fixture/carbon-format-localized-unsupported.php'], [
            [
                'formatLocalized() contains unsupported strftime token(s) %% and cannot be safely converted to isoFormat() for Carbon 3.',
                9,
                'Rewrite this format manually for Carbon 3; do not replace unsupported tokens mechanically because that can change output.',
            ],
            [
                'formatLocalized() contains unsupported strftime token(s) %U and cannot be safely converted to isoFormat() for Carbon 3.',
                10,
                'Rewrite this format manually for Carbon 3; do not replace unsupported tokens mechanically because that can change output.',
            ],
            [
                'formatLocalized() contains unsupported strftime token(s) %W and cannot be safely converted to isoFormat() for Carbon 3.',
                11,
                'Rewrite this format manually for Carbon 3; do not replace unsupported tokens mechanically because that can change output.',
            ],
            [
                'formatLocalized() contains unsupported strftime token(s) %c and cannot be safely converted to isoFormat() for Carbon 3.',
                12,
                'Rewrite this format manually for Carbon 3; do not replace unsupported tokens mechanically because that can change output.',
            ],
            [
                'formatLocalized() contains unsupported strftime token(s) %x and cannot be safely converted to isoFormat() for Carbon 3.',
                13,
                'Rewrite this format manually for Carbon 3; do not replace unsupported tokens mechanically because that can change output.',
            ],
            [
                'formatLocalized() contains unsupported strftime token(s) %X and cannot be safely converted to isoFormat() for Carbon 3.',
                14,
                'Rewrite this format manually for Carbon 3; do not replace unsupported tokens mechanically because that can change output.',
            ],
        ]);
    }

    public function test_supported_literal_formats_need_no_advisory(): void
    {
        $this->analyse([__DIR__.'/Fixture/carbon-format-localized-valid.php'], []);
    }

    public function test_dynamic_formats_are_reported_for_manual_conversion(): void
    {
        $this->analyse([__DIR__.'/Fixture/carbon-format-localized-dynamic.php'], [[
            'formatLocalized() uses a non-literal format that cannot be safely converted to isoFormat() for Carbon 3.',
            9,
            'Rewrite the format manually for Carbon 3; preserve the intended locale-aware output instead of renaming the call.',
        ]]);
    }

    public function test_non_carbon_format_localized_methods_are_not_reported(): void
    {
        $this->analyse([__DIR__.'/Fixture/carbon-format-localized-receiver.php'], []);
    }
}
