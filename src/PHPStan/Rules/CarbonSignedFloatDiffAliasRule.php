<?php

declare(strict_types=1);

namespace MuhammadSadeeq\LaravelUpgradesRector\PHPStan\Rules;

use PhpParser\Node;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Identifier;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use PHPStan\Type\MixedType;
use PHPStan\Type\ObjectType;
use PHPStan\Type\TypeCombinator;

/**
 * Carbon 3: the deprecated floatDiffIn*() and diffInReal*() aliases follow the
 * signed default of diffIn*(), so they can now return negative values. The
 * diffIn*() Rector rule does not rewrite these aliases.
 *
 * @implements Rule<MethodCall>
 */
final class CarbonSignedFloatDiffAliasRule implements Rule
{
    public function getNodeType(): string
    {
        return MethodCall::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        if (! $node->name instanceof Identifier
            || preg_match('/^(floatDiffIn|diffInReal)[a-z]+$/i', $node->name->toString()) !== 1
            || $node->isFirstClassCallable()
            || $this->passesAbsolute($node)) {
            return [];
        }

        $type = TypeCombinator::removeNull($scope->getType($node->var));
        $isCarbon = (new ObjectType('Carbon\CarbonInterface'))->isSuperTypeOf($type)->yes();

        if (! $isCarbon && ! $type instanceof MixedType) {
            return [];
        }

        return [
            RuleErrorBuilder::message(sprintf(
                '%s() returns a signed value in Carbon 3; Carbon 2 returned an absolute value by default.',
                $node->name->toString(),
            ))->identifier('laravelUpgrade.carbonSignedFloatDiffAlias')
                ->tip('Use the matching diffIn*($date, true) method, or diffInUTC*($date, true) for Real methods.')
                ->metadata(['confidence' => $isCarbon ? 'high' : 'low'])
                ->build(),
        ];
    }

    private function passesAbsolute(MethodCall $call): bool
    {
        foreach ($call->getArgs() as $position => $argument) {
            if ($argument->unpack || $position === 1 || $argument->name?->toString() === 'absolute') {
                return true;
            }
        }

        return false;
    }
}
