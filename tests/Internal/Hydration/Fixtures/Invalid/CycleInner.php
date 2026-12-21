<?php

declare(strict_types=1);

namespace ExplicitSql\Tests\Internal\Hydration\Fixtures\Invalid;

/**
 * CycleRow を埋め込むクラス(定義の誤り)。
 */
final class CycleInner
{
    /** 外側のクラスを埋め込む */
    #[\ExplicitSql\Attributes\Embedded(prefix: 'outer_')]
    public ?CycleRow $outer;
}
