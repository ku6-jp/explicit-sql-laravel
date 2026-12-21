<?php

declare(strict_types=1);

namespace ExplicitSql\Tests\Internal\Hydration\Fixtures\Invalid;

/**
 * 自分を含むクラスを埋め込むデータクラス(定義の誤り)。
 */
final class CycleRow
{
    /** 循環する埋め込み */
    #[\ExplicitSql\Attributes\Embedded(prefix: 'inner_')]
    public ?CycleInner $inner;
}
