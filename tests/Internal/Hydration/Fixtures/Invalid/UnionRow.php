<?php

declare(strict_types=1);

namespace ExplicitSql\Tests\Internal\Hydration\Fixtures\Invalid;

/**
 * ユニオン型のプロパティを持つデータクラス(定義の誤り)。
 */
final class UnionRow
{
    /** ユニオン型 */
    public int|string $value;
}
