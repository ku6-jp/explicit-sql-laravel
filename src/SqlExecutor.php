<?php

declare(strict_types=1);

namespace ExplicitSql;

use ExplicitSql\Internal\Execution\Executor;

/**
 * SQL のテンプレートを実行する(requirements.md 3.1)。DAO の中では `$this->sql` として使う。
 *
 * 通常はコンテナが既定の接続で作って注入する。DAO のコンストラクタ(`Dao`)が、DAO のクラスと `#[Connection]` の接続に結び付ける。
 *
 * - fetch 系は読み込み用の接続を使う。ForWrite 版は書き込み用の接続を使い、実行後に書き込みがあったことを Laravel に通知する。
 * - execute は、常に書き込み用の接続を使う。
 */
final readonly class SqlExecutor
{
    /** 実行の流れ(内部実装) */
    private Executor $executor;

    /**
     * 作る。
     *
     * @param \Illuminate\Database\Connection $connection SQL を実行する Laravel の接続
     * @param \Illuminate\Database\DatabaseManager $databases DAO の `#[Connection]` で接続を切り替えるためのもの
     * @param \DateTimeZone $timezone アプリケーションのタイムゾーン(`config/app.php` の `timezone`)
     */
    public function __construct(
        \Illuminate\Database\Connection $connection,
        \Illuminate\Database\DatabaseManager $databases,
        \DateTimeZone $timezone,
    ) {
        $this->executor = new Executor(\ExplicitSql\Internal\Execution\Engine::shared(), $connection, $databases, $timezone);
    }

    /**
     * 行を返す SQL を実行し、1行をデータクラスに変換して返す。0行なら null を返す。2行以上なら例外とする。
     *
     * @template T of object
     *
     * @param class-string<T> $class データクラス
     * @param string $sql SQL のテンプレート
     * @param array<string, mixed> $params パラメータ(変数名 => 値)
     *
     * @return ?T データクラスのインスタンス。0行なら null
     *
     * @throws Exceptions\ExplicitSqlException テンプレート、パラメータ、データクラスの誤り、結果が合わない場合
     */
    public function fetchOne(string $class, string $sql, array $params = []): ?object
    {
        return $this->executor->fetchOne($class, $this->executor->resolve($sql), $params, false);
    }

    /**
     * fetchOne を、書き込み用の接続で実行する。実行後に、書き込みがあったことを Laravel に通知する。
     *
     * @template T of object
     *
     * @param class-string<T> $class データクラス
     * @param string $sql SQL のテンプレート
     * @param array<string, mixed> $params パラメータ(変数名 => 値)
     *
     * @return ?T データクラスのインスタンス。0行なら null
     *
     * @throws Exceptions\ExplicitSqlException テンプレート、パラメータ、データクラスの誤り、結果が合わない場合
     */
    public function fetchOneForWrite(string $class, string $sql, array $params = []): ?object
    {
        return $this->executor->fetchOne($class, $this->executor->resolve($sql), $params, true);
    }

    /**
     * 行を返す SQL を実行し、全行をデータクラスに変換して返す。
     *
     * @template T of object
     *
     * @param class-string<T> $class データクラス
     * @param string $sql SQL のテンプレート
     * @param array<string, mixed> $params パラメータ(変数名 => 値)
     *
     * @return list<T> データクラスのインスタンス
     *
     * @throws Exceptions\ExplicitSqlException テンプレート、パラメータ、データクラスの誤り、結果が合わない場合
     */
    public function fetchAll(string $class, string $sql, array $params = []): array
    {
        return $this->executor->fetchAll($class, $this->executor->resolve($sql), $params, false);
    }

    /**
     * fetchAll を、書き込み用の接続で実行する。実行後に、書き込みがあったことを Laravel に通知する。
     *
     * @template T of object
     *
     * @param class-string<T> $class データクラス
     * @param string $sql SQL のテンプレート
     * @param array<string, mixed> $params パラメータ(変数名 => 値)
     *
     * @return list<T> データクラスのインスタンス
     *
     * @throws Exceptions\ExplicitSqlException テンプレート、パラメータ、データクラスの誤り、結果が合わない場合
     */
    public function fetchAllForWrite(string $class, string $sql, array $params = []): array
    {
        return $this->executor->fetchAll($class, $this->executor->resolve($sql), $params, true);
    }

    /**
     * 1行1カラムの値を、指定した型に変換して返す(例: `fetchValue('int', 'SELECT COUNT(*) FROM users')`)。
     *
     * 2行以上、2カラム以上なら例外とする。0行や NULL は、型が nullable(`'?int'` など)なら null を返し、そうでなければ例外とする。
     *
     * @param string $type 型(`'int'`、`'?string'`、`DateTimeImmutable::class` など。PHP の型の宣言と同じ書き方)
     * @param string $sql SQL のテンプレート
     * @param array<string, mixed> $params パラメータ(変数名 => 値)
     *
     * @return mixed 変換した値
     *
     * @throws Exceptions\ExplicitSqlException テンプレート、パラメータ、型の誤り、結果が合わない場合
     */
    public function fetchValue(string $type, string $sql, array $params = []): mixed
    {
        return $this->executor->fetchValue($type, $this->executor->resolve($sql), $params, false);
    }

    /**
     * fetchValue を、書き込み用の接続で実行する(例: `INSERT ... RETURNING id`)。実行後に、書き込みがあったことを Laravel に通知する。
     *
     * @param string $type 型(`'int'`、`'?string'`、`DateTimeImmutable::class` など。PHP の型の宣言と同じ書き方)
     * @param string $sql SQL のテンプレート
     * @param array<string, mixed> $params パラメータ(変数名 => 値)
     *
     * @return mixed 変換した値
     *
     * @throws Exceptions\ExplicitSqlException テンプレート、パラメータ、型の誤り、結果が合わない場合
     */
    public function fetchValueForWrite(string $type, string $sql, array $params = []): mixed
    {
        return $this->executor->fetchValue($type, $this->executor->resolve($sql), $params, true);
    }

    /**
     * 1カラムの値を、全行分の配列として、指定した型に変換して返す(例: `SELECT id FROM ...` → `[1, 2, 3]`)。2カラム以上なら例外とする。
     *
     * @param string $type 要素の型(`'int'`、`'?string'` など。PHP の型の宣言と同じ書き方)
     * @param string $sql SQL のテンプレート
     * @param array<string, mixed> $params パラメータ(変数名 => 値)
     *
     * @return list<mixed> 変換した値
     *
     * @throws Exceptions\ExplicitSqlException テンプレート、パラメータ、型の誤り、結果が合わない場合
     */
    public function fetchColumn(string $type, string $sql, array $params = []): array
    {
        return $this->executor->fetchColumn($type, $this->executor->resolve($sql), $params, false);
    }

    /**
     * fetchColumn を、書き込み用の接続で実行する。実行後に、書き込みがあったことを Laravel に通知する。
     *
     * @param string $type 要素の型(`'int'`、`'?string'` など。PHP の型の宣言と同じ書き方)
     * @param string $sql SQL のテンプレート
     * @param array<string, mixed> $params パラメータ(変数名 => 値)
     *
     * @return list<mixed> 変換した値
     *
     * @throws Exceptions\ExplicitSqlException テンプレート、パラメータ、型の誤り、結果が合わない場合
     */
    public function fetchColumnForWrite(string $type, string $sql, array $params = []): array
    {
        return $this->executor->fetchColumn($type, $this->executor->resolve($sql), $params, true);
    }

    /**
     * 行を返す SQL を実行し、1行ずつデータクラスに変換して返すジェネレータを返す。
     *
     * SQL は、このメソッドを呼んだ時点で実行する。ジェネレータは1回だけ回せる。
     * DB のドライバが結果全体をメモリに読み込む場合があるため、大量の行にはキーセット方式での分割も検討すること(requirements.md 3.1)。
     *
     * @template T of object
     *
     * @param class-string<T> $class データクラス
     * @param string $sql SQL のテンプレート
     * @param array<string, mixed> $params パラメータ(変数名 => 値)
     *
     * @return \Generator<int, T, mixed, void> データクラスのインスタンスを1つずつ返すジェネレータ
     *
     * @throws Exceptions\ExplicitSqlException テンプレート、パラメータ、データクラスの誤り、結果が合わない場合
     */
    public function fetchIterator(string $class, string $sql, array $params = []): \Generator
    {
        return $this->executor->fetchIterator($class, $this->executor->resolve($sql), $params, false);
    }

    /**
     * fetchIterator を、書き込み用の接続で実行する。実行後に、書き込みがあったことを Laravel に通知する。
     *
     * @template T of object
     *
     * @param class-string<T> $class データクラス
     * @param string $sql SQL のテンプレート
     * @param array<string, mixed> $params パラメータ(変数名 => 値)
     *
     * @return \Generator<int, T, mixed, void> データクラスのインスタンスを1つずつ返すジェネレータ
     *
     * @throws Exceptions\ExplicitSqlException テンプレート、パラメータ、データクラスの誤り、結果が合わない場合
     */
    public function fetchIteratorForWrite(string $class, string $sql, array $params = []): \Generator
    {
        return $this->executor->fetchIterator($class, $this->executor->resolve($sql), $params, true);
    }

    /**
     * 行を返さない SQL を実行し、影響を受けた行数を返す。常に書き込み用の接続を使う。
     *
     * @param string $sql SQL のテンプレート
     * @param array<string, mixed> $params パラメータ(変数名 => 値)
     *
     * @return int 影響を受けた行数
     *
     * @throws Exceptions\ExplicitSqlException テンプレート、パラメータの誤り
     */
    public function execute(string $sql, array $params = []): int
    {
        return $this->executor->execute($this->executor->resolve($sql), $params);
    }

    /**
     * テンプレートを、SQL とバインド値に変換する。SQL は実行せず、DB にも接続しない(requirements.md 3.2「変換結果の確認」)。
     *
     * @param string $sql SQL のテンプレート
     * @param array<string, mixed> $params パラメータ(変数名 => 値)
     *
     * @return RenderedSql SQL とバインド値(型の変換を済ませた、実際に DB に渡す値)
     *
     * @throws Exceptions\ExplicitSqlException テンプレート、パラメータの誤り
     */
    public function render(string $sql, array $params = []): RenderedSql
    {
        return $this->executor->render($this->executor->resolve($sql), $params);
    }

    /**
     * DAO のクラスに結び付けた SqlExecutor を返す。`Dao` のコンストラクタが使う(design.md 4.6)。
     *
     * 部品(`#[Fragment]`)を探すクラスを結び付け、`#[Connection]` の指定があればその接続に切り替える。この SqlExecutor は変えない。
     *
     * @param class-string $class DAO のクラス
     *
     * @return self 結び付けた SqlExecutor
     *
     * @throws Exceptions\DaoDefinitionException 異なる接続名が2つ以上ある場合
     *
     * @internal
     */
    public function forDao(string $class): self
    {
        return clone($this, ['executor' => $this->executor->forDao($class)]);
    }

    /**
     * 内部の実行の流れを返す。生成した DAO のコードが使う(design.md 5.2)。
     *
     * @return Executor 実行の流れ
     *
     * @internal
     */
    public function internal(): Executor
    {
        return $this->executor;
    }
}
