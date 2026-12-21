<?php

declare(strict_types=1);

namespace ExplicitSql\Tests\Integration;

use ExplicitSql\SqlExecutor;

/**
 * 5つの DB に接続する結合テストの基底クラス(design.md 8.1)。
 *
 * 接続名はドライバ名と同じ(`pgsql`、`mysql`、`mariadb`、`sqlsrv`、`sqlite`)。接続先は phpunit.xml の環境変数で指定する。
 * テスト用の DB(`explicit_sql_test`)がなければ、最初のテストの前に作る。
 */
abstract class IntegrationTestCase extends \ExplicitSql\Tests\LaravelTestCase
{
    /** テスト用の DB の名前 */
    protected const string DATABASE = 'explicit_sql_test';

    /** アプリケーションのタイムゾーン */
    protected const string TIMEZONE = 'Asia/Tokyo';

    /** テスト用の DB を用意したか(プロセスで1回だけ用意する) */
    private static bool $prepared = false;

    /**
     * 5つの DB。
     *
     * @return iterable<string, array{string}> ドライバ名(接続名)
     */
    public static function drivers(): iterable
    {
        foreach (['pgsql', 'mysql', 'mariadb', 'sqlsrv', 'sqlite'] as $driver) {
            yield $driver => [$driver];
        }
    }

    /**
     * テスト用の DB を用意する。
     */
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        if (!self::$prepared) {
            foreach (['pgsql', 'mysql', 'mariadb', 'sqlsrv'] as $driver) {
                self::createDatabase($driver);
            }
            self::$prepared = true;
        }
    }

    /**
     * 5つの DB の接続を設定する。
     *
     * @param \Illuminate\Foundation\Application $app アプリケーション
     */
    #[\Override]
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        /** @var \Illuminate\Config\Repository $config */
        $config = $app->make('config');
        foreach (['pgsql', 'mysql', 'mariadb', 'sqlsrv', 'sqlite'] as $driver) {
            $config->set('database.connections.' . $driver, self::config($driver, self::DATABASE));
        }
    }

    /**
     * 接続を使う SqlExecutor を作る。
     *
     * @param string $driver ドライバ名(接続名)
     *
     * @return SqlExecutor SqlExecutor
     */
    protected function executor(string $driver): SqlExecutor
    {
        /** @var \Illuminate\Database\DatabaseManager $databases */
        $databases = $this->app?->make('db');

        return new SqlExecutor($databases->connection($driver), $databases, new \DateTimeZone(self::TIMEZONE));
    }

    /**
     * 表を作り直す。
     *
     * @param string $driver ドライバ名(接続名)
     * @param string $table 表の名前
     * @param string $columns 列の定義(`CREATE TABLE 表 (...)` の括弧の中)
     */
    protected function createTable(string $driver, string $table, string $columns): void
    {
        $connection = $this->connection($driver);
        $connection->statement('DROP TABLE IF EXISTS ' . $table);
        $connection->statement('CREATE TABLE ' . $table . ' (' . $columns . ')');
    }

    /**
     * 接続の設定を作る。
     *
     * @param string $driver ドライバ名
     * @param string $database DB の名前(SQLite では使わない)
     *
     * @return array<string, mixed> 接続の設定
     */
    private static function config(string $driver, string $database): array
    {
        if ($driver === 'sqlite') {
            return ['driver' => 'sqlite', 'database' => ':memory:'];
        }

        $prefix = 'TEST_' . strtoupper($driver) . '_';
        $config = [
            'driver' => $driver,
            'host' => self::environment($prefix . 'HOST'),
            'username' => self::environment($prefix . 'USERNAME'),
            'password' => self::environment($prefix . 'PASSWORD'),
            'database' => $database,
        ];

        return match ($driver) {
            // オフセットの変換を確かめるため、セッションのタイムゾーンをアプリケーションと変える
            'pgsql' => [...$config, 'timezone' => 'UTC'],
            'mysql', 'mariadb' => [...$config, 'timezone' => '+09:00'],
            'sqlsrv' => [...$config, 'trust_server_certificate' => true],
            default => throw new \LogicException('Unknown driver: ' . $driver),
        };
    }

    /**
     * 環境変数を読む。
     *
     * @param string $name 環境変数の名前
     *
     * @return string 値
     */
    private static function environment(string $name): string
    {
        $value = getenv($name);
        if ($value === false) {
            throw new \LogicException(sprintf('The environment variable %s is not set. See phpunit.xml.', $name));
        }

        return $value;
    }

    /**
     * テスト用の DB がなければ作る。
     *
     * @param string $driver ドライバ名
     */
    private static function createDatabase(string $driver): void
    {
        $manager = new \Illuminate\Database\Capsule\Manager();
        $manager->addConnection(self::config($driver, match ($driver) {
            'pgsql' => 'postgres',
            'sqlsrv' => 'master',
            default => '',
        }));
        $connection = $manager->getConnection();
        match ($driver) {
            'pgsql' => $connection->scalar('SELECT 1 FROM pg_database WHERE datname = ?', [self::DATABASE]) === null
                && $connection->statement('CREATE DATABASE ' . self::DATABASE),
            'sqlsrv' => $connection->statement("IF DB_ID('" . self::DATABASE . "') IS NULL CREATE DATABASE " . self::DATABASE),
            default => $connection->statement('CREATE DATABASE IF NOT EXISTS ' . self::DATABASE),
        };
        $connection->disconnect();
    }
}
