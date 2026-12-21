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
     * トランザクションで包まないため、PostgreSQL の `CREATE INDEX CONCURRENTLY` を実行できる。
     */
    public function testConcurrently(): void
    {
        $this->migrate('pgsql', 'multiple');
        $this->migrate('pgsql', 'concurrently');

        self::assertSame(1, $this->executor('pgsql')->fetchValue('int', "SELECT COUNT(*) FROM pg_indexes WHERE indexname = 'migrated_id'"));
    }

    /**
     * マイグレーションを実行する。`multiple` の前には、前のテストで作った表と実行履歴を消す。
     *
     * @param string $driver ドライバ名
     * @param string $directory FIXTURES の中のディレクトリ
     */
    private function migrate(string $driver, string $directory): void
    {
        if ($directory === 'multiple') {
            $this->connection($driver)->statement('DROP TABLE IF EXISTS migrated');
            $this->connection($driver)->statement('DROP TABLE IF EXISTS migrations');
        }

        $this->command('migrate', ['--database' => $driver, '--path' => self::FIXTURES . '/' . $directory, '--realpath' => true])->assertSuccessful();
    }
}
