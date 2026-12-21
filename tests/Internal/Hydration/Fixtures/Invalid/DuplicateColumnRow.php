<?php

declare(strict_types=1);

namespace ExplicitSql\Tests\Internal\Hydration\Fixtures\Invalid;

/**
 * 2つのプロパティに同じ #[Column] を指定したデータクラス(定義の誤り)。
 */
final class DuplicateColumnRow
{
    /** カラム x */
    #[\ExplicitSql\Attributes\Column('x')]
    public int $first;

    /** これもカラム x */
    #[\ExplicitSql\Attributes\Column('x')]
    public int $second;
}
