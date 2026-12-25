<?php

declare(strict_types=1);

namespace MuhammadSadeeq\LaravelUpgradesRector\Tests\Upgrade\Project;

use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Project\ProjectConfigReader;
use PHPUnit\Framework\TestCase;

final class ProjectConfigReaderTest extends TestCase
{
    public function test_database_reads_connection_drivers_and_ignores_decoys(): void
    {
        $contents = <<<'PHP'
<?php

return [
    // 'driver' => 'mariadb',
    'default' => 'sqlite',
    'notes' => "'driver' => 'mariadb'",
    'unrelated' => ['driver' => 'mariadb'],
    'connections' => [
        'mysql' => ['driver' => 'mysql'],
        'dynamic' => ['driver' => env('DB_CONNECTION')],
    ],
];
PHP;

        self::assertSame([
            'drivers' => ['mysql', 'sqlite'],
            'default' => 'sqlite',
        ], (new ProjectConfigReader)->database($contents, []));
    }

    public function test_database_resolves_literal_default_and_environment_maria_db(): void
    {
        self::assertSame([
            'drivers' => ['mariadb'],
            'default' => 'mariadb',
        ], (new ProjectConfigReader)->database(
            "<?php\nreturn ['default' => 'mariadb'];\n",
            [],
        ));

        self::assertSame([
            'drivers' => ['mariadb'],
            'default' => 'mariadb',
        ], (new ProjectConfigReader)->database(
            "<?php\nreturn ['default' => env('DB_CONNECTION', 'mariadb')];\n",
            [],
        ));

        self::assertSame([
            'drivers' => ['mariadb'],
            'default' => 'mariadb',
        ], (new ProjectConfigReader)->database(
            "<?php\nreturn ['default' => env('DB_CONNECTION', 'mysql')];\n",
            ['DB_CONNECTION' => 'mariadb'],
        ));
    }

    public function test_database_parsing_never_executes_config_code(): void
    {
        $marker = sys_get_temp_dir().'/project-config-reader-'.bin2hex(random_bytes(8));
        @unlink($marker);

        $contents = sprintf(
            "<?php\nfile_put_contents(%s, 'executed');\nreturn ['default' => 'mariadb'];\n",
            var_export($marker, true),
        );

        try {
            self::assertSame([
                'drivers' => ['mariadb'],
                'default' => 'mariadb',
            ], (new ProjectConfigReader)->database($contents, []));
            self::assertFileDoesNotExist($marker);
        } finally {
            @unlink($marker);
        }
    }
}
