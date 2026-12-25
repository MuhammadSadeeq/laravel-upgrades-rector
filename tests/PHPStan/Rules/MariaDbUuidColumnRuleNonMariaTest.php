<?php

declare(strict_types=1);

namespace MuhammadSadeeq\LaravelUpgradesRector\Tests\PHPStan\Rules;

use MuhammadSadeeq\LaravelUpgradesRector\PHPStan\Rules\MariaDbUuidColumnRule;

/** @extends Laravel11RuleTestCase<MariaDbUuidColumnRule> */
final class MariaDbUuidColumnRuleNonMariaTest extends Laravel11RuleTestCase
{
    protected function getRule(): MariaDbUuidColumnRule
    {
        return new MariaDbUuidColumnRule(['mysql', 'sqlite', 'pgsql']);
    }

    public function test_non_maria_database_drivers_do_not_report_blueprint_uuid(): void
    {
        $this->analyse([__DIR__.'/Fixture/mariadb-uuid-positive.php'], []);
    }
}
