<?php

declare(strict_types=1);

namespace MuhammadSadeeq\LaravelUpgradesRector\PHPStan\Rules;

use MuhammadSadeeq\LaravelUpgradesRector\PHPStan\GlobalScopeRemovalFinder;
use PhpParser\Node;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Stmt\ClassMethod;
use PHPStan\Analyser\Scope;
use PHPStan\Node\InClassMethodNode;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * Laravel 13: calling a local scope that removes a global scope inside a
 * nested where closure now affects the whole query. Such call sites cannot be
 * resolved reliably, so the scope itself is reported for manual review.
 *
 * @implements Rule<InClassMethodNode>
 */
final class LocalScopeRemovesGlobalScopeRule implements Rule
{
    public function getNodeType(): string
    {
        return InClassMethodNode::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        $method = $node->getOriginalNode();

        if (! $node->getClassReflection()->is('Illuminate\\Database\\Eloquent\\Model')
            || ! $this->isLocalScope($method)) {
            return [];
        }

        $parameter = $method->params[0]->var ?? null;

        if (! $parameter instanceof Variable || ! is_string($parameter->name)
            || ! GlobalScopeRemovalFinder::removesScope($method->stmts ?? [], [$parameter->name])) {
            return [];
        }

        return [
            RuleErrorBuilder::message(sprintf(
                'Local scope %s() removes a global scope, which Laravel 13 applies to the whole query when called inside a nested where closure.',
                $method->name->toString(),
            ))->identifier('laravelUpgrade.localScopeRemovesGlobalScope')
                ->tip('Review calls to this scope inside where(), orWhere(), whereNot() and orWhereNot() closures.')
                ->metadata(['confidence' => 'low'])
                ->build(),
        ];
    }

    private function isLocalScope(ClassMethod $method): bool
    {
        if (preg_match('/^scope[A-Z0-9_]/', $method->name->toString()) === 1) {
            return true;
        }

        foreach ($method->attrGroups as $group) {
            foreach ($group->attrs as $attribute) {
                if ($attribute->name->toString() === 'Illuminate\\Database\\Eloquent\\Attributes\\Scope') {
                    return true;
                }
            }
        }

        return false;
    }
}
