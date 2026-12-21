<?php

declare(strict_types=1);

namespace ExplicitSql\Internal\Console;

/**
 * SQL で書くマイグレーションのファイルを作るコマンド(requirements.md 6章、design.md 7.2)。
 *
 * Laravel の `MigrationCreator` に、ライブラリの雛形(`stubs/migration.stub`)を使わせる。
 * 名前の扱いと置き場所(`--path` / `--realpath`)は、Laravel の `make:migration` と同じにする。
 *
 * @internal
 */
#[\Symfony\Component\Console\Attribute\AsCommand(name: 'explicit-sql:make-migration')]
final class MakeMigrationCommand extends \Illuminate\Console\Command
{
    /**
     * コマンドの名前、引数、オプション。
     *
     * @var string
     */
    protected $signature = 'explicit-sql:make-migration {name : The name of the migration}
        {--path= : The location where the migration file should be created}
        {--realpath : Indicate any provided migration file paths are pre-resolved absolute paths}';

    /**
     * コマンドの説明。
     *
     * @var string
     */
    protected $description = 'Create a new migration file written in SQL';

    /**
     * 作る。
     *
     * @param \Illuminate\Filesystem\Filesystem $files ファイルの操作
     */
    public function __construct(
        private readonly \Illuminate\Filesystem\Filesystem $files,
    ) {
        parent::__construct();
    }

    /**
     * マイグレーションのファイルを作る。
     *
     * @return int 終了コード
     */
    public function handle(): int
    {
        // コンテナの migration.creator は、アプリケーションの stubs ディレクトリ(Schema Builder の雛形)を見るため使わない
        $creator = new \Illuminate\Database\Migrations\MigrationCreator($this->files, dirname(__DIR__, 3) . '/stubs');

        /** @var string $name */
        $name = $this->argument('name');
        $file = $creator->create(\Illuminate\Support\Str::snake(trim($name)), $this->migrationPath());

        $this->components->info(sprintf('Migration [%s] created successfully.', $file));

        return self::SUCCESS;
    }

    /**
     * ファイルを置くディレクトリを返す(Laravel の `make:migration` と同じ規則)。
     *
     * @return string `--path` があればそのディレクトリ(`--realpath` がなければアプリケーションの根からの相対パス)、なければ `database/migrations`
     */
    private function migrationPath(): string
    {
        /** @var ?string $path */
        $path = $this->option('path');
        if ($path === null) {
            return $this->laravel->databasePath() . DIRECTORY_SEPARATOR . 'migrations';
        }

        return $this->option('realpath') === true ? $path : $this->laravel->basePath() . '/' . $path;
    }
}
