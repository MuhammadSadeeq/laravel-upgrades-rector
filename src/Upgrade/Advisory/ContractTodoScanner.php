<?php

declare(strict_types=1);

namespace MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Advisory;

use MuhammadSadeeq\LaravelUpgradesRector\Rector\Shared\ContractMethodSpec;
use MuhammadSadeeq\LaravelUpgradesRector\Rector\Shared\ContractSpecLoader;
use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Report\Finding;
use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Report\FindingCollector;
use PhpParser\Error;
use PhpParser\Node;
use PhpParser\Node\Expr\ArrowFunction;
use PhpParser\Node\Expr\Closure;
use PhpParser\Node\Expr\ConstFetch;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Expr\Throw_;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar\LNumber;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt\Class_;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Expression;
use PhpParser\Node\Stmt\Function_;
use PhpParser\Node\Stmt\Namespace_;
use PhpParser\Node\Stmt\Nop;
use PhpParser\Node\Stmt\Return_;
use PhpParser\NodeFinder;
use PhpParser\ParserFactory;
use RecursiveCallbackFilterIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Finds contract methods which still contain the exact TODO marker emitted by
 * ImplementMissingInterfaceMethodsRector. A marker is only actionable when it
 * belongs to a method whose name and marker come from the corresponding
 * contract specification, which keeps ordinary user TODO comments out of
 * upgrade reports.
 */
final class ContractTodoScanner
{
    private const RULE_ID = 'laravelUpgrade.contractTodo';

    /** @var array<string, true> */
    private const EXCLUDED_DIRECTORIES = [
        '.git' => true,
        '.laravel-upgrade' => true,
        'artifacts' => true,
        'build' => true,
        'node_modules' => true,
        'storage' => true,
        'vendor' => true,
    ];

    /**
     * Scan project-contained PHP sources for generated contract markers.
     */
    public function scan(string $projectDirectory, int $laravelMajor, FindingCollector $collector): void
    {
        $projectPath = realpath($projectDirectory);

        if ($projectPath === false) {
            return;
        }

        $specs = $this->specsForMajor($laravelMajor);

        if ($specs === []) {
            return;
        }

        $parser = (new ParserFactory)->createForNewestSupportedVersion();

        foreach ($this->phpFiles($projectPath) as $file) {
            $source = @file_get_contents($file);

            if (! is_string($source)) {
                continue;
            }

            try {
                $ast = $parser->parse($source);
            } catch (Error) {
                // PHPStan will report syntax errors separately. Advisory
                // scanning should remain useful for every parseable file.
                continue;
            }

            if ($ast === null) {
                continue;
            }

            $nodeFinder = new NodeFinder;

            foreach ($ast as $statement) {
                if ($statement instanceof Namespace_) {
                    $this->scanNamespace($statement, $specs, $projectPath, $file, $collector);
                } else {
                    foreach ($nodeFinder->findInstanceOf([$statement], Class_::class) as $class) {
                        if ($class instanceof Class_) {
                            $this->scanClass($class, '', $specs, $projectPath, $file, $collector);
                        }
                    }
                }
            }
        }
    }

    /**
     * @return list<array{major: int, spec: ContractMethodSpec}>
     */
    private function specsForMajor(int $laravelMajor): array
    {
        $resourceDirectory = dirname(__DIR__, 3).'/resources/contracts';
        $files = glob($resourceDirectory.'/laravel-*.php') ?: [];
        sort($files);
        $specs = [];

        foreach ($files as $file) {
            if (preg_match('/laravel-(\d+)\.php$/', $file, $matches) !== 1) {
                continue;
            }

            $major = (int) $matches[1];

            if ($major > $laravelMajor) {
                continue;
            }

            foreach (ContractSpecLoader::forMajor($major) as $spec) {
                $specs[] = ['major' => $major, 'spec' => $spec];
            }
        }

        return $specs;
    }

