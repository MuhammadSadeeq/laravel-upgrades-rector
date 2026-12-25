<?php

declare(strict_types=1);

namespace MuhammadSadeeq\LaravelUpgradesRector\Tests\PHPStan\Rules;

use MuhammadSadeeq\LaravelUpgradesRector\PHPStan\Rules\MariaDbUuidColumnRule;

/** @extends Laravel11RuleTestCase<MariaDbUuidColumnRule> */
final class MariaDbUuidColumnRuleUnknownTest extends Laravel11RuleTestCase
{
    protected function getRule(): MariaDbUuidColumnRule
    {
        return new MariaDbUuidColumnRule;
    }

    public function test_empty_database_driver_context_is_conservative(): void
    {
        $this->analyse([__DIR__.'/Fixture/mariadb-uuid-positive.php'], []);
    }
}
