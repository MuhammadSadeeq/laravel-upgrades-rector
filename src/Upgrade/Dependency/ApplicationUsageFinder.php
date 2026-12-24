<?php

declare(strict_types=1);

namespace MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Dependency;

use PhpParser\Error;
use PhpParser\Node;
use PhpParser\Node\Expr\Array_;
use PhpParser\Node\Name\FullyQualified;
use PhpParser\Node\Scalar\String_;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;

/**
 * Finds the application's own PHP files that use a namespace at runtime.
 *
 * Comments and imports alone are not usage, and neither is the `dbal.types`
 * entry in config/database.php, which the code step removes. A file that
 * mentions the namespace but cannot be parsed counts as usage.
 */
final class ApplicationUsageFinder
{
    private const SKIPPED_PATHS = ['.git', '.laravel-upgrade', 'bootstrap/cache', 'node_modules', 'storage', 'vendor'];

    private const IDE_HELPER_FILES = ['.phpstorm.meta.php', '_ide_helper.php', '_ide_helper_models.php'];

    /**
     * @param  string  $namespace  namespace with a trailing separator
     * @return list<string> project-relative paths of at most $limit files
     */
    public function filesUsing(string $projectDirectory, string $namespace, int $limit = 2): array
    {
        $root = realpath($projectDirectory);

        if ($root === false) {
            return [];
        }

        $files = [];

        foreach ($this->phpFiles($root) as $relative) {
            if (! $this->uses($root, $relative, $namespace)) {
                continue;
            }

            $files[] = $relative;

            if (count($files) === $limit) {
                break;
            }
        }

        return $files;
    }

    /**
     * Symlinks are not followed: their in-project targets are scanned anyway,
     * and targets outside the project are not the application's code.
     *
     * @return iterable<int, string>
     */
    private function phpFiles(string $root, string $directory = ''): iterable
    {
        $path = rtrim($root.'/'.$directory, '/');
        $entries = is_readable($path) ? scandir($path) : false;

        if ($entries === false) {
            return;
        }

        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }

            $relative = ltrim($directory.'/'.$entry, '/');
            $absolute = $root.'/'.$relative;

            if (is_link($absolute) || in_array($relative, self::SKIPPED_PATHS, true)) {
                continue;
            }

            if (is_dir($absolute)) {
                if ($entry !== 'node_modules' && ! $this->isComposerVendorDirectory($absolute)) {
                    yield from $this->phpFiles($root, $relative);
                }

                continue;
            }

            if (str_ends_with(strtolower($entry), '.php') && ! in_array($entry, self::IDE_HELPER_FILES, true)) {
                yield $relative;
            }
        }
    }

    private function isComposerVendorDirectory(string $directory): bool
    {
        return is_file($directory.'/composer/installed.json');
    }

    private function uses(string $root, string $relative, string $namespace): bool
    {
        $path = $root.'/'.$relative;
        $contents = is_readable($path) ? file_get_contents($path) : false;

        if ($contents === false || ! $this->mentions($contents, $namespace)) {
            return false;
        }

        if (str_ends_with($relative, '.blade.php')) {
            return $this->bladeUses($contents, $namespace);
        }

        try {
            $statements = (new ParserFactory)->createForNewestSupportedVersion()->parse($contents) ?? [];
            $statements = (new NodeTraverser(new NameResolver))->traverse($statements);
        } catch (Error) {
            return true;
        }

        if ($relative === 'config/database.php') {
            $this->discardDbalTypes($statements);
        }

        return (new NodeFinder)->findFirst(
            $statements,
            fn (Node $node): bool => $this->isUsage($node, $namespace),
        ) !== null;
    }

    /** A cheap filter that avoids parsing unrelated files. */
    private function mentions(string $contents, string $namespace): bool
    {
        foreach (explode('\\', trim($namespace, '\\')) as $segment) {
            if (stripos($contents, $segment) === false) {
                return false;
            }
        }

        return true;
    }

    /** Blade templates are not parseable PHP, so any uncommented mention counts. */
    private function bladeUses(string $contents, string $namespace): bool
    {
        $uncommented = preg_replace('/\{\{--.*?--\}\}/s', '', $contents) ?? $contents;

        return stripos($uncommented, $namespace) !== false;
    }

    private function isUsage(Node $node, string $namespace): bool
    {
        // NameResolver turns every referenced name into FullyQualified, but
        // leaves the names inside import statements untouched.
        if ($node instanceof FullyQualified) {
            return $this->startsWith($node->toString(), $namespace);
        }

        if (! $node instanceof String_) {
            return false;
        }

        return preg_match('/^[\\\\\w]+(::\w+)?$/', $node->value) === 1
            && $this->startsWith(ltrim($node->value, '\\'), $namespace);
    }

    private function startsWith(string $name, string $namespace): bool
    {
        return str_starts_with(strtolower($name), strtolower($namespace));
    }

    /** @param  array<Node>  $statements */
    private function discardDbalTypes(array $statements): void
    {
        foreach ((new NodeFinder)->findInstanceOf($statements, Array_::class) as $array) {
            foreach ($array->items as $item) {
                if (! $item->key instanceof String_ || $item->key->value !== 'dbal' || ! $item->value instanceof Array_) {
                    continue;
                }

                $items = [];

                foreach ($item->value->items as $dbalItem) {
                    if (! $dbalItem->key instanceof String_ || $dbalItem->key->value !== 'types') {
                        $items[] = $dbalItem;
                    }
                }

                $item->value->items = $items;
            }
        }
    }
}
