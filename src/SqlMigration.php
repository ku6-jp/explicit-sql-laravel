<?php

declare(strict_types=1);

namespace ExplicitSql;

use ExplicitSql\Exceptions\MigrationDefinitionException;

/**
 * SQL で書くマイグレーションの基底クラス(requirements.md 6章、design.md 7.1)。
 *
 * SQL はクラス定数 `SQL` に Nowdoc で書く。複数の文を書く場合は、定数を文字列の配列(list)にし、1要素に1文を書く(規約)。
 *
 * ```php
 * return new class extends SqlMigration
 * {
 *     protected const string SQL = <<<'SQL'
 *         CREATE TABLE users (id bigint PRIMARY KEY, name text NOT NULL)
 *         SQL;
 * };
 * ```
 *
 * - SQL は prepare せずに、書いたとおりに DB に送る(`unprepared()`)。配列の場合は、要素を先頭から順に1つずつ送る。
 * - 既定ではトランザクションで包まない(`CREATE INDEX CONCURRENTLY` などを書けるようにするため)。
 *   包む場合は、Laravel の `$withinTransaction` を true にする(PostgreSQL と SQL Server だけで効く)。
 * - 前進のみとし、ロールバック(`down()`)は例外とする。
 */
abstract class SqlMigration extends \Illuminate\Database\Migrations\Migration
{
    /**
     * トランザクションで包むか(Laravel の Migrator が読む)。既定では包まない。利用者が true にできる(requirements.md 6章)。
     *
     * @var bool
     */
    public $withinTransaction = false;

    /**
     * 定数 `SQL` を、書いたとおりに DB に送る。配列の場合は、すべての要素を検査してから、先頭から順に1つずつ送る。
     *
     * @throws MigrationDefinitionException 定数 `SQL` がない、private である、文字列でも配列でもない、空白だけである場合。配列が空、list でない、要素が文字列でないか空白だけである場合
     */
    public function up(): void
    {
        $statements = $this->statements();

        // Laravel の Migrator は、マイグレーションのファイルが返したオブジェクトを使い、up() を引数なしで呼ぶため、
        // コンストラクタでもメソッドでも注入できない。そのため、コンテナから取得する(requirements.md 2章、6章)。
        // 接続名が null なら既定の接続になる。Migrator は up() を呼ぶ間、既定の接続を実行対象の接続に切り替えている
        $resolver = \Illuminate\Container\Container::getInstance()->make(\Illuminate\Database\ConnectionResolverInterface::class);
        $connection = $resolver->connection($this->getConnection());
        foreach ($statements as $sql) {
            $connection->unprepared($sql);
        }
    }

    /**
     * ロールバックは提供しないため、常に例外を投げる(requirements.md 6章)。
     *
     * 例外で処理を止めることで、Migrator が実行履歴の記録を削除しないようにする。
     *
     * @throws Exceptions\RollbackNotSupportedException 常に投げる
     */
    public function down(): never
    {
        throw new Exceptions\RollbackNotSupportedException(sprintf(
            'Rolling back is not supported by SqlMigration (%s). Write a new migration to revert the change. In development, use migrate:fresh instead of migrate:refresh.',
            $this->name(),
        ));
    }

    /**
     * 定数 `SQL` を読み、検査して、DB に送る SQL の list にする。
     *
     * すべての要素を検査してから返すため、実行を始めた後に定義の誤りで止まることはない。
     *
     * @return non-empty-list<literal-string> DB に送る順の SQL。定数が文字列なら、その1つだけ
     *
     * @throws MigrationDefinitionException 定数 `SQL` がない、private である、文字列でも配列でもない、空白だけである場合。配列が空、list でない、要素が文字列でないか空白だけである場合
     */
    private function statements(): array
    {
        $constant = new \ReflectionObject($this)->getReflectionConstant('SQL');
        if ($constant === false) {
            throw new MigrationDefinitionException(sprintf("The migration %s must define the constant SQL (protected const string SQL = <<<'SQL' ... SQL;).", $this->name()));
        }

        // 基底クラスから読めないため、private は誤りとする
        if ($constant->isPrivate()) {
            throw new MigrationDefinitionException(sprintf('The constant SQL of the migration %s must be protected or public, not private.', $this->name()));
        }

        /** @var mixed $sql */
        $sql = $constant->getValue();
        if (is_string($sql)) {
            if (trim($sql) === '') {
                throw new MigrationDefinitionException(sprintf('The constant SQL of the migration %s is empty.', $this->name()));
            }

            // Laravel の unprepared() は literal-string を受け取る。定数の値は、利用者がソースコードに書いたものであり、実行時に組み立てた文字列ではない
            /** @var literal-string $sql */
            return [$sql];
        }

        if (!is_array($sql)) {
            throw new MigrationDefinitionException(sprintf('The constant SQL of the migration %s must be a string or a list of strings, but %s is given.', $this->name(), get_debug_type($sql)));
        }

        if ($sql === []) {
            throw new MigrationDefinitionException(sprintf('The constant SQL of the migration %s is an empty array.', $this->name()));
        }

        if (!array_is_list($sql)) {
            throw new MigrationDefinitionException(sprintf('The constant SQL of the migration %s must be a list (keys 0, 1, 2, ... in order).', $this->name()));
        }

        $statements = [];
        /** @var mixed $statement 配列の要素(文字列であることは、この後で検査する) */
        foreach ($sql as $index => $statement) {
            if (!is_string($statement)) {
                throw new MigrationDefinitionException(sprintf('The element %d of the constant SQL of the migration %s must be a string, but %s is given.', $index, $this->name(), get_debug_type($statement)));
            }

            if (trim($statement) === '') {
                throw new MigrationDefinitionException(sprintf('The element %d of the constant SQL of the migration %s is empty.', $index, $this->name()));
            }

            // 文字列の場合と同じく、利用者がソースコードに書いた値である
            /** @var literal-string $statement */
            $statements[] = $statement;
        }

        return $statements;
    }

    /**
     * エラーのメッセージに使う、マイグレーションの名前を返す。
     *
     * @return string 無名クラスならファイルのパス、そうでなければクラス名
     */
    private function name(): string
    {
        $class = new \ReflectionObject($this);

        return $class->isAnonymous() ? (string) $class->getFileName() : $class->getName();
    }
}
