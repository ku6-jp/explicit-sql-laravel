<?php

declare(strict_types=1);

namespace ExplicitSql;

use ExplicitSql\Exceptions\MigrationDefinitionException;

/**
 * SQL で書くマイグレーションの基底クラス(requirements.md 6章、design.md 7.1)。
 *
 * SQL はクラス定数 `SQL` に Nowdoc で書く。1つのマイグレーションには SQL を1文だけ書く(規約)。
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
 * - SQL は prepare せずに、書いたとおりに DB に送る(`unprepared()`)。
 * - トランザクションで包まない(`CREATE INDEX CONCURRENTLY` などを書けるようにするため)。
 * - 前進のみとし、ロールバック(`down()`)は例外とする。
 */
abstract class SqlMigration extends \Illuminate\Database\Migrations\Migration
{
    /**
     * トランザクションで包むか(Laravel の Migrator が読む)。1ファイル1文のため、包まない(requirements.md 6章)。
     *
     * @var bool
     */
    public $withinTransaction = false;

    /**
     * 定数 `SQL` を、書いたとおりに DB に送る。
     *
     * @throws MigrationDefinitionException 定数 `SQL` がない、private である、文字列でない、空白だけである場合
     */
    public function up(): void
    {
        $sql = $this->sql();

        // Laravel の Migrator は、マイグレーションのファイルが返したオブジェクトを使い、up() を引数なしで呼ぶため、
        // コンストラクタでもメソッドでも注入できない。そのため、コンテナから取得する(requirements.md 2章、6章)。
        // 接続名が null なら既定の接続になる。Migrator は up() を呼ぶ間、既定の接続を実行対象の接続に切り替えている
        $resolver = \Illuminate\Container\Container::getInstance()->make(\Illuminate\Database\ConnectionResolverInterface::class);
        $resolver->connection($this->getConnection())->unprepared($sql);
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
     * 定数 `SQL` を読み、検査する。
     *
     * @return literal-string SQL
     *
     * @throws MigrationDefinitionException 定数 `SQL` がない、private である、文字列でない、空白だけである場合
     */
    private function sql(): string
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
        if (!is_string($sql)) {
            throw new MigrationDefinitionException(sprintf('The constant SQL of the migration %s must be a string, but %s is given.', $this->name(), get_debug_type($sql)));
        }

        if (trim($sql) === '') {
            throw new MigrationDefinitionException(sprintf('The constant SQL of the migration %s is empty.', $this->name()));
        }

        // Laravel の unprepared() は literal-string を受け取る。定数の値は、利用者がソースコードに書いたものであり、実行時に組み立てた文字列ではない
        /** @var literal-string $sql */
        return $sql;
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
