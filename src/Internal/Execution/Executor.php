<?php

declare(strict_types=1);

namespace ExplicitSql\Internal\Execution;

use ExplicitSql\Exceptions\ResultMappingException;
use ExplicitSql\Internal\Types\Context;
use Illuminate\Database\Connection;

/**
 * SqlExecutor の実行の流れ(design.md 4.1、4.6)。`SqlExecutor::internal()` が返し、生成したコードからも使う。
 *
 * 実行系のメソッドは、テンプレートの文字列ではなく、部品の解決の結果(④の結果)を受け取る。
 *
 * @phpstan-import-type Resolution from \ExplicitSql\Internal\Template\Node
 *
 * @internal
 */
final readonly class Executor
{
    /** 取得系のメソッドで使う取り出し方(design.md 4.2) */
    private const array FETCH_USING = [\PDO::FETCH_NAMED];

    /** 型の変換に使う、接続ごとの情報 */
    public Context $context;

    /**
     * 作る。
     *
     * @param Engine $engine キャッシュを持つ部品
     * @param Connection $connection SQL を実行する接続
     * @param \Illuminate\Database\DatabaseManager $databases 接続を切り替えるためのもの(`#[Connection]`)
     * @param \DateTimeZone $timezone アプリケーションのタイムゾーン
     * @param ?class-string $class 部品を探すクラス(結び付けた DAO のクラス)。結び付けていなければ null
     */
    public function __construct(
        private Engine $engine,
        private Connection $connection,
        private \Illuminate\Database\DatabaseManager $databases,
        private \DateTimeZone $timezone,
        private ?string $class = null,
    ) {
        $this->context = new Context($connection->getDriverName(), $timezone);
    }

    /**
     * DAO のクラスに結び付けた Executor を作る。`#[Connection]` の指定があれば、その接続に切り替える(design.md 4.6)。
     *
     * @param class-string $class DAO のクラス
     *
     * @return self 結び付けた Executor
     *
     * @throws \ExplicitSql\Exceptions\DaoDefinitionException 異なる接続名が2つ以上ある場合
     */
    public function forDao(string $class): self
    {
        $name = $this->engine->connections->name($class);
        $connection =
            $name === null || $name === $this->connection->getName()
                ? $this->connection
                : $this->databases->connection($name);

        return new self($this->engine, $connection, $this->databases, $this->timezone, $class);
    }

    /**
     * テンプレートの文字列を解析し(キャッシュ)、部品を解決し、配列の展開をドライバと照らし合わせる。
     *
     * @param string $template テンプレートの文字列
     *
     * @return Resolution 部品の解決の結果
     *
     * @throws \ExplicitSql\Exceptions\SqlTemplateSyntaxException テンプレートの構文や部品が誤っている場合、配列の展開がドライバに合わない場合
     */
    public function resolve(string $template): array
    {
        $resolution = $this->engine->resolver->resolve($this->engine->parser->parse($template), $this->class);
        SpreadTyping::check($resolution, $this->context->driver);

        return $resolution;
    }

    /**
     * SQL とバインド値を作る。SQL は実行しない(requirements.md 3.2「変換結果の確認」)。
     *
     * @param Resolution $resolution 部品の解決の結果
     * @param array<array-key, mixed> $params パラメータ(変数名 => 値)
     * @param ?string $method 自動実装のメソッド(`クラス名::メソッド名`。誤りのメッセージに付ける)。手書きの実装では null
     *
     * @return \ExplicitSql\RenderedSql SQL とバインド値
     *
     * @throws \ExplicitSql\Exceptions\SqlTemplateParameterException パラメータが誤っている場合、値を変換できない場合
     */
    public function render(array $resolution, array $params, ?string $method = null): \ExplicitSql\RenderedSql
    {
        try {
            $expansion = $this->engine->expander->expand($resolution, $params);

            return new \ExplicitSql\RenderedSql($expansion->sql, $this->engine->binder->bind($expansion->values, $this->context));
        } catch (\ExplicitSql\Exceptions\SqlTemplateParameterException $e) {
            throw $method === null ? $e : $e->withMethod($method);
        }
    }

    /**
     * 行を返す SQL を実行し、1行をデータクラスに変換して返す。0行なら null を返す。
     *
     * @template T of object
     *
     * @param class-string<T> $class データクラス
     * @param Resolution $resolution 部品の解決の結果
     * @param array<array-key, mixed> $params パラメータ(変数名 => 値)
     * @param bool $forWrite 書き込み用の接続を使うか(ForWrite 版)
     * @param ?string $method 自動実装のメソッド(`クラス名::メソッド名`。誤りのメッセージに付ける)。手書きの実装では null
     *
     * @return ?T データクラスのインスタンス。0行なら null
     *
     * @throws ResultMappingException 2行以上の場合、結果がデータクラスに合わない場合
     */
    public function fetchOne(string $class, array $resolution, array $params, bool $forWrite, ?string $method = null): ?object
    {
        $rows = $this->select($resolution, $params, $forWrite, $method);
        if (count($rows) > 1) {
            throw new ResultMappingException(sprintf('fetchOne expects at most 1 row, but the result has %d rows. Add LIMIT 1 to the SQL if only the first row is needed.', count($rows)));
        }

        // 0行でも、データクラスの定義の誤りに気づけるように、Hydrator に渡す
        return $this->engine->hydrator->all($class, $rows, $this->context)[0] ?? null;
    }

    /**
     * 行を返す SQL を実行し、全行をデータクラスに変換して返す。
     *
     * @template T of object
     *
     * @param class-string<T> $class データクラス
     * @param Resolution $resolution 部品の解決の結果
     * @param array<array-key, mixed> $params パラメータ(変数名 => 値)
     * @param bool $forWrite 書き込み用の接続を使うか(ForWrite 版)
     * @param ?string $method 自動実装のメソッド(`クラス名::メソッド名`。誤りのメッセージに付ける)。手書きの実装では null
     *
     * @return list<T> データクラスのインスタンス
     *
     * @throws ResultMappingException 結果がデータクラスに合わない場合
     */
    public function fetchAll(string $class, array $resolution, array $params, bool $forWrite, ?string $method = null): array
    {
        return $this->engine->hydrator->all($class, $this->select($resolution, $params, $forWrite, $method), $this->context);
    }

    /**
     * 1行1カラムの値を、指定した型に変換して返す。0行なら、型が nullable の場合に null を返す。
     *
     * @param string $type 型の文字列(`?int` など)
     * @param Resolution $resolution 部品の解決の結果
     * @param array<array-key, mixed> $params パラメータ(変数名 => 値)
     * @param bool $forWrite 書き込み用の接続を使うか(ForWrite 版)
     * @param ?string $method 自動実装のメソッド(`クラス名::メソッド名`。誤りのメッセージに付ける)。手書きの実装では null
     *
     * @return mixed 変換した値
     *
     * @throws \ExplicitSql\Exceptions\DataClassDefinitionException 型の文字列が誤っている場合
     * @throws ResultMappingException 2行以上、2カラム以上の場合、値を変換できない場合、型が nullable でないのに0行や NULL の場合
     */
    public function fetchValue(string $type, array $resolution, array $params, bool $forWrite, ?string $method = null): mixed
    {
        $rows = $this->select($resolution, $params, $forWrite, $method);
        if ($rows === []) {
            return $this->engine->hydrator->noRow($type);
        }

        if (count($rows) > 1) {
            throw new ResultMappingException(sprintf("Cannot convert the result to '%s': fetchValue expects at most 1 row, but the result has %d rows.", $type, count($rows)));
        }

        return $this->engine->hydrator->value($type, self::onlyColumn($type, 'fetchValue', $rows[0]), $this->context);
    }

    /**
     * 1カラムの値を、全行分の配列として、指定した型に変換して返す。
     *
     * @param string $type 要素の型の文字列(`?int` など)
     * @param Resolution $resolution 部品の解決の結果
     * @param array<array-key, mixed> $params パラメータ(変数名 => 値)
     * @param bool $forWrite 書き込み用の接続を使うか(ForWrite 版)
     * @param ?string $method 自動実装のメソッド(`クラス名::メソッド名`。誤りのメッセージに付ける)。手書きの実装では null
     *
     * @return list<mixed> 変換した値
     *
     * @throws \ExplicitSql\Exceptions\DataClassDefinitionException 型の文字列が誤っている場合
     * @throws ResultMappingException 2カラム以上の場合、値を変換できない場合、型が nullable でないのに NULL の場合
     */
    public function fetchColumn(string $type, array $resolution, array $params, bool $forWrite, ?string $method = null): array
    {
        $rows = $this->select($resolution, $params, $forWrite, $method);
        if ($rows === []) {
            $this->engine->hydrator->checkValueType($type);

            return [];
        }

        $values = [];
        foreach ($rows as $row) {
            $values[] = $this->engine->hydrator->value($type, self::onlyColumn($type, 'fetchColumn', $row), $this->context);
        }

        return $values;
    }

    /**
     * 行を返す SQL を実行し、1行ずつデータクラスに変換して返すジェネレータを返す。SQL は、このメソッドの中で実行する(requirements.md 3.1)。
     *
     * @template T of object
     *
     * @param class-string<T> $class データクラス
     * @param Resolution $resolution 部品の解決の結果
     * @param array<array-key, mixed> $params パラメータ(変数名 => 値)
     * @param bool $forWrite 書き込み用の接続を使うか(ForWrite 版)
     * @param ?string $method 自動実装のメソッド(`クラス名::メソッド名`。誤りのメッセージに付ける)。手書きの実装では null
     *
     * @return \Generator<int, T, mixed, void> データクラスのインスタンスを1つずつ返すジェネレータ
     *
     * @throws ResultMappingException 結果のカラムがデータクラスに合わない場合(値の変換の誤りは、ジェネレータを回したときに投げる)
     */
    public function fetchIterator(string $class, array $resolution, array $params, bool $forWrite, ?string $method = null): \Generator
    {
        $rendered = $this->render($resolution, $params, $method);
        $cursor = $this->connection->cursor($rendered->sql, $rendered->bindings, !$forWrite, self::FETCH_USING);

        // Laravel の cursor() は、回すまで SQL を実行しない。最初の1行を取り出して、ここで実行する
        /** @var array<array-key, mixed>|null $first */
        $first = $cursor->current();
        if ($forWrite) {
            $this->connection->recordsHaveBeenModified();
        }

        if ($first === null) {
            // 0行でも、データクラスの定義の誤りに気づけるように、Hydrator に渡す
            $this->engine->hydrator->all($class, [], $this->context);

            return self::rows($class, null, $cursor, $this->context);
        }

        return self::rows($class, $this->engine->hydrator->mapper($class, $first), $cursor, $this->context);
    }

    /**
     * 行を返さない SQL を実行し、影響を受けた行数を返す。常に書き込み用の接続を使う。
     *
     * @param Resolution $resolution 部品の解決の結果
     * @param array<array-key, mixed> $params パラメータ(変数名 => 値)
     * @param ?string $method 自動実装のメソッド(`クラス名::メソッド名`。誤りのメッセージに付ける)。手書きの実装では null
     *
     * @return int 影響を受けた行数
     */
    public function execute(array $resolution, array $params, ?string $method = null): int
    {
        $rendered = $this->render($resolution, $params, $method);

        // 書き込みの通知は、Laravel の affectingStatement() が行う(design.md 4.6)
        return $this->connection->affectingStatement($rendered->sql, $rendered->bindings);
    }

    /**
     * 行を返す SQL を実行し、全行を受け取る。
     *
     * @param Resolution $resolution 部品の解決の結果
     * @param array<array-key, mixed> $params パラメータ(変数名 => 値)
     * @param bool $forWrite 書き込み用の接続を使うか(ForWrite 版)
     * @param ?string $method 自動実装のメソッド(`クラス名::メソッド名`。誤りのメッセージに付ける)。手書きの実装では null
     *
     * @return list<array<array-key, mixed>> 結果の行(`PDO::FETCH_NAMED`)
     */
    private function select(array $resolution, array $params, bool $forWrite, ?string $method): array
    {
        $rendered = $this->render($resolution, $params, $method);

        /** @var list<array<array-key, mixed>> $rows FETCH_NAMED を指定したため、行は配列になる */
        $rows = $this->connection->select($rendered->sql, $rendered->bindings, !$forWrite, self::FETCH_USING);

        // 変換で例外になっても、書き込み用の接続で実行したことは変わらないため、変換の前に通知する(design.md 4.6)
        if ($forWrite) {
            $this->connection->recordsHaveBeenModified();
        }

        return $rows;
    }

    /**
     * fetchValue / fetchColumn の行から、ただ1つのカラムの値を取り出す。
     *
     * @param string $type 型の文字列(メッセージ用)
     * @param string $method メソッド名(メッセージ用)
     * @param array<array-key, mixed> $row 結果の行
     *
     * @return mixed カラムの値(同じ名前のカラムが複数あれば、FETCH_NAMED により配列になる)
     *
     * @throws ResultMappingException 2カラム以上の場合
     */
    private static function onlyColumn(string $type, string $method, array $row): mixed
    {
        if (count($row) !== 1) {
            throw new ResultMappingException(sprintf("Cannot convert the result to '%s': %s expects 1 column, but the result has %d columns.", $type, $method, count($row)));
        }

        return $row[array_key_first($row)];
    }

    /**
     * cursor() の残りの行を、1行ずつデータクラスに変換して返す。
     *
     * @template T of object
     *
     * @param class-string<T> $class データクラス
     * @param ?\ExplicitSql\Internal\Hydration\ResultMapper $mapper 1行ずつ変換する処理。0行なら null
     * @param \Generator<int, mixed> $cursor cursor() のジェネレータ(最初の1行を取り出したもの)
     * @param Context $context 接続ごとの情報
     *
     * @return \Generator<int, T, mixed, void> データクラスのインスタンスを1つずつ返すジェネレータ
     *
     * @throws ResultMappingException 結果の値を変換できない場合
     */
    private static function rows(string $class, ?\ExplicitSql\Internal\Hydration\ResultMapper $mapper, \Generator $cursor, Context $context): \Generator
    {
        if ($mapper === null) {
            return;
        }

        for (; $cursor->valid(); $cursor->next()) {
            /** @var array<array-key, mixed> $row FETCH_NAMED を指定したため、行は配列になる */
            $row = $cursor->current();
            /** @var T $object 計画は $class から組み立てたため、$class のインスタンスになる */
            $object = $mapper->map($row, $context);

            yield $object;
        }
    }
}
