<?php

declare(strict_types=1);

namespace ExplicitSql\Tests\Migrations;

use ExplicitSql\Internal\Console\MakeMigrationCommand;

/**
 * マイグレーションのファイルを作るコマンド(requirements.md 6章、design.md 7.2)。
 */
final class MakeMigrationCommandTest extends \ExplicitSql\Tests\LaravelTestCase
{
    /** ファイルを作る一時ディレクトリ */
    private string $directory;

    /**
     * コマンドを登録し、一時ディレクトリを用意する。
     */
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->directory = sys_get_temp_dir() . '/explicit-sql-' . bin2hex(random_bytes(8));
        mkdir($this->directory);

        /** @var \Illuminate\Foundation\Console\Kernel $kernel */
        $kernel = $this->app?->make(\Illuminate\Contracts\Console\Kernel::class);
        $kernel->registerCommand(new MakeMigrationCommand(new \Illuminate\Filesystem\Filesystem()));
    }

    /**
     * 一時ディレクトリを消す。
     */
    #[\Override]
    protected function tearDown(): void
    {
        new \Illuminate\Filesystem\Filesystem()->deleteDirectory($this->directory);

        parent::tearDown();
    }

    /**
     * --path と --realpath で指定したディレクトリに、ライブラリの雛形からファイルを作る。名前はスネークケースにする。
     */
    public function testRealPath(): void
    {
        $this
            ->command('explicit-sql:make-migration', ['name' => 'CreateUsers', '--path' => $this->directory, '--realpath' => true])
            ->expectsOutputToContain('created successfully')
            ->assertSuccessful();

        $file = $this->createdFile($this->directory);
        self::assertMatchesRegularExpression('/^\d{4}_\d{2}_\d{2}_\d{6}_create_users\.php$/', basename($file));
        self::assertStringEqualsFile(dirname(__DIR__, 2) . '/stubs/migration.stub', (string) file_get_contents($file));
    }

    /**
     * --path だけなら、アプリケーションの根からの相対パスとする。
     */
    public function testRelativePath(): void
    {
        $this->app?->setBasePath($this->directory);

        $this->command('explicit-sql:make-migration', ['name' => 'create_users', '--path' => 'sql/migrations'])->assertSuccessful();

        $this->createdFile($this->directory . '/sql/migrations');
    }

    /**
     * --path がなければ、database/migrations に作る。
     */
    public function testDefaultPath(): void
    {
        $this->app?->useDatabasePath($this->directory . '/database');

        $this->command('explicit-sql:make-migration', ['name' => 'create_users'])->assertSuccessful();

        $this->createdFile($this->directory . '/database/migrations');
    }

    /**
     * 作った雛形は、定数 SQL を書けばマイグレーションとして動く(書かなければ定義の誤りになる)。
     */
    public function testStubIsMigration(): void
    {
        $this->command('explicit-sql:make-migration', ['name' => 'create_users', '--path' => $this->directory, '--realpath' => true])->assertSuccessful();

        /** @var \ExplicitSql\SqlMigration $migration */
        $migration = require $this->createdFile($this->directory);

        $this->expectException(\ExplicitSql\Exceptions\MigrationDefinitionException::class);
        $this->expectExceptionMessageMatches('/ is empty\.$/');
        $migration->up();
    }

    /**
     * ディレクトリに作られたただ1つのファイルを返す。
     *
     * @param string $directory ディレクトリ
     *
     * @return string ファイルのパス
     */
    private function createdFile(string $directory): string
    {
        $files = glob($directory . '/*.php');
        self::assertIsArray($files);
        self::assertCount(1, $files);

        return $files[0];
    }
}
