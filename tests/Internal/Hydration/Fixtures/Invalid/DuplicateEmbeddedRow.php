<?php

declare(strict_types=1);

namespace ExplicitSql\Tests\Internal\Hydration\Fixtures\Invalid;

/**
 * 同じクラスを接頭辞なしで2つ埋め込んだデータクラス(定義の誤り)。
 */
final class DuplicateEmbeddedRow
{
    /** 住所 */
    #[\ExplicitSql\Attributes\Embedded]
    public \ExplicitSql\Tests\Internal\Hydration\Fixtures\Address $home;

    /** 接頭辞を付け忘れた住所 */
    #[\ExplicitSql\Attributes\Embedded]
    public \ExplicitSql\Tests\Internal\Hydration\Fixtures\Address $work;
}
