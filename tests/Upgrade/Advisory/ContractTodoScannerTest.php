<?php

declare(strict_types=1);

namespace MuhammadSadeeq\LaravelUpgradesRector\Tests\Upgrade\Advisory;

use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Advisory\ContractTodoScanner;
use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Report\Finding;
use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Report\FindingCollector;
use PHPUnit\Framework\TestCase;

final class ContractTodoScannerTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/laravel-upgrade-contract-scan-'.bin2hex(random_bytes(6));
        mkdir($this->directory.'/app', 0777, true);
        mkdir($this->directory.'/packages/Acme/src', 0777, true);
        mkdir($this->directory.'/vendor', 0777, true);
        mkdir($this->directory.'/artifacts', 0777, true);
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->directory);
    }

    public function test_finds_generated_markers_in_namespaced_and_root_classes_with_actionable_locations(): void
    {
        file_put_contents($this->directory.'/app/ContractStubs.php', <<<'PHP'
<?php

namespace App\Contracts;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Contracts\Cache\Store as CacheStore;
use Illuminate\Contracts\Queue\Queue;
use Illuminate\Contracts\Routing\ResponseFactory;
use Illuminate\Database\ConnectionInterface;

final class EmptyStore implements CacheStore
{
    public function touch($key, $seconds)
    {
        // TODO: Laravel 13 — implement touch() to satisfy the updated contract.
    }
}

final class QueueStub implements Queue
{
    public function pendingSize($queue = null): int
    {
        // TODO: Laravel 13 — implement pendingSize() to satisfy the updated contract.
        return 0;
    }
}

final class ConnectionStub implements ConnectionInterface
{
    public function scalar($query, $bindings = [], $useReadPdo = true): mixed
    {
        // TODO: Laravel 11 — implement scalar() to satisfy the updated contract.
        return null;
    }
}

final class ResponseStub implements ResponseFactory
{
    public function eventStream(\Closure $callback, array $headers = [], mixed $endStreamWith = '</stream>'): mixed
    {
        // TODO: Laravel 13 — implement eventStream() to satisfy the updated contract.
        throw new \LogicException('eventStream() must be implemented to satisfy the updated contract.');
    }
}

final class AuthenticatableStub implements Authenticatable
{
    public function getAuthPasswordName(): string
    {
        // TODO: Laravel 11 — adjust this default when the password credential column is not "password".
        return 'password';
    }
}

final class VerificationStub implements MustVerifyEmail
{
    public function markEmailAsUnverified(): bool
    {
        // TODO: Laravel 13 — implement markEmailAsUnverified() to satisfy the updated contract.
        return false;
    }
}

final class ReviewVerificationStub implements MustVerifyEmail
{
    public function markEmailAsUnverified(): bool
    {
        // TODO: Laravel 13 — verify the cleared attribute matches your verification flow.
        $this->saveVerificationState();

        return true;
    }

    private function saveVerificationState(): void
    {
    }
}

final class GenericTodo
{
    public function touch(): void
    {
        // TODO: revisit touch implementation.
    }
}
PHP);

        file_put_contents($this->directory.'/packages/Acme/src/RootQueue.php', <<<'PHP'
<?php

final class RootQueue implements \Illuminate\Contracts\Queue\Queue
{
    public function delayedSize($queue = null): int
    {
        // TODO: Laravel 13 — implement delayedSize() to satisfy the updated contract.
        return 0;
    }
}
PHP);

        file_put_contents($this->directory.'/vendor/Generated.php', <<<'PHP'
<?php

final class VendorStub implements \Illuminate\Contracts\Cache\Store
{
    public function touch($key, $seconds)
    {
        // TODO: Laravel 13 — implement touch() to satisfy the updated contract.
    }
}
PHP);
        file_put_contents($this->directory.'/artifacts/Generated.php', (string) file_get_contents($this->directory.'/vendor/Generated.php'));

        $collector = new FindingCollector;
        (new ContractTodoScanner)->scan($this->directory, 13, $collector);

        self::assertCount(8, $collector->all());
        self::assertSame(
            [
                'App\\Contracts\\EmptyStore::touch()',
                'App\\Contracts\\QueueStub::pendingSize()',
                'App\\Contracts\\ConnectionStub::scalar()',
                'App\\Contracts\\ResponseStub::eventStream()',
                'App\\Contracts\\AuthenticatableStub::getAuthPasswordName()',
                'App\\Contracts\\VerificationStub::markEmailAsUnverified()',
                'App\\Contracts\\ReviewVerificationStub::markEmailAsUnverified()',
                'RootQueue::delayedSize()',
            ],
            array_map(
                static fn (Finding $finding): string => (string) preg_replace('/^.* in (.+) for .*$/', '$1', $finding->message),
                $collector->all(),
            ),
        );

        $messages = array_map(static fn (Finding $finding): string => $finding->message, $collector->all());
        self::assertTrue((bool) array_filter($messages, static fn (string $message): bool => str_contains($message, 'dummy return value false')));
        self::assertTrue((bool) array_filter($messages, static fn (string $message): bool => str_contains($message, 'review the generated default behavior')));
        self::assertTrue((bool) array_filter($messages, static fn (string $message): bool => str_contains($message, 'placeholder LogicException')));

        foreach ($collector->all() as $finding) {
            self::assertSame(Finding::SEVERITY_HIGH, $finding->severity);
            self::assertTrue($finding->requiresAction);
            self::assertStringContainsString('TODO', $finding->message);
            self::assertStringContainsString('::', $finding->action);
        }

        $files = array_column(array_map(static fn (Finding $finding): array => $finding->toArray(), $collector->all()), 'file');
        self::assertContains('app/ContractStubs.php', $files);
        self::assertContains('packages/Acme/src/RootQueue.php', $files);
        self::assertNotContains('vendor/Generated.php', $files);
        self::assertNotContains('artifacts/Generated.php', $files);

        $earlierTarget = new FindingCollector;
        (new ContractTodoScanner)->scan($this->directory, 12, $earlierTarget);
        self::assertCount(2, $earlierTarget->all());
        self::assertSame([11, 11], array_map(static fn (Finding $finding): int => $finding->laravelVersion, $earlierTarget->all()));
    }

    public function test_scans_conditional_named_classes_but_not_nested_anonymous_methods(): void
    {
        file_put_contents($this->directory.'/app/Nested.php', <<<'PHP'
<?php

if (true) {
    final class ConditionalStore implements \Illuminate\Contracts\Cache\Store
    {
        public function touch($key, $seconds)
        {
            // TODO: Laravel 13 — implement touch() to satisfy the updated contract.
        }
    }
}

final class Outer
{
    public function touch()
    {
        return new class {
            public function touch()
            {
                // TODO: Laravel 13 — implement touch() to satisfy the updated contract.
            }
        };
    }
}
PHP);

        $collector = new FindingCollector;
        (new ContractTodoScanner)->scan($this->directory, 13, $collector);

        self::assertCount(1, $collector->all());
        self::assertStringContainsString('ConditionalStore::touch()', $collector->all()[0]->message);
    }

    public function test_resolving_the_exact_marker_removes_the_current_finding(): void
    {
        $path = $this->directory.'/app/Resolved.php';
        $source = <<<'PHP'
<?php

final class ResolvedStore implements \Illuminate\Contracts\Cache\Store
{
    public function touch($key, $seconds)
    {
        // TODO: Laravel 13 — implement touch() to satisfy the updated contract.
    }
}
PHP;
        file_put_contents($path, $source);

        $first = new FindingCollector;
        (new ContractTodoScanner)->scan($this->directory, 13, $first);
        self::assertCount(1, $first->all());
        self::assertSame(5, $first->all()[0]->line);

        file_put_contents($path, str_replace("        // TODO: Laravel 13 — implement touch() to satisfy the updated contract.\n", '', $source));

        $second = new FindingCollector;
        (new ContractTodoScanner)->scan($this->directory, 13, $second);
        self::assertCount(0, $second->all());
    }

    public function test_skips_symlinked_sources_that_escape_the_project(): void
    {
        $outside = sys_get_temp_dir().'/laravel-upgrade-contract-outside-'.bin2hex(random_bytes(6));
        mkdir($outside, 0777, true);
        $outsideFile = $outside.'/Escaped.php';
        file_put_contents($outsideFile, <<<'PHP'
<?php

final class EscapedStore implements \Illuminate\Contracts\Cache\Store
{
    public function touch($key, $seconds)
    {
        // TODO: Laravel 13 — implement touch() to satisfy the updated contract.
    }
}
PHP);

        try {
            symlink($outsideFile, $this->directory.'/app/Escaped.php');
            $collector = new FindingCollector;
            (new ContractTodoScanner)->scan($this->directory, 13, $collector);
            self::assertCount(0, $collector->all());
        } finally {
            if (is_link($this->directory.'/app/Escaped.php')) {
                unlink($this->directory.'/app/Escaped.php');
            }

            $this->removeDirectory($outside);
        }
    }

    private function removeDirectory(string $directory): void
    {
        if (! is_dir($directory)) {
            return;
        }

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );

        foreach ($iterator as $fileInfo) {
            /** @var \SplFileInfo $fileInfo */
            if ($fileInfo->isLink() || $fileInfo->isFile()) {
                unlink($fileInfo->getPathname());
            } else {
                rmdir($fileInfo->getPathname());
            }
        }

        rmdir($directory);
    }
}