    /**
     * @return list<string>
     */
    private function phpFiles(string $projectPath): array
    {
        $directory = new RecursiveDirectoryIterator($projectPath, \FilesystemIterator::SKIP_DOTS);
        $filter = new RecursiveCallbackFilterIterator(
            $directory,
            function (SplFileInfo $current) use ($projectPath): bool {
                if ($current->isLink()) {
                    return false;
                }

                if ($current->isDir() && isset(self::EXCLUDED_DIRECTORIES[$current->getFilename()])) {
                    return false;
                }

                $realPath = realpath($current->getPathname());

                return $realPath !== false && $this->isWithin($projectPath, $realPath);
            },
        );
        $iterator = new RecursiveIteratorIterator($filter);
        $files = [];

        foreach ($iterator as $fileInfo) {
            if (! $fileInfo instanceof SplFileInfo || ! $fileInfo->isFile()) {
                continue;
            }

            if (strtolower($fileInfo->getExtension()) !== 'php') {
                continue;
            }

            $realPath = realpath($fileInfo->getPathname());

            if ($realPath !== false && $this->isWithin($projectPath, $realPath)) {
                $files[] = $realPath;
            }
        }

        sort($files);

        return array_values(array_unique($files));
    }

    /**
     * @param  list<array{major: int, spec: ContractMethodSpec}>  $specs
     */
    private function scanNamespace(
        Namespace_ $namespace,
        array $specs,
        string $projectPath,
        string $file,
        FindingCollector $collector,
    ): void {
        $namespaceName = $namespace->name?->toString() ?? '';
        $nodeFinder = new NodeFinder;

        foreach ($nodeFinder->findInstanceOf($namespace->stmts, Class_::class) as $class) {
            if ($class instanceof Class_) {
                $this->scanClass($class, $namespaceName, $specs, $projectPath, $file, $collector);
            }
        }
    }

    /**
     * @param  list<array{major: int, spec: ContractMethodSpec}>  $specs
     */
    private function scanClass(
        Class_ $class,
        string $namespace,
        array $specs,
        string $projectPath,
        string $file,
        FindingCollector $collector,
    ): void {
        if ($class->isAnonymous() || $class->name === null) {
            return;
        }

        foreach ($class->getMethods() as $method) {
            $seenMarkers = [];

            foreach ($specs as $entry) {
                $major = $entry['major'];
                $spec = $entry['spec'];

                if ($method->name->toString() !== $spec->method) {
                    continue;
                }

                $marker = $this->matchingMarker($method, $major, $spec);

                if ($marker === null) {
                    continue;
                }

                $markerKey = $major."\0".$method->name->toString()."\0".$marker;

                if (isset($seenMarkers[$markerKey])) {
                    continue;
                }

                $seenMarkers[$markerKey] = true;

                $relativeFile = $this->relativePath($projectPath, $file);
                $className = $namespace === ''
                    ? $class->name->toString()
                    : $namespace.'\\'.$class->name->toString();
                $summary = $this->bodySummary($method, $major, $spec, $marker);
                $location = $className.'::'.$spec->method.'()';
                $contracts = [];

                foreach ($specs as $candidate) {
                    if ($candidate['major'] !== $major || $candidate['spec']->method !== $spec->method
                        || $this->matchingMarker($method, $major, $candidate['spec']) !== $marker) {
                        continue;
                    }

                    $contracts[] = $candidate['spec']->interface.'::'.$spec->method.'()';
                }

                $contracts = array_values(array_unique($contracts));
                $contractList = implode(', ', $contracts);

                $collector->add(
                    ruleId: self::RULE_ID,
                    severity: Finding::SEVERITY_HIGH,
                    laravelVersion: $major,
                    file: $relativeFile,
                    line: max(1, $method->getStartLine()),
                    message: sprintf(
                        'Generated Laravel %d contract TODO remains in %s for %s (%s).',
                        $major,
                        $location,
                        $contractList,
                        $summary,
                    ),
                    action: sprintf(
                        'Implement %s in %s and remove the generated Laravel %d TODO marker after verifying the Laravel %d contract behavior.',
                        $spec->method.'()',
                        $location,
                        $major,
                        $major,
                    ),
                    guideUrl: 'https://laravel.com/docs/'.$major.'.x/upgrade',
                    requiresAction: true,
                );
            }
        }
    }

