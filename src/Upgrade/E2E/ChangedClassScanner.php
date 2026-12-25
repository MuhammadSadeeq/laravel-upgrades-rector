<?php

declare(strict_types=1);

namespace MuhammadSadeeq\LaravelUpgradesRector\Upgrade\E2E;

/** Extracts declared PHP classes without treating usages such as Foo::class as declarations. */
final class ChangedClassScanner
{
    /** @return list<string> */
    public static function scan(string $contents): array
    {
        $classes = [];
        $namespace = '';
        $tokens = token_get_all($contents);

        for ($index = 0, $count = count($tokens); $index < $count; $index++) {
            $token = $tokens[$index];

            if (! is_array($token)) {
                continue;
            }

            if ($token[0] === T_NAMESPACE) {
                [$namespace, $index] = self::parseNamespace($tokens, $index + 1);

                continue;
            }

            if (! in_array($token[0], [T_CLASS, T_INTERFACE, T_TRAIT, T_ENUM], true)
                || self::previousSignificantToken($tokens, $index) === T_NEW
                || self::previousSignificantToken($tokens, $index) === T_DOUBLE_COLON) {
                continue;
            }

            $nameToken = self::nextSignificantToken($tokens, $index + 1);

            if (! is_array($nameToken)
                || ! in_array($nameToken[0], [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED], true)) {
                continue;
            }

            $name = ltrim($nameToken[1], '\\');
            $classes[] = $namespace !== '' ? $namespace.'\\'.$name : $name;
        }

        $classes = array_values(array_unique($classes));
        sort($classes);

        return $classes;
    }

    /** @param list<array{0: int, 1: string, 2: int}|string> $tokens
     * @return array{0: string, 1: int}
     */
    private static function parseNamespace(array $tokens, int $start): array
    {
        $parts = [];
        $index = $start;
        $count = count($tokens);

        for (; $index < $count; $index++) {
            $token = $tokens[$index];

            if ($token === ';' || $token === '{') {
                return [ltrim(implode('', $parts), '\\'), $index];
            }

            if (! is_array($token)) {
                continue;
            }

            if (in_array($token[0], [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED], true)
                || $token[1] === '\\') {
                $parts[] = $token[1];
            }
        }

        return [ltrim(implode('', $parts), '\\'), $index];
    }

    /** @param list<array{0: int, 1: string, 2: int}|string> $tokens */
    private static function previousSignificantToken(array $tokens, int $index): ?int
    {
        for ($index--; $index >= 0; $index--) {
            $token = $tokens[$index];

            if (is_array($token)) {
                if (in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                    continue;
                }

                return $token[0];
            }

            if ($token === '::') {
                return T_DOUBLE_COLON;
            }

            return null;
        }

        return null;
    }

    /**
     * @param  list<array{0: int, 1: string, 2: int}|string>  $tokens
     * @return array{0: int, 1: string, 2: int}|string|null
     */
    private static function nextSignificantToken(array $tokens, int $index): array|string|null
    {
        $count = count($tokens);

        for (; $index < $count; $index++) {
            $token = $tokens[$index];

            if (is_array($token) && in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }

            return $token;
        }

        return null;
    }
}
