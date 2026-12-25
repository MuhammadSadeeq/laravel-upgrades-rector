<?php

declare(strict_types=1);

namespace MuhammadSadeeq\LaravelUpgradesRector\Tests\PHPStan\Rules;

use MuhammadSadeeq\LaravelUpgradesRector\PHPStan\Rules\LocalScopeRemovesGlobalScopeRule;

/** @extends Laravel13RuleTestCase<LocalScopeRemovesGlobalScopeRule> */
final class LocalScopeRemovesGlobalScopeRuleTest extends Laravel13RuleTestCase
{
    private const TIP = 'Review calls to this scope inside where(), orWhere(), whereNot() and orWhereNot() closures.';

    protected function getRule(): LocalScopeRemovesGlobalScopeRule
    {
        return new LocalScopeRemovesGlobalScopeRule;
    }

    public function test_only_local_scopes_on_models_that_remove_global_scopes_are_reported(): void
    {
        $message = 'Local scope %s() removes a global scope, which Laravel 13 applies to the whole query when called inside a nested where closure.';

        $this->analyse([__DIR__.'/Fixture/local-scope-removal.php'], [
            [sprintf($message, 'scopeArchived'), 9, self::TIP],
            [sprintf($message, 'everything'), 14, self::TIP],
        ]);
    }
}
