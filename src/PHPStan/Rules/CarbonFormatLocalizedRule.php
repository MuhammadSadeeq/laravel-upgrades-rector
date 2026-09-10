<?php

declare(strict_types=1);

namespace MuhammadSadeeq\LaravelUpgradesRector\PHPStan\Rules;

use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Identifier;
use PhpParser\Node\Scalar\String_;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use PHPStan\Type\ObjectType;

/**
 * Reports formatLocalized() calls that the Carbon 3 Rector cannot convert
 * without changing their output.
 *
 * @implements Rule<MethodCall>
 */
final class CarbonFormatLocalizedRule implements Rule
{
    /**
     * Tokens understood by CarbonFormatLocalizedToIsoFormatRector.
     *
     * @var list<string>
     */
    private const CONVERTIBLE_TOKENS = [
        '%A', '%a', '%B', '%b', '%h', '%D', '%d', '%e', '%F', '%G', '%g',
        '%H', '%I', '%j', '%k', '%l', '%M', '%m', '%n', '%p', '%P', '%R',
        '%r', '%S', '%s', '%T', '%t', '%u', '%V', '%w', '%Y', '%y', '%z',
        '%Z',
    ];

    public function getNodeType(): string
    {
        return MethodCall::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        if (! $node->name instanceof Identifier || $node->name->toLowerString() !== 'formatlocalized') {
            return [];
        }

        if (! (new ObjectType('Carbon\\CarbonInterface'))->isSuperTypeOf($scope->getType($node->var))->yes()) {
            return [];
        }

        $firstArg = $node->args[0] ?? null;
        $format = $firstArg instanceof Arg && $firstArg->value instanceof String_
            ? $firstArg->value->value
            : null;
        $unsupported = $format === null ? [] : $this->unsupportedTokens($format);

        if ($format !== null && $unsupported === []) {
            return [];
        }

        if ($unsupported === []) {
            return [
                RuleErrorBuilder::message(
                    'formatLocalized() uses a non-literal format that cannot be safely converted to isoFormat() for Carbon 3.'
                )->identifier('laravelUpgrade.carbonFormatLocalized')
                    ->tip('Rewrite the format manually for Carbon 3; preserve the intended locale-aware output instead of renaming the call.')
                    ->metadata(['severity' => 'high', 'confidence' => 'high'])
                    ->build(),
            ];
        }

        return [
            RuleErrorBuilder::message(sprintf(
                'formatLocalized() contains unsupported strftime token(s) %s and cannot be safely converted to isoFormat() for Carbon 3.',
                implode(', ', $unsupported),
            ))->identifier('laravelUpgrade.carbonFormatLocalized')
                ->tip('Rewrite this format manually for Carbon 3; do not replace unsupported tokens mechanically because that can change output.')
                ->metadata(['severity' => 'high', 'confidence' => 'high'])
                ->build(),
        ];
    }

    /** @return list<string> */
    private function unsupportedTokens(string $format): array
    {
        $tokens = [];

        for ($index = 0, $length = strlen($format); $index < $length; $index++) {
            if ($format[$index] !== '%') {
                continue;
            }

            $token = $index + 1 < $length ? substr($format, $index, 2) : '%';

            if (! in_array($token, self::CONVERTIBLE_TOKENS, true) && ! in_array($token, $tokens, true)) {
                $tokens[] = $token;
            }

            $index++;
        }

        return $tokens;
    }
}
