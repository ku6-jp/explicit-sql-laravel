<?php

declare(strict_types=1);

namespace ExplicitSql\Tests\Integration;

use ExplicitSql\Tests\Fixtures\ItemRow;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * 結果の受け取り方と、書き込みの結果を、5つの DB で確かめる(requirements.md 3.1、3.2、4.1)。
 */
final class ResultTest extends IntegrationTestCase
{
    /**
     * 同じ名前のカラムが複数ある結果は、例外とする(`PDO::FETCH_NAMED` で検出する)。
     *
     * @param string $driver ドライバ名
     */
    #[DataProvider('drivers')]
    public function testDuplicateColumns(string $driver): void
    {
        $this->expectException(\ExplicitSql\Exceptions\ResultMappingException::class);
        $this->executor($driver)->fetchOne(ItemRow::class, "SELECT 1 AS id, 'a' AS name, 2 AS id");
    }

    /**
     * fetchIterator は、行を順にデータクラスにする。ForWrite 版と execute も動く。execute は変更した行数を返す。
     *
     * @param string $driver ドライバ名
     */
    #[DataProvider('drivers')]
    public function testFetchAndExecute(string $driver): void
    {
        $this->createItems($driver);
        $sql = $this->executor($driver);

        $names = [];
        foreach ($sql->fetchIterator(ItemRow::class, 'SELECT id, name FROM items ORDER BY id') as $row) {
            $names[] = $row->name;
        }
        self::assertSame(['a', 'b', 'c'], $names);

        self::assertSame(2, $sql->execute('UPDATE items SET name = {{ $name }} WHERE id >= {{ $id }}', ['name' => 'x', 'id' => 2]));
        self::assertSame('x', $sql->fetchOneForWrite(ItemRow::class, 'SELECT id, name FROM items WHERE id = 3')?->name);
        self::assertSame(['a', 'x', 'x'], $sql->fetchColumnForWrite('string', 'SELECT name FROM items ORDER BY id'));
        self::assertSame(3, $sql->fetchValueForWrite('int', 'SELECT COUNT(*) FROM items'));
        self::assertCount(3, $sql->fetchAllForWrite(ItemRow::class, 'SELECT id, name FROM items'));
        self::assertCount(3, iterator_to_array($sql->fetchIteratorForWrite(ItemRow::class, 'SELECT id, name FROM items')));
        self::assertSame(0, $sql->execute('DELETE FROM items WHERE id = {{ $id }}', ['id' => 99]));
    }

    /**
     * 行数の指定に int の値を渡せる。
     *
     * @param string $driver ドライバ名
     */
    #[DataProvider('drivers')]
    public function testLimit(string $driver): void
    {
        $this->createItems($driver);

        self::assertSame(['b', 'c'], $this->executor($driver)->fetchColumn('string', self::limit($driver), ['limit' => 2, 'offset' => 1]));
    }

    /**
     * MySQL でプリペアドステートメントのエミュレーションが有効でも、int の値は整数としてバインドする(`LIMIT '2'` にならない)。
     */
    public function testLimitWithEmulatedPrepares(): void
    {
        /** @var \Illuminate\Config\Repository $config */
        $config = $this->app?->make('config');
        /** @var array<string, mixed> $mysql */
        $mysql = $config->get('database.connections.mysql');
        $config->set('database.connections.mysql_emulated', [...$mysql, 'options' => [\PDO::ATTR_EMULATE_PREPARES => true]]);
        $this->createItems('mysql');

        /** @var \Illuminate\Database\DatabaseManager $databases */
        $databases = $this->app?->make('db');
        $sql = new \ExplicitSql\SqlExecutor($databases->connection('mysql_emulated'), $databases, new \DateTimeZone(self::TIMEZONE));
        self::assertSame(['b', 'c'], $sql->fetchColumn('string', self::limit('mysql'), ['limit' => 2, 'offset' => 1]));
    }

    /**
     * 生成した ID を、DB ごとの書き方で受け取る(requirements.md 3.2、11章)。
     *
     * @param string $driver ドライバ名
     */
    #[DataProvider('drivers')]
    public function testGeneratedId(string $driver): void
    {
        $this->createTable($driver, 'serials', match ($driver) {
            'pgsql' => 'id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY, name VARCHAR(10) NOT NULL',
            'mysql', 'mariadb' => 'id BIGINT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(10) NOT NULL',
            'sqlsrv' => 'id BIGINT IDENTITY(1, 1) PRIMARY KEY, name VARCHAR(10) NOT NULL',
            default => 'id INTEGER PRIMARY KEY, name VARCHAR(10) NOT NULL',
        });
        $sql = $this->executor($driver);

        foreach ([1, 2] as $expected) {
            $params = ['name' => 'n' . $expected];
            self::assertSame($expected, match ($driver) {
                'mysql' => $sql->execute('INSERT INTO serials (name) VALUES ({{ $name }})', $params) === 1
                    ? $sql->fetchValueForWrite('int', 'SELECT LAST_INSERT_ID()')
                    : null,
                'sqlsrv' => $sql->fetchValueForWrite('int', 'INSERT INTO serials (name) OUTPUT INSERTED.id VALUES ({{ $name }})', $params),
                default => $sql->fetchValueForWrite('int', 'INSERT INTO serials (name) VALUES ({{ $name }}) RETURNING id', $params),
            });
        }
    }

    /**
     * 行数を指定して取得する SQL。
     *
     * @param string $driver ドライバ名
     *
     * @return string SQL のテンプレート
     */
    private static function limit(string $driver): string
    {
        return $driver === 'sqlsrv'
            ? 'SELECT name FROM items ORDER BY id OFFSET {{ $offset }} ROWS FETCH NEXT {{ $limit }} ROWS ONLY'
            : 'SELECT name FROM items ORDER BY id LIMIT {{ $limit }} OFFSET {{ $offset }}';
    }

    /**
     * items テーブルを作り、3行を入れる。
     *
     * @param string $driver ドライバ名
     */
    private function createItems(string $driver): void
    {
        $this->createTable($driver, 'items', 'id INT PRIMARY KEY, name VARCHAR(10) NOT NULL');
        $this->executor($driver)->execute("INSERT INTO items (id, name) VALUES (1, 'a'), (2, 'b'), (3, 'c')");
    }
}
