<?php

declare(strict_types=1);

namespace ExplicitSql\Attributes;

/**
 * FetchOne を、書き込み用の接続で実行するメソッドを自動実装する(requirements.md 3.3)。`SqlExecutor::fetchOneForWrite()` と同じ動作をする。
 *
 * `#[AutoImplement]` を付けたクラスやインターフェースの、抽象メソッドに付ける。テンプレートの変数には、同じ名前の引数を割り当てる。
 */
#[\Attribute(\Attribute::TARGET_METHOD)]
final readonly class FetchOneForWrite
{
    /**
     * 実行する SQL を指定する。
     *
     * @param class-string $class 結果のデータクラス
     * @param string $sql SQL のテンプレート(Nowdoc で書く)
     */
    public function __construct(
        public string $class,
        public string $sql,
    ) {}
}
