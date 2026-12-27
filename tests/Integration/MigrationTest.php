<?php

declare(strict_types=1);

namespace ExplicitSql\Tests\Integration;

use PHPUnit\Framework\Attributes\DataProvider;

/**
 * SQL で書くマイグレーションを、5つの DB で確かめる(requirements.md 6章、design.md 7.1)。
 */
final class MigrationTest extends IntegrationTestCase
{
    /** マイグレーションのファイルを置いたディレクトリ */
    private const string FIXTURES = __DIR__ . '/Fixtures/migrations';

    /**
     * 1つのマイグレーションに書いた複数の文を、すべて実行する(`unprepared()`)。
     *
     * @param string $driver ドライバ名
     */
    #[DataProvider('drivers')]
    public function testMultipleStatements(string $driver): void
    {
        $this->migrate($driver, 'multiple');

        self::assertSame([1, 2], $this->executor($driver)->fetchColumn('int', 'SELECT id FROM migrated ORDER BY id'));
    }

    /**
     * 定数を配列にすると、要素を先頭から順に実行する。
     *
     * @param string $driver ドライバ名
     */
    #[DataProvider('drivers')]
    public function testArray(string $driver): void
    {
        $this->migrate($driver, 'array');

        self::assertSame([10], $this->executor($driver)->fetchColumn('int', 'SELECT code FROM listed'));
    }

    /**
     * 途中の要素で失敗すると、既定(トランザクションで包まない)では、それより前の要素は巻き戻らない。実行履歴にも記録されない。
     *
     * @param string $driver ドライバ名
     */
    #[DataProvider('drivers')]
    public function testFailureWithoutTransaction(string $driver): void
    {
        $this->migrateFailing($driver, 'failing');

        self::assertTrue($this->connection($driver)->getSchemaBuilder()->hasTable('partial'));
        self::assertSame(0, $this->connection($driver)->table('migrations')->count());
    }

    /**
     * `$withinTransaction` を true にすると、Laravel がトランザクションで包む DB(PostgreSQL と SQL Server)では、前の要素も巻き戻る。
     * ほかの DB では、Laravel が包まないため、巻き戻らない。
     *
     * @param string $driver ドライバ名
     */
    #[DataProvider('drivers')]
    public function testFailureWithinTransaction(string $driver): void
    {
        $this->migrateFailing($driver, 'transaction');

        $rolledBack = in_array($driver, ['pgsql', 'sqlsrv'], true);
        self::assertSame(!$rolledBack, $this->connection($driver)->getSchemaBuilder()->hasTable('partial'));
        self::assertSame(0, $this->connection($driver)->table('migrations')->count());
    }

    /**
     * トランザクションで包まないため、PostgreSQL の `CREATE INDEX CONCURRENTLY` を実行できる。
     */
    public function testConcurrently(): void
    {
        $this->migrate('pgsql', 'multiple');
        $this->migrate('pgsql', 'concurrently');

        self::assertSame(1, $this->executor('pgsql')->fetchValue('int', "SELECT COUNT(*) FROM pg_indexes WHERE indexname = 'migrated_id'"));
    }

    /**
     * マイグレーションを実行する。`concurrently` 以外の前には、前のテストで作った表と実行履歴を消す。
     *
     * @param string $driver ドライバ名
     * @param string $directory FIXTURES の中のディレクトリ
     */
    private function migrate(string $driver, string $directory): void
    {
        if ($directory !== 'concurrently') {
            $this->dropTables($driver);
        }

        $this->command('migrate', ['--database' => $driver, '--path' => self::FIXTURES . '/' . $directory, '--realpath' => true])->assertSuccessful();
    }

    /**
     * 失敗するマイグレーションを実行し、DB のエラーで止まることを確かめる。前のテストで作った表と実行履歴は、先に消す。
     *
     * @param string $driver ドライバ名
     * @param string $directory FIXTURES の中のディレクトリ
     */
    private function migrateFailing(string $driver, string $directory): void
    {
        $this->dropTables($driver);

        try {
            $this->command('migrate', ['--database' => $driver, '--path' => self::FIXTURES . '/' . $directory, '--realpath' => true])->run();
            self::fail('The exception was not thrown.');
        } catch (\Illuminate\Database\QueryException $e) {
            // 2つ目の要素(同じ表を2回作る)が DB のエラーになる
            self::assertStringContainsString('partial', $e->getMessage());
        }
    }

    /**
     * テストで作る表と、実行履歴の表を消す。
     *
     * @param string $driver ドライバ名
     */
    private function dropTables(string $driver): void
    {
        foreach (['migrated', 'listed', 'partial', 'migrations'] as $table) {
            $this->connection($driver)->statement('DROP TABLE IF EXISTS ' . $table);
        }
    }
}
