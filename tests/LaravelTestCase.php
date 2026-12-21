<?php

declare(strict_types=1);

namespace ExplicitSql\Tests;

/**
 * Laravel のアプリケーションを使うテストの基底クラス(orchestra/testbench)。
 *
 * 既定の接続(`testing`)と `other` を、それぞれ SQLite のメモリ上の DB にする。
 */
abstract class LaravelTestCase extends \Orchestra\Testbench\TestCase
{
    /**
     * Artisan のコマンドを、結果を確かめられる形で用意する。
     *
     * @param string $command コマンド
     * @param array<string, mixed> $parameters 引数とオプション
     *
     * @return \Illuminate\Testing\PendingCommand 実行するコマンド(確かめる内容を加えた後、実行される)
     */
    protected function command(string $command, array $parameters): \Illuminate\Testing\PendingCommand
    {
        $pending = $this->artisan($command, $parameters);
        // 出力を差し替える設定(既定)では、PendingCommand を返す
        self::assertInstanceOf(\Illuminate\Testing\PendingCommand::class, $pending);

        return $pending;
    }

    /**
     * DB の接続を返す。
     *
     * @param ?string $name 接続名。null なら既定の接続
     *
     * @return \Illuminate\Database\Connection 接続
     */
    protected function connection(?string $name = null): \Illuminate\Database\Connection
    {
        /** @var \Illuminate\Database\DatabaseManager $databases */
        $databases = $this->app?->make('db');

        return $databases->connection($name);
    }

    /**
     * テスト用の DB の接続を設定する。
     *
     * @param \Illuminate\Foundation\Application $app アプリケーション
     */
    #[\Override]
    protected function defineEnvironment($app): void
    {
        /** @var \Illuminate\Config\Repository $config */
        $config = $app->make('config');
        $config->set('database.default', 'testing');
        $config->set('database.connections.testing', ['driver' => 'sqlite', 'database' => ':memory:']);
        $config->set('database.connections.other', ['driver' => 'sqlite', 'database' => ':memory:']);
    }
}
