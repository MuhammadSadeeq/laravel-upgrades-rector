<?php

declare(strict_types=1);

namespace MuhammadSadeeq\LaravelUpgradesRector\PHPStan\Rules;

use MuhammadSadeeq\LaravelUpgradesRector\PHPStan\GlobalScopeRemovalFinder;
use PhpParser\Node;
use PhpParser\Node\Expr\ArrowFunction;
use PhpParser\Node\Expr\CallLike;
use PhpParser\Node\Expr\Closure;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use PHPStan\Type\ObjectType;
use PHPStan\Type\Type;
use PHPStan\Type\TypeCombinator;

/**
 * Laravel 13: a global scope removed inside a nested where closure is removed
 * from the whole query. Earlier releases still applied it to the outer query,
 * so these queries can now return rows they used to exclude.
 *
 * @implements Rule<CallLike>
 */
final class NestedWhereGlobalScopeRemovalRule implements Rule
{
    /** @var list<string> */
    private const NESTING_METHODS = ['where', 'orwhere', 'wherenot', 'orwherenot', 'firstwhere'];

    /** @var list<string> */
    private const ELOQUENT_CLASSES = [
        'Illuminate\\Database\\Eloquent\\Builder',
        'Illuminate\\Database\\Eloquent\\Relations\\Relation',
        'Illuminate\\Database\\Eloquent\\Model',
    ];

    public function getNodeType(): string
    {
        return CallLike::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        if ((! $node instanceof MethodCall && ! $node instanceof StaticCall)
            || ! $node->name instanceof Identifier
            || ! in_array($node->name->toLowerString(), self::NESTING_METHODS, true)
            || $node->isFirstClassCallable()
            || count($node->getArgs()) !== 1) {
            return [];
        }

        $callback = $node->getArgs()[0]->value;

        if (! $callback instanceof Closure && ! $callback instanceof ArrowFunction) {
            return [];
        }

        $parameter = $callback->params[0]->var ?? null;

        if (! $parameter instanceof Variable || ! is_string($parameter->name)
            || ! GlobalScopeRemovalFinder::removesScope($callback->getStmts(), [$parameter->name])) {
            return [];
        }

        $confidence = $this->confidence($this->receiverType($node, $scope));

        if ($confidence === null) {
            return [];
        }

        return [
            RuleErrorBuilder::message(
                'A global scope removed inside a nested where closure is removed from the whole query in Laravel 13.'
            )->identifier('laravelUpgrade.nestedWhereGlobalScope')
                ->tip('The outer query can now return rows the scope excluded. Move the removal to the outer builder if that is intended, otherwise delete it.')
                ->metadata(['confidence' => $confidence])
                ->build(),
        ];
    }

    private function receiverType(MethodCall|StaticCall $call, Scope $scope): Type
    {
        if ($call instanceof MethodCall) {
            return TypeCombinator::removeNull($scope->getType($call->var));
        }

        return $call->class instanceof Name
            ? new ObjectType($scope->resolveName($call->class))
            : $scope->getType($call->class)->getObjectTypeOrClassStringObjectType();
    }

    /**
     * Returns null for receivers that are certainly not Eloquent. Unresolved
     * receivers are still reported, because the removal methods are Eloquent's.
     */
    private function confidence(Type $receiver): ?string
    {
        $certainlyNot = true;

        foreach (self::ELOQUENT_CLASSES as $class) {
            $match = (new ObjectType($class))->isSuperTypeOf($receiver);

            if ($match->yes()) {
                return 'high';
            }

            $certainlyNot = $certainlyNot && $match->no();
        }

        return $certainlyNot ? null : 'medium';
    }
}
