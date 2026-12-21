<?php

declare(strict_types=1);

namespace ExplicitSql\Attributes;

/**
 * FetchColumn を、書き込み用の接続で実行するメソッドを自動実装する(requirements.md 3.3)。`SqlExecutor::fetchColumnForWrite()` と同じ動作をする。
 *
 * `#[AutoImplement]` を付けたクラスやインターフェースの、抽象メソッドに付ける。テンプレートの変数には、同じ名前の引数を割り当てる。
 */
#[\Attribute(\Attribute::TARGET_METHOD)]
final readonly class FetchColumnForWrite
{
    /**
     * 実行する SQL を指定する。
     *
     * @param string $type 結果の型(`'int'`、`'?string'` など。PHP の型の宣言と同じ書き方)
     * @param string $sql SQL のテンプレート(Nowdoc で書く)
     */
    public function __construct(
        public string $type,
        public string $sql,
    ) {}
}