    private function matchingMarker(ClassMethod $method, int $laravelMajor, ContractMethodSpec $spec): ?string
    {
        $markers = [sprintf('// TODO: Laravel %d — %s', $laravelMajor, $spec->todo)];

        if ($spec->todoEloquent !== null) {
            $markers[] = sprintf('// TODO: Laravel %d — %s', $laravelMajor, $spec->todoEloquent);
        }

        return $this->findMarker($method, $markers);
    }

    /** @param list<string> $markers */
    private function findMarker(Node $node, array $markers): ?string
    {
        foreach ($node->getComments() as $comment) {
            $text = trim($comment->getText());

            if (in_array($text, $markers, true)) {
                return $text;
            }
        }

        foreach ($node->getSubNodeNames() as $subNodeName) {
            $value = $node->{$subNodeName};

            if ($value instanceof Node) {
                if ($this->isNestedExecutionBoundary($value)) {
                    continue;
                }

                $marker = $this->findMarker($value, $markers);

                if ($marker !== null) {
                    return $marker;
                }
            } elseif (is_array($value)) {
                foreach ($value as $child) {
                    if (! $child instanceof Node) {
                        continue;
                    }

                    if ($this->isNestedExecutionBoundary($child)) {
                        continue;
                    }

                    $marker = $this->findMarker($child, $markers);

                    if ($marker !== null) {
                        return $marker;
                    }
                }
            }
        }

        return null;
    }

    private function isNestedExecutionBoundary(Node $node): bool
    {
        return $node instanceof Class_
            || $node instanceof Closure
            || $node instanceof ArrowFunction
            || $node instanceof Function_;
    }

    private function bodySummary(ClassMethod $method, int $major, ContractMethodSpec $spec, string $marker): string
    {
        $eloquentMarker = $spec->todoEloquent !== null
            && $marker === sprintf('// TODO: Laravel %d — %s', $major, $spec->todoEloquent);

        if ($eloquentMarker || str_contains($spec->todo, 'adjust this default')) {
            return 'review the generated default behavior';
        }

        $statements = array_values(array_filter(
            $method->stmts ?? [],
            static fn (Node $statement): bool => ! $statement instanceof Nop,
        ));

        if ($statements === []) {
            return 'empty method body';
        }

        if (count($statements) === 1 && $statements[0] instanceof Return_) {
            $expression = $statements[0]->expr;

            if ($expression === null) {
                return 'returns no value';
            }

            if ($expression instanceof LNumber && $expression->value === 0) {
                return 'dummy return value 0';
            }

            if ($expression instanceof ConstFetch && in_array(strtolower($expression->name->toString()), ['null', 'false'], true)) {
                return 'dummy return value '.$expression->name->toString();
            }

            if ($expression instanceof String_) {
                return 'review default return value';
            }
        }

        if (count($statements) === 1 && $statements[0] instanceof Expression
            && $statements[0]->expr instanceof Throw_
            && $this->isLogicException($statements[0]->expr->expr)) {
            return 'placeholder LogicException';
        }

        return 'generated contract implementation placeholder';
    }

    private function isLogicException(?Node $expression): bool
    {
        return $expression instanceof New_ && $expression->class instanceof Name
            && $this->lastNamePart($expression->class->toString()) === 'LogicException';
    }

    private function relativePath(string $projectPath, string $file): string
    {
        $prefix = rtrim($projectPath, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR;

        if (str_starts_with($file, $prefix)) {
            return str_replace(DIRECTORY_SEPARATOR, '/', substr($file, strlen($prefix)));
        }

        return str_replace(DIRECTORY_SEPARATOR, '/', basename($file));
    }

    private function isWithin(string $root, string $path): bool
    {
        $root = rtrim($root, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR;

        return $path === rtrim($root, DIRECTORY_SEPARATOR) || str_starts_with($path, $root);
    }

    private function lastNamePart(string $name): string
    {
        $separator = strrpos($name, '\\');

        return $separator === false ? $name : substr($name, $separator + 1);
    }
}
