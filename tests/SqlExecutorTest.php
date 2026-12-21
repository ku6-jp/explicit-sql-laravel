<?php

declare(strict_types=1);

namespace ExplicitSql\Tests;

use ExplicitSql\Exceptions\DataClassDefinitionException;
use ExplicitSql\Exceptions\ResultMappingException;
use ExplicitSql\Exceptions\SqlTemplateSyntaxException;
use ExplicitSql\SqlExecutor;
use ExplicitSql\Tests\Fixtures\ItemRow;
use ExplicitSql\Tests\Internal\Hydration\Fixtures\Invalid\NoTypeRow;
use Illuminate\Database\Connection;

/**
 * SqlExecutor の実行系のメソッド(requirements.md 3.1、design.md 4.2、4.6)。SQLite のメモリ上の DB で確かめる。
 */
final class SqlExecutorTest extends \PHPUnit\Framework\TestCase
{
    /** 0行を返す SQL */
    private const string NO_ROWS = 'SELECT id FROM items WHERE 1 = 0';

    /** 既定の接続(読み込み用と書き込み用で、別の DB を持つ) */
    private Connection $connection;

    /** テストするもの */
    private SqlExecutor $sql;

    /**
     * 接続とデータを用意する。
     */
    #[\Override]
    protected function setUp(): void
    {
        $databases = TestDatabase::create();
        $this->connection = $databases->connection();
        $this->sql = new SqlExecutor($this->connection, $databases, new \DateTimeZone('UTC'));
    }

    /**
     * fetchOne は1行をデータクラスにし、0行なら null を返す。読み込み用の接続を使い、書き込みを通知しない。
     */
    public function testFetchOne(): void
    {
        $item = $this->sql->fetchOne(ItemRow::class, 'SELECT id, name FROM items WHERE id = {{ $id }}', ['id' => 2]);

        self::assertInstanceOf(ItemRow::class, $item);
        self::assertSame(2, $item->id);
        self::assertSame('read-b', $item->name);
        self::assertNull($this->sql->fetchOne(ItemRow::class, 'SELECT id, name FROM items WHERE id = {{ $id }}', ['id' => 9]));
        self::assertFalse($this->connection->hasModifiedRecords());
    }

    /**
     * fetchOne は、2行以上なら例外とする。
     */
    public function testFetchOneMultipleRows(): void
    {
        $this->expectException(ResultMappingException::class);
        $this->expectExceptionMessageIs('fetchOne expects at most 1 row, but the result has 2 rows. Add LIMIT 1 to the SQL if only the first row is needed.');

        $this->sql->fetchOne(ItemRow::class, 'SELECT id, name FROM items');
    }

    /**
     * 0行でも、データクラスの定義の誤りは例外とする(fetchOne、fetchAll、fetchIterator)。
     *
     * @param \Closure(SqlExecutor): mixed $fetch メソッドを呼ぶ処理
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('dataClassMethods')]
    public function testInvalidDataClassWithNoRows(\Closure $fetch): void
    {
        $this->expectException(DataClassDefinitionException::class);

        $fetch($this->sql);
    }

    /**
     * データクラスを受け取るメソッド。
     *
     * @return iterable<string, array{\Closure(SqlExecutor): mixed}> メソッドを呼ぶ処理
     */
    public static function dataClassMethods(): iterable
    {
        yield 'fetchOne' => [static fn(SqlExecutor $sql): mixed => $sql->fetchOne(NoTypeRow::class, self::NO_ROWS)];
        yield 'fetchAll' => [static fn(SqlExecutor $sql): mixed => $sql->fetchAll(NoTypeRow::class, self::NO_ROWS)];
        yield 'fetchIterator' => [static fn(SqlExecutor $sql): mixed => $sql->fetchIterator(NoTypeRow::class, self::NO_ROWS)];
    }

    /**
     * fetchAll は全行をデータクラスにする。
     */
    public function testFetchAll(): void
    {
        $items = $this->sql->fetchAll(ItemRow::class, 'SELECT id, name FROM items ORDER BY id');

        self::assertSame(['read-a', 'read-b'], array_map(static fn(ItemRow $item): string => $item->name, $items));
        self::assertSame([], $this->sql->fetchAll(ItemRow::class, 'SELECT id, name FROM items WHERE 1 = 0'));
    }

    /**
     * fetchValue は1行1カラムの値を型に合わせて変換する。0行と NULL は、型が nullable なら null を返す。
     */
    public function testFetchValue(): void
    {
        self::assertSame(2, $this->sql->fetchValue('int', 'SELECT COUNT(*) FROM items'));
        self::assertSame('read-a', $this->sql->fetchValue('string', 'SELECT name FROM items WHERE id = 1'));
        self::assertNull($this->sql->fetchValue('?int', 'SELECT id FROM items WHERE 1 = 0'));
        self::assertNull($this->sql->fetchValue('int|null', 'SELECT price FROM items WHERE id = 1'));
    }

