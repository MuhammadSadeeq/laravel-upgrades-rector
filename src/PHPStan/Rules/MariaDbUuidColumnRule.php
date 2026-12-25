<?php

declare(strict_types=1);

namespace MuhammadSadeeq\LaravelUpgradesRector\PHPStan\Rules;

use PhpParser\Node;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Identifier;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use PHPStan\Type\ObjectType;

/**
 * Laravel 11: the MariaDB driver creates native UUID columns for uuid().
 * Flags uuid() calls on Blueprint receivers when the configured database
 * drivers include MariaDB, since the generated column type differs from MySQL.
 */
/**
 * @implements Rule<MethodCall>
 */
final class MariaDbUuidColumnRule implements Rule
{
    /**
     * @param  list<string>  $databaseDrivers
     */
    public function __construct(private readonly array $databaseDrivers = []) {}

    public function getNodeType(): string
    {
        return MethodCall::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        if (! $node->name instanceof Identifier || $node->name->toLowerString() !== 'uuid') {
            return [];
        }

        $type = $scope->getType($node->var);

        if (! (new ObjectType('Illuminate\Database\Schema\Blueprint'))->isSuperTypeOf($type)->yes()) {
            return [];
        }

        if (! $this->usesMariaDb()) {
            return [];
        }

        return [
            RuleErrorBuilder::message(
                'The new MariaDB driver creates native UUID columns for uuid(); the column type differs from MySQL.'
            )->identifier('laravelUpgrade.mariaDbUuidColumn')
                ->tip('Use char(36) instead when using the mariadb driver and needing the previous behaviour.')
                ->build(),
        ];
    }

    private function usesMariaDb(): bool
    {
        foreach ($this->databaseDrivers as $driver) {
            if (is_string($driver) && strtolower(trim($driver)) === 'mariadb') {
                return true;
            }
        }

        return false;
    }
}
