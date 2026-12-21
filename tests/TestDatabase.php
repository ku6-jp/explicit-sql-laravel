<?php

declare(strict_types=1);

namespace ExplicitSql\Tests;

use Illuminate\Database\Capsule\Manager;

/**
 * テスト用の DB 接続(SQLite のメモリ上の DB)を作る。
 *
 * - `default`: 読み込み用と書き込み用に、別々のメモリ上の DB を持つ。どちらの接続で実行したかを、結果の違いで確かめるため
 * - `other`: `#[Connection('other')]` の切り替えを確かめるための、別の接続
 * - `pg`: PostgreSQL のドライバ名を持つ接続。DB には接続しない(render() だけに使う)
 *
 * items テーブルの行: 読み込み用は (1, 'read-a')、(2, 'read-b')。書き込み用は (1, 'write-a')。other は (1, 'other-a')。
 */
final class TestDatabase
{
    /**
     * 接続を作り、テーブルとデータを用意する。
     *
     * @return \Illuminate\Database\DatabaseManager 接続を持つ DatabaseManager
     */
    public static function create(): \Illuminate\Database\DatabaseManager
    {
        $manager = new Manager();
        $manager->addConnection([
            'driver' => 'sqlite',
            'read' => ['database' => ':memory:'],
            'write' => ['database' => ':memory:'],
            'sticky' => true,
        ]);
        $manager->addConnection(['driver' => 'sqlite', 'database' => ':memory:'], 'other');
        $manager->addConnection(['driver' => 'pgsql', 'host' => 'localhost.invalid', 'database' => 'none'], 'pg');
        $databases = $manager->getDatabaseManager();

        $default = $databases->connection();
        self::seed($default->getReadPdo(), ['read-a', 'read-b']);
        self::seed($default->getPdo(), ['write-a']);
        self::seed($databases->connection('other')->getPdo(), ['other-a']);

        return $databases;
    }

    /**
     * items テーブルを作り、行を入れる。
     *
     * @param \PDO $pdo 接続
     * @param list<string> $names 行の名前(ID は1から順に振る)
     */
    private static function seed(\PDO $pdo, array $names): void
    {
        $pdo->exec('CREATE TABLE items (id INTEGER PRIMARY KEY, name TEXT NOT NULL, price INTEGER)');
        $statement = $pdo->prepare('INSERT INTO items (id, name) VALUES (?, ?)');
        foreach ($names as $index => $name) {
            $statement->execute([$index + 1, $name]);
        }
    }
}