    /**
     * fetchValue の結果が型や形に合わない場合は、例外とする。
     *
     * @param string $type 型の文字列
     * @param string $template SQL のテンプレート
     * @param string $message 例外のメッセージ
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('fetchValueErrors')]
    public function testFetchValueError(string $type, string $template, string $message): void
    {
        $this->expectException(ResultMappingException::class);
        $this->expectExceptionMessageIs($message);

        $this->sql->fetchValue($type, $template);
    }

    /**
     * fetchValue の誤りの例。
     *
     * @return iterable<string, array{string, string, string}> 型の文字列、テンプレート、例外のメッセージ
     */
    public static function fetchValueErrors(): iterable
    {
        yield '0行' => ['int', 'SELECT id FROM items WHERE 1 = 0', "Cannot convert the result to 'int': the result has no rows, but the type is not nullable. Use '?int' to allow no rows."];
        yield 'NULL' => ['int', 'SELECT price FROM items WHERE id = 1', "Cannot convert the result to 'int': the value is NULL, but the type is not nullable. Use '?int' to allow NULL."];
        yield '2行' => ['int', 'SELECT id FROM items', "Cannot convert the result to 'int': fetchValue expects at most 1 row, but the result has 2 rows."];
        yield '2カラム' => ['int', 'SELECT id, name FROM items WHERE id = 1', "Cannot convert the result to 'int': fetchValue expects 1 column, but the result has 2 columns."];
        yield '同じ名前のカラム' => ['int', 'SELECT id, id FROM items WHERE id = 1', "Cannot convert the result to 'int': the result has 2 columns with the same name."];
    }

    /**
     * fetchValue の型の文字列の誤りは、0行でも例外とする。
     */
    public function testFetchValueInvalidTypeWithNoRows(): void
    {
        $this->expectException(DataClassDefinitionException::class);

        $this->sql->fetchValue('int|string', 'SELECT id FROM items WHERE 1 = 0');
    }

    /**
     * fetchColumn は1カラムの値を全行分の配列にする。
     */
    public function testFetchColumn(): void
    {
        self::assertSame([1, 2], $this->sql->fetchColumn('int', 'SELECT id FROM items ORDER BY id'));
        self::assertSame([null, null], $this->sql->fetchColumn('?int', 'SELECT price FROM items'));
        self::assertSame([], $this->sql->fetchColumn('int', 'SELECT id FROM items WHERE 1 = 0'));
    }

    /**
     * fetchColumn は、2カラム以上なら例外とする。
     */
    public function testFetchColumnMultipleColumns(): void
    {
        $this->expectException(ResultMappingException::class);
        $this->expectExceptionMessageIs("Cannot convert the result to 'int': fetchColumn expects 1 column, but the result has 2 columns.");

        $this->sql->fetchColumn('int', 'SELECT id, name FROM items');
    }

    /**
     * fetchColumn の型の文字列の誤りは、0行でも例外とする。
     */
    public function testFetchColumnInvalidTypeWithNoRows(): void
    {
        $this->expectException(DataClassDefinitionException::class);

        $this->sql->fetchColumn('int|string', 'SELECT id FROM items WHERE 1 = 0');
    }

    /**
     * fetchIterator は、呼んだ時点で SQL を実行し、回すと1行ずつデータクラスを返す。
     */
    public function testFetchIterator(): void
    {
        $this->connection->enableQueryLog();

        $items = $this->sql->fetchIterator(ItemRow::class, 'SELECT id, name FROM items ORDER BY id');

        self::assertCount(1, $this->connection->getQueryLog());
        $names = [];
        foreach ($items as $index => $item) {
            $names[$index] = $item->name;
        }

        self::assertSame(['read-a', 'read-b'], $names);
        self::assertSame([], iterator_to_array($this->sql->fetchIterator(ItemRow::class, 'SELECT id, name FROM items WHERE 1 = 0')));
    }

    /**
     * fetchIterator は、最初の行のカラムがデータクラスに合わなければ、呼んだ時点で例外とする。
     */
    public function testFetchIteratorMissingColumn(): void
    {
        $this->expectException(ResultMappingException::class);

        $this->sql->fetchIterator(ItemRow::class, 'SELECT id FROM items');
    }

