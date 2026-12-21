<?php

declare(strict_types=1);

namespace ExplicitSql\Attributes;

/**
 * 行を返さない SQL を実行し、影響を受けた行数を返すメソッドを自動実装する。戻り値の型は int か void(requirements.md 3.3)。`SqlExecutor::execute()` と同じ動作をする。
 *
 * `#[AutoImplement]` を付けたクラスやインターフェースの、抽象メソッドに付ける。テンプレートの変数には、同じ名前の引数を割り当てる。
 */
#[\Attribute(\Attribute::TARGET_METHOD)]
final readonly class Execute
{
    /**
     * 実行する SQL を指定する。
     *
     * @param string $sql SQL のテンプレート(Nowdoc で書く)
     */
    public function __construct(
        public string $sql,
    ) {}
}
