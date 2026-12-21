<?php

declare(strict_types=1);

namespace ExplicitSql\Tests\Migrations;

use ExplicitSql\Exceptions\MigrationDefinitionException;
use ExplicitSql\Exceptions\RollbackNotSupportedException;
use ExplicitSql\SqlMigration;

/**
 * SQL で書くマイグレーション(requirements.md 6章、design.md 7.1)。Laravel の Migrator(artisan migrate)で実行して確かめる。
 */
final class SqlMigrationTest extends \ExplicitSql\Tests\LaravelTestCase
{
    /** マイグレーションのファイルを置いたディレクトリ */
    private const string FIXTURES = __DIR__ . '/Fixtures';

    /**
     * migrate は、定数 SQL を書いたとおりに実行し、実行履歴に記録する。型のない定数も使える。
     */
    public function testMigrate(): void
    {
        $this->command('migrate', ['--path' => self::FIXTURES . '/valid', '--realpath' => true])->assertSuccessful();

        self::assertSame(['id', 'name', 'price'], $this->connection()->getSchemaBuilder()->getColumnListing('items'));
        self::assertSame(2, $this->connection()->table('migrations')->count());
    }

    /**
     * `$connection` を指定したマイグレーションは、その接続で実行する。
     */
    public function testConnection(): void
    {
        $this->command('migrate', ['--path' => self::FIXTURES . '/other', '--realpath' => true])->assertSuccessful();

        self::assertTrue($this->connection('other')->getSchemaBuilder()->hasTable('other_items'));
        self::assertFalse($this->connection()->getSchemaBuilder()->hasTable('other_items'));
    }

    /**
     * migrate --pretend は、SQL を表示するだけで実行しない。
     */
    public function testPretend(): void
    {
        $this
            ->command('migrate', ['--path' => self::FIXTURES . '/rollback', '--realpath' => true, '--pretend' => true])
            ->expectsOutputToContain('CREATE TABLE items (id integer PRIMARY KEY)')
            ->assertSuccessful();

        self::assertFalse($this->connection()->getSchemaBuilder()->hasTable('items'));
    }

    /**
     * ロールバックは例外とし、DB と実行履歴の記録をそのまま残す。
     *
     * @param string $command ロールバックするコマンド
     */
    #[\PHPUnit\Framework\Attributes\TestWith(['migrate:rollback'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['migrate:reset'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['migrate:refresh'])]
    public function testRollback(string $command): void
    {
        $options = ['--path' => self::FIXTURES . '/rollback', '--realpath' => true];
        $this->command('migrate', $options)->assertSuccessful();

        try {
            $this->command($command, $options)->run();
            self::fail('The exception was not thrown.');
        } catch (RollbackNotSupportedException $e) {
            self::assertStringContainsString('Rolling back is not supported by SqlMigration (' . self::FIXTURES . '/rollback/2026_01_01_000000_create_items.php).', $e->getMessage());
        }

        self::assertTrue($this->connection()->getSchemaBuilder()->hasTable('items'));
        self::assertSame(1, $this->connection()->table('migrations')->count());
    }

    /**
     * migrate:fresh は、down() を使わないため動作する。
     */
    public function testFresh(): void
    {
        $options = ['--path' => self::FIXTURES . '/rollback', '--realpath' => true];
        $this->command('migrate', $options)->assertSuccessful();

        $this->command('migrate:fresh', $options)->assertSuccessful();

        self::assertTrue($this->connection()->getSchemaBuilder()->hasTable('items'));
    }

    /**
     * トランザクションで包まない。
     */
    public function testNotWithinTransaction(): void
    {
        $migration = new class extends SqlMigration {
            protected const string SQL = 'SELECT 1';
        };

        self::assertFalse($migration->withinTransaction);
    }

    /**
     * 定数 SQL の誤りは、定義の誤りとする。
     *
     * @param SqlMigration $migration マイグレーション
     * @param non-empty-string $message 例外のメッセージ(ファイルのパスの後ろ)
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('invalidMigrations')]
    public function testInvalid(SqlMigration $migration, string $message): void
    {
        try {
            $migration->up();
            self::fail('The exception was not thrown.');
        } catch (MigrationDefinitionException $e) {
            self::assertStringStartsWith('The ', $e->getMessage());
            self::assertStringContainsString(__FILE__, $e->getMessage());
            self::assertStringEndsWith($message, $e->getMessage());
        }
    }

    /**
     * 定数 SQL の誤りの例。
     *
     * @return iterable<string, array{SqlMigration, non-empty-string}> マイグレーションと、例外のメッセージの末尾
     */
    public static function invalidMigrations(): iterable
    {
        yield '定数がない' => [new class extends SqlMigration {}, " must define the constant SQL (protected const string SQL = <<<'SQL' ... SQL;)."];
        yield 'private' => [
            new class extends SqlMigration {
                private const string SQL = 'SELECT 1';
            },
            ' must be protected or public, not private.',
        ];
        yield '文字列でない' => [
            new class extends SqlMigration {
                protected const int SQL = 1;
            },
            ' must be a string, but int is given.',
        ];
        yield '空白だけ' => [
            new class extends SqlMigration {
                protected const string SQL = " \n ";
            },
            ' is empty.',
        ];
    }
}
