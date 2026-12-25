<?php

declare(strict_types=1);

namespace MuhammadSadeeq\LaravelUpgradesRector\Tests\PHPStan\Rules;

use MuhammadSadeeq\LaravelUpgradesRector\PHPStan\Rules\NestedWhereGlobalScopeRemovalRule;

/** @extends Laravel13RuleTestCase<NestedWhereGlobalScopeRemovalRule> */
final class NestedWhereGlobalScopeRemovalRuleTest extends Laravel13RuleTestCase
{
    private const MESSAGE = 'A global scope removed inside a nested where closure is removed from the whole query in Laravel 13.';

    private const TIP = 'The outer query can now return rows the scope excluded. Move the removal to the outer builder if that is intended, otherwise delete it.';

    protected function getRule(): NestedWhereGlobalScopeRemovalRule
    {
        return new NestedWhereGlobalScopeRemovalRule;
    }

    public function test_scope_removal_in_every_nesting_method_is_reported(): void
    {
        $this->analyse([__DIR__.'/Fixture/nested-where-scope-positive.php'], array_map(
            static fn (int $line): array => [self::MESSAGE, $line, self::TIP],
            [9, 13, 15, 19, 25, 29, 34],
        ));
    }

    public function test_confidence_reflects_how_well_the_receiver_is_resolved(): void
    {
        $resolved = $this->gatherAnalyserErrors([__DIR__.'/Fixture/nested-where-scope-positive.php']);
        $unresolved = $this->gatherAnalyserErrors([__DIR__.'/Fixture/nested-where-scope-unresolved.php']);

        self::assertSame('high', $resolved[0]->getMetadata()['confidence'] ?? null);
        self::assertCount(1, $unresolved);
        self::assertSame('medium', $unresolved[0]->getMetadata()['confidence'] ?? null);
    }

    public function test_outer_removal_sub_queries_and_non_eloquent_receivers_are_safe(): void
    {
        $this->analyse([__DIR__.'/Fixture/nested-where-scope-safe.php'], []);
    }
}
