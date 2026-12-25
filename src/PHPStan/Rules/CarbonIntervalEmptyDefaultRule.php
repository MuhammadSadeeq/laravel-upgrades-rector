<?php

declare(strict_types=1);

namespace MuhammadSadeeq\LaravelUpgradesRector\PHPStan\Rules;

use PhpParser\Node;
use PhpParser\Node\Expr\CallLike;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use PHPStan\Type\ObjectType;

/**
 * Carbon 3: new CarbonInterval() and CarbonInterval::create() without
 * arguments give an empty interval. Carbon 2 gave a one year interval.
 *
 * @implements Rule<CallLike>
 */
final class CarbonIntervalEmptyDefaultRule implements Rule
{
    public function getNodeType(): string
    {
        return CallLike::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        if (! $node instanceof New_ && ! $node instanceof StaticCall) {
            return [];
        }

        if ($node instanceof StaticCall
            && (! $node->name instanceof Identifier || $node->name->toLowerString() !== 'create')) {
            return [];
        }

        if (! $node->class instanceof Name
            || $node->isFirstClassCallable()
            || $node->getArgs() !== []) {
            return [];
        }

        $class = new ObjectType($scope->resolveName($node->class));

        if (! (new ObjectType('Carbon\CarbonInterval'))->isSuperTypeOf($class)->yes()) {
            return [];
        }

        return [
            RuleErrorBuilder::message(
                'A CarbonInterval created without arguments is empty in Carbon 3; it was one year in Carbon 2.'
            )->identifier('laravelUpgrade.carbonIntervalEmptyDefault')
                ->tip('Pass the duration explicitly, for example CarbonInterval::year(), if one year was intended.')
                ->build(),
        ];
    }
}