    /**
     * ForWrite 版は書き込み用の接続を使い、書き込みを通知する。通知により、sticky の設定で以降の読み込みも書き込み用の接続になる。
     *
     * @param \Closure(SqlExecutor): mixed $fetch ForWrite 版を呼ぶ処理
     * @param mixed $expected 書き込み用の接続での結果
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('forWriteCases')]
    public function testForWrite(\Closure $fetch, mixed $expected): void
    {
        self::assertSame($expected, $fetch($this->sql));
        self::assertTrue($this->connection->hasModifiedRecords());
        self::assertSame('write-a', $this->sql->fetchValue('string', 'SELECT name FROM items WHERE id = 1'));
    }

    /**
     * ForWrite 版の例。
     *
     * @return iterable<string, array{\Closure(SqlExecutor): mixed, mixed}> ForWrite 版を呼ぶ処理と、書き込み用の接続での結果
     */
    public static function forWriteCases(): iterable
    {
        yield 'fetchOneForWrite' => [
            static fn(SqlExecutor $sql): ?string => $sql->fetchOneForWrite(ItemRow::class, 'SELECT id, name FROM items WHERE id = 1')?->name,
            'write-a',
        ];
        yield 'fetchAllForWrite' => [
            static fn(SqlExecutor $sql): int => count($sql->fetchAllForWrite(ItemRow::class, 'SELECT id, name FROM items')),
            1,
        ];
        yield 'fetchValueForWrite' => [
            static fn(SqlExecutor $sql): mixed => $sql->fetchValueForWrite('int', 'SELECT COUNT(*) FROM items'),
            1,
        ];
        yield 'fetchColumnForWrite' => [
            static fn(SqlExecutor $sql): array => $sql->fetchColumnForWrite('string', 'SELECT name FROM items'),
            ['write-a'],
        ];
        // 回す前に通知している
        yield 'fetchIteratorForWrite' => [
            static fn(SqlExecutor $sql): bool => $sql->fetchIteratorForWrite(ItemRow::class, 'SELECT id, name FROM items')->valid(),
            true,
        ];
        // 0行でも通知する
        yield 'fetchIteratorForWrite の0行' => [
            static fn(SqlExecutor $sql): bool => $sql->fetchIteratorForWrite(ItemRow::class, 'SELECT id, name FROM items WHERE 1 = 0')->valid(),
            false,
        ];
    }

    /**
     * ForWrite 版は、結果の変換で例外になっても、書き込みを通知する。
     */
    public function testForWriteNotifiesBeforeMapping(): void
    {
        try {
            $this->sql->fetchValueForWrite('int', 'SELECT name FROM items');
            self::fail('The exception was not thrown.');
        } catch (ResultMappingException) {
            self::assertTrue($this->connection->hasModifiedRecords());
        }
    }

    /**
     * execute は書き込み用の接続で実行し、影響を受けた行数を返す。
     */
    public function testExecute(): void
    {
        self::assertSame(1, $this->sql->execute('UPDATE items SET price = {{ $price }} WHERE id = {{ $id }}', ['price' => 100, 'id' => 1]));
        self::assertTrue($this->connection->hasModifiedRecords());
        self::assertSame(100, $this->sql->fetchValue('int', 'SELECT price FROM items WHERE id = 1'));
        self::assertSame(0, $this->sql->execute('DELETE FROM items WHERE id = 9'));
    }

    /**
     * render は、SQL を実行せずに、SQL と型の変換を済ませたバインド値を返す。
     */
    public function testRender(): void
    {
        $this->connection->enableQueryLog();

        $rendered = $this->sql->render(
            'SELECT * FROM items WHERE id IN ({{ ...$ids }}) AND name LIKE {{ contains($name) }} AND created_at < {{ $at }} AND active = {{ $active }}',
            ['ids' => [1, 2], 'name' => '50%', 'at' => new \DateTimeImmutable('2026-12-19 10:00:00+09:00'), 'active' => true],
        );

        self::assertSame("SELECT * FROM items WHERE id IN (?, ?) AND name LIKE ? ESCAPE '!' AND created_at < ? AND active = ?", $rendered->sql);
        self::assertSame([1, 2, '%50!%%', '2026-12-19 01:00:00', true], $rendered->bindings);
        self::assertSame([], $this->connection->getQueryLog());
    }

    /**
     * 同じテンプレートを繰り返し実行できる(解析結果のキャッシュを使う)。
     */
    public function testSameTemplateTwice(): void
    {
        $template = 'SELECT name FROM items WHERE id = {{ $id }}';

        self::assertSame('read-a', $this->sql->fetchValue('string', $template, ['id' => 1]));
        self::assertSame('read-b', $this->sql->fetchValue('string', $template, ['id' => 2]));
    }

    /**
     * 配列の展開の型の指定は、ドライバと照らし合わせる。PostgreSQL では必須で、それ以外では書けない。
     */
    public function testSpreadTyping(): void
    {
        $databases = TestDatabase::create();
        $pg = new SqlExecutor($databases->connection('pg'), $databases, new \DateTimeZone('UTC'));

        self::assertSame(
            'SELECT 1 WHERE id IN (SELECT CAST(NULL AS bigint) WHERE 1 = 0)',
            $pg->render('SELECT 1 WHERE id IN ({{ ...$ids<bigint> }})', ['ids' => []])->sql,
        );

        try {
            $pg->render("SELECT 1\nWHERE id IN ({{ ...\$ids }})", ['ids' => [1]]);
            self::fail('The exception was not thrown.');
        } catch (SqlTemplateSyntaxException $e) {
            self::assertSame(2, $e->templateLine);
            self::assertStringContainsString('The array spread requires a type for the driver "pgsql"', $e->getMessage());
        }

        $this->expectException(SqlTemplateSyntaxException::class);
        $this->expectExceptionMessageIs('Template syntax error on line 1: The array spread cannot have a type for the driver "sqlite". Only pgsql requires it.');

        $this->sql->render('SELECT 1 WHERE id IN ({{ ...$ids<bigint> }})', ['ids' => [1]]);
    }
}
