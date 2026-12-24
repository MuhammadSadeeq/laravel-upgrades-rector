<?php

declare(strict_types=1);

namespace MuhammadSadeeq\LaravelUpgradesRector\PHPStan;

use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr\ArrowFunction;
use PhpParser\Node\Expr\Closure;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\NullsafeMethodCall;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Identifier;
use PhpParser\Node\VariadicPlaceholder;

/**
 * Finds calls that remove a global scope from a given Eloquent builder
 * variable, without following relationship or sub-query closures that receive
 * a builder of their own.
 */
final class GlobalScopeRemovalFinder
{
    /** @var list<string> */
    private const REMOVAL_METHODS = [
        'withoutglobalscope', 'withoutglobalscopes', 'withoutglobalscopesexcept',
        'withtrashed', 'onlytrashed', 'withouttrashed',
    ];

    /** @var list<string> Methods whose callbacks receive the same builder. */
    private const SAME_BUILDER_CALLBACKS = ['when', 'unless', 'tap'];

    /** @var list<string> Methods that switch a chain to another builder. */
    private const OTHER_BUILDER_METHODS = ['getmodel', 'newquery', 'newmodelquery', 'clone'];

    /**
     * @param  array<mixed>|Node  $node
     * @param  list<string>  $builders  Names of the variables holding the builder.
     */
    public static function removesScope(array|Node $node, array $builders): bool
    {
        if (is_array($node)) {
            foreach ($node as $child) {
                if (($child instanceof Node || is_array($child)) && self::removesScope($child, $builders)) {
                    return true;
                }
            }

            return false;
        }

        if ($node instanceof Closure) {
            return self::removesScope($node->stmts, self::capturedBuilders($node, $builders));
        }

        if ($node instanceof ArrowFunction) {
            return self::removesScope($node->expr, array_values(array_diff($builders, self::parameterNames($node))));
        }

        if (($node instanceof MethodCall || $node instanceof NullsafeMethodCall)
            && $node->name instanceof Identifier
            && self::isCalledOnBuilder($node, $builders)) {
            $method = $node->name->toLowerString();

            if (in_array($method, self::REMOVAL_METHODS, true)) {
                return true;
            }

            if (in_array($method, self::SAME_BUILDER_CALLBACKS, true)
                && self::callbackRemovesScope($node->args, $builders)) {
                return true;
            }
        }

        foreach ($node->getSubNodeNames() as $name) {
            $child = $node->{$name};

            if (($child instanceof Node || is_array($child)) && self::removesScope($child, $builders)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<Arg|VariadicPlaceholder>  $arguments
     * @param  list<string>  $builders
     */
    private static function callbackRemovesScope(array $arguments, array $builders): bool
    {
        foreach ($arguments as $argument) {
            if (! $argument instanceof Arg) {
                continue;
            }

            $callback = $argument->value;

            if (! $callback instanceof Closure && ! $callback instanceof ArrowFunction) {
                continue;
            }

            $visible = $callback instanceof Closure
                ? self::capturedBuilders($callback, $builders)
                : $builders;

            if (self::removesScope($callback->getStmts(), [...$visible, ...array_slice(self::parameterNames($callback), 0, 1)])) {
                return true;
            }
        }

        return false;
    }

    /** @param list<string> $builders */
    private static function isCalledOnBuilder(MethodCall|NullsafeMethodCall $call, array $builders): bool
    {
        $root = $call->var;

        while ($root instanceof MethodCall || $root instanceof NullsafeMethodCall) {
            if (! $root->name instanceof Identifier
                || in_array($root->name->toLowerString(), self::OTHER_BUILDER_METHODS, true)) {
                return false;
            }

            $root = $root->var;
        }

        return $root instanceof Variable && in_array($root->name, $builders, true);
    }

    /**
     * @param  list<string>  $builders
     * @return list<string>
     */
    private static function capturedBuilders(Closure $closure, array $builders): array
    {
        $captured = [];

        foreach ($closure->uses as $use) {
            if (is_string($use->var->name) && in_array($use->var->name, $builders, true)) {
                $captured[] = $use->var->name;
            }
        }

        return $captured;
    }

    /** @return list<string> */
    private static function parameterNames(Closure|ArrowFunction $function): array
    {
        $names = [];

        foreach ($function->params as $parameter) {
            if ($parameter->var instanceof Variable && is_string($parameter->var->name)) {
                $names[] = $parameter->var->name;
            }
        }

        return $names;
    }
}
