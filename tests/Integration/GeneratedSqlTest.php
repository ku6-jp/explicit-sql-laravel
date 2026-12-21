<?php

declare(strict_types=1);

namespace ExplicitSql\Tests\Integration;

use ExplicitSql\Tests\Integration\Fixtures\NameRow;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * ライブラリが SQL を生成する箇所(LIKE の ESCAPE 句、空の配列の IN 句、rows())を、5つの DB で確かめる(requirements.md 3.2)。
 */
final class GeneratedSqlTest extends IntegrationTestCase
{
    /** LIKE で特別な意味を持つ文字を含む名前 */
    private const array NAMES = ['a%b', 'a_b', 'a!b', '[b]', 'abc', 'x\\y', '^z', '日本語', 'ab%'];

    /**
     * rows() で一括 INSERT し、execute は挿入した行数を返す。NULL と日本語も往復する。
     *
     * @param string $driver ドライバ名
     */
    #[DataProvider('drivers')]
    public function testRows(string $driver): void
    {
        $this->insertNames($driver);

        $rows = $this->executor($driver)->fetchAll(NameRow::class, 'SELECT id, name, note FROM names ORDER BY id');
        self::assertSame(self::NAMES, array_map(static fn(NameRow $row): string => $row->name, $rows));
        self::assertSame('note 2', $rows[1]->note);
        self::assertNull($rows[0]->note);
    }

    /**
     * contains / startsWith / endsWith は、特別な文字を含む値でも、PHP の str_contains などと同じ結果になる。
     *
     * @param string $driver ドライバ名
     */
    #[DataProvider('drivers')]
    public function testLike(string $driver): void
    {
        $this->insertNames($driver);
        $sql = $this->executor($driver);

        foreach (['%', '_', '!', '[b]', '[', ']', '\\', '^', '本', 'a%', 'b]', '%b'] as $needle) {
            foreach (['contains' => str_contains(...), 'startsWith' => str_starts_with(...), 'endsWith' => str_ends_with(...)] as $option => $expected) {
                $actual = $sql->fetchColumn('string', 'SELECT name FROM names WHERE name LIKE {{ ' . $option . '($needle) }} ORDER BY id', ['needle' => $needle]);
                self::assertSame(
                    array_values(array_filter(self::NAMES, static fn(string $name): bool => $expected($name, $needle))),
                    $actual,
                    sprintf('%s(%s)', $option, $needle),
                );
            }
        }
    }

    /**
     * PostgreSQL の ILIKE でも、ESCAPE 句が働く。
     */
    public function testIlike(): void
    {
        $this->insertNames('pgsql');

        self::assertSame(['a%b'], $this->executor('pgsql')->fetchColumn('string', 'SELECT name FROM names WHERE name ILIKE {{ contains($needle) }}', ['needle' => 'A%']));
    }

    /**
     * 空の配列の IN 句は、どの行にも一致しない。NOT IN なら、すべての行に一致する。PostgreSQL では型を書く。
     *
     * @param string $driver ドライバ名
     */
    #[DataProvider('drivers')]
    public function testEmptySpread(string $driver): void
    {
        $this->insertNames($driver);
        $sql = $this->executor($driver);
        $int = $driver === 'pgsql' ? '<bigint>' : '';
        $text = $driver === 'pgsql' ? '<text>' : '';

        self::assertSame([1, 3], $sql->fetchColumn('int', 'SELECT id FROM names WHERE id IN ({{ ...$ids' . $int . ' }}) ORDER BY id', ['ids' => [3, 1]]));
        self::assertSame([], $sql->fetchColumn('int', 'SELECT id FROM names WHERE id IN ({{ ...$ids' . $int . ' }})', ['ids' => []]));
        self::assertSame([], $sql->fetchColumn('int', 'SELECT id FROM names WHERE name IN ({{ ...$names' . $text . ' }})', ['names' => []]));
        self::assertCount(count(self::NAMES), $sql->fetchColumn('int', 'SELECT id FROM names WHERE id NOT IN ({{ ...$ids' . $int . ' }})', ['ids' => []]));
    }

    /**
     * names テーブルを作り、NAMES を rows() で入れる。
     *
     * @param string $driver ドライバ名
     */
    private function insertNames(string $driver): void
    {
        $text = $driver === 'sqlsrv' ? 'NVARCHAR(100)' : 'VARCHAR(100)';
        $this->createTable($driver, 'names', sprintf('id INT PRIMARY KEY, name %1$s NOT NULL, note %1$s', $text));
        $rows = [];
        foreach (self::NAMES as $index => $name) {
            $rows[] = ['id' => $index + 1, 'name' => $name, 'note' => $index === 1 ? 'note 2' : null];
        }

        $count = $this->executor($driver)->execute("INSERT INTO names (id, name, note) VALUES {{ rows(\$rows, 'id', 'name', 'note') }}", ['rows' => $rows]);
        self::assertSame(count(self::NAMES), $count);
    }
}
