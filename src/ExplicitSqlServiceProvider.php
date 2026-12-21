<?php

declare(strict_types=1);

namespace ExplicitSql;

use ExplicitSql\Internal\Generation\BuildSettings;

/**
 * Laravel のサービスプロバイダ(design.md 6.2)。パッケージの自動検出で登録される。
 *
 * - `SqlExecutor` の作り方を登録する。
 * - 自動実装の DAO の生成物を用意し、元の型に紐付ける(走査結果のファイルがなければ、起動時に走査と生成を行う)。
 * - Artisan のコマンドを登録し、`php artisan optimize` / `optimize:clear` と `about` に組み込む。
 */
final class ExplicitSqlServiceProvider extends \Illuminate\Support\ServiceProvider
{
    /** ライブラリの設定ファイル */
    private const string CONFIG_FILE = __DIR__ . '/../config/explicit-sql.php';

    /**
     * 設定、SqlExecutor、DAO を登録する。
     */
    #[\Override]
    public function register(): void
    {
        $this->mergeConfigFrom(self::CONFIG_FILE, BuildSettings::CONFIG_KEY);

        $this->app->bind(SqlExecutor::class, static function (\Illuminate\Contracts\Container\Container $app): SqlExecutor {
            /** @var \Illuminate\Database\DatabaseManager $databases */
            $databases = $app->make('db');
            /** @var \Illuminate\Contracts\Config\Repository $config */
            $config = $app->make('config');
            /** @var mixed $timezone */
            $timezone = $config->get('app.timezone');

            return new SqlExecutor($databases->connection(), $databases, new \DateTimeZone(is_string($timezone) ? $timezone : 'UTC'));
        });

        $this->registerDaos();
    }

    /**
     * コマンド、設定ファイルの公開、optimize、about を登録する。
     */
    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([
                Internal\Console\CacheCommand::class,
                Internal\Console\ClearCommand::class,
                Internal\Console\MakeMigrationCommand::class,
            ]);
            $this->publishes([self::CONFIG_FILE => $this->app->configPath('explicit-sql.php')], 'explicit-sql-config');
        }

        $this->optimizes('explicit-sql:cache', 'explicit-sql:clear');

        // about は laravel/framework にだけあり、illuminate/* の個別のパッケージにはない
        if (class_exists(\Illuminate\Foundation\Console\AboutCommand::class)) {
            $manifest = $this->settings()->manifest;
            // Laravel のキャッシュ(Config / Routes など)と同じ表示にする
            \Illuminate\Foundation\Console\AboutCommand::add('Cache', static fn(): array => [
                'Explicit SQL' => is_file($manifest) ? '<fg=green;options=bold>CACHED</>' : '<fg=yellow;options=bold>NOT CACHED</>',
            ]);
        }
    }

    /**
     * 自動実装の DAO の生成物を用意し、元の型に紐付ける(design.md 5.4、5.7)。誤りは、DAO を取得したときに例外として投げる。
     */
    private function registerDaos(): void
    {
        $settings = $this->settings();
        $entries = Internal\Generation\DaoRegistry::load($settings);

        $classes = [];
        foreach ($entries->files as $dao => $file) {
            $generated = Internal\Generation\DaoGenerator::className($dao);
            $classes[$generated] = $file;
            $this->app->bind($dao, $generated);
        }

        if ($classes !== []) {
            // 生成したクラスは Composer の設定の外に置くため、オートローダーを登録する(design.md 5.4)
            spl_autoload_register(static function (string $class) use ($classes): void {
                if (array_key_exists($class, $classes)) {
                    require $classes[$class];
                }
            });
        }

        foreach ($entries->definitionErrors as $dao => $message) {
            $this->app->bind($dao, static fn(): never => throw new Exceptions\DaoDefinitionException($message));
        }

        foreach ($entries->generationErrors as $dao => $message) {
            $this->app->bind($dao, static fn(): never => throw new Exceptions\DaoGenerationException($message));
        }

        if (!$entries->cached) {
            $this->app->beforeResolving(Dao::class, self::outOfScanGuide($settings->scanDirectories));
        }
    }

    /**
     * 走査の範囲外の DAO を要求したときに、走査の設定を案内する処理を返す(開発環境だけで登録する。design.md 5.4)。
     *
     * @param list<string> $directories 走査するディレクトリ
     *
     * @return \Closure(string, array<array-key, mixed>, \Illuminate\Contracts\Container\Container): void 案内する処理
     */
    private static function outOfScanGuide(array $directories): \Closure
    {
        return static function (string $abstract, array $parameters, \Illuminate\Contracts\Container\Container $app) use ($directories): void {
            if ($app->bound($abstract) || !class_exists($abstract)) {
                return;
            }

            $reflection = new \ReflectionClass($abstract);
            if (!$reflection->isAbstract() || $reflection->getAttributes(Attributes\AutoImplement::class) === []) {
                return;
            }

            throw new Exceptions\DaoGenerationException(sprintf(
                'The DAO %s has #[AutoImplement], but it was not found by the scan. Add its directory to "scan_directories" in config/explicit-sql.php (currently: %s).',
                $abstract,
                $directories === [] ? 'none' : implode(', ', $directories),
            ));
        };
    }

    /**
     * 走査と生成の設定を返す。
     *
     * @return BuildSettings 設定
     */
    private function settings(): BuildSettings
    {
        /** @var \Illuminate\Contracts\Config\Repository $config */
        $config = $this->app->make('config');

        return BuildSettings::fromConfig($config);
    }
}
