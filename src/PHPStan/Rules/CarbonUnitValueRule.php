<?php

declare(strict_types=1);

namespace MuhammadSadeeq\LaravelUpgradesRector\PHPStan\Rules;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\BinaryOp\Div;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\IdentifierRuleError;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use PHPStan\Type\ObjectType;
use PHPStan\Type\Type;
use PHPStan\Type\TypeCombinator;

/**
 * Carbon 3 changed how two kinds of unit values behave: numeric strings throw
 * a TypeError in add*() methods and unit setters, and the fraction of a
 * decimal is applied instead of truncated for weeks and smaller units. The
 * sub*() methods still accept numeric strings.
 *
 * @implements Rule<MethodCall>
 */
final class CarbonUnitValueRule implements Rule
{
    private const STRING_REJECTING_METHODS = '/^(add(microsecond|second|minute|hour|day|week|weekday|month|year)s?((no|with|without|withno)overflow)?|(set)?(year|month|day|hour|minute|second))$/i';

    private const FRACTION_APPLYING_METHODS = '/^(add|sub)(millisecond|second|minute|hour|day|weekday|week)s?$/i';

    /** @var list<string> Functions that return a float without a fraction. */
    private const WHOLE_NUMBER_FUNCTIONS = ['floor', 'ceil', 'round'];

    public function getNodeType(): string
    {
        return MethodCall::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        if (! $node->name instanceof Identifier || $node->isFirstClassCallable()) {
            return [];
        }

        $method = $node->name->toString();
        $rejectsStrings = preg_match(self::STRING_REJECTING_METHODS, $method) === 1;
        $appliesFractions = preg_match(self::FRACTION_APPLYING_METHODS, $method) === 1;
        $argument = $node->getArgs()[0] ?? null;

        if ($argument === null || $argument->unpack || (! $rejectsStrings && ! $appliesFractions)) {
            return [];
        }

        $receiver = TypeCombinator::removeNull($scope->getType($node->var));

        if (! (new ObjectType('Carbon\CarbonInterface'))->isSuperTypeOf($receiver)->yes()) {
            return [];
        }

        $value = $scope->getType($argument->value);

        if ($rejectsStrings && $value->isString()->yes()) {
            return $this->numericStringErrors($method, $value);
        }

        if ($appliesFractions) {
            return $this->decimalErrors($method, $argument->value, $value);
        }

        return [];
    }

    /** @return list<IdentifierRuleError> */
    private function numericStringErrors(string $method, Type $value): array
    {
        $numeric = $value->isNumericString();

        if ($numeric->no()) {
            return [];
        }

        return [
            RuleErrorBuilder::message(sprintf('%s() throws a TypeError for a numeric string in Carbon 3.', $method))
                ->identifier('laravelUpgrade.carbonNumericString')
                ->tip('Cast the value with (int) before passing it.')
                ->metadata(['confidence' => $numeric->yes() ? 'high' : 'medium'])
                ->build(),
        ];
    }

    /** @return list<IdentifierRuleError> */
    private function decimalErrors(string $method, Expr $expression, Type $value): array
    {
        if ($this->isWholeNumber($expression, $value)) {
            return [];
        }

        $isFloat = $value->isFloat()->yes();

        if (! $isFloat && ! $expression instanceof Div) {
            return [];
        }

        return [
            RuleErrorBuilder::message(sprintf(
                '%s() applies the fraction of a decimal value in Carbon 3; Carbon 2 truncated it.',
                $method,
            ))->identifier('laravelUpgrade.carbonDecimalUnit')
                ->tip('Cast the value with (int) to keep the previous result.')
                ->metadata(['confidence' => $isFloat ? 'high' : 'medium'])
                ->build(),
        ];
    }

    private function isWholeNumber(Expr $expression, Type $value): bool
    {
        if ($value->isInteger()->yes()) {
            return true;
        }

        if ($expression instanceof FuncCall && $expression->name instanceof Name
            && in_array($expression->name->toLowerString(), self::WHOLE_NUMBER_FUNCTIONS, true)
            && count($expression->args) === 1) {
            return true;
        }

        $constants = $value->getConstantScalarValues();

        foreach ($constants as $constant) {
            if (! is_float($constant) || floor($constant) !== $constant) {
                return false;
            }
        }

        return $constants !== [];
    }
}
