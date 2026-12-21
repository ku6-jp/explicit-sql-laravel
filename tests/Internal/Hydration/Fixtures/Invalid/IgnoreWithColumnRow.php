<?php

declare(strict_types=1);

namespace ExplicitSql\Tests\Internal\Hydration\Fixtures\Invalid;

/**
 * #[Ignore] と #[Column] を併用したデータクラス(定義の誤り)。
 */
final class IgnoreWithColumnRow
{
    /** #[Ignore] と #[Column] */
    #[\ExplicitSql\Attributes\Ignore]
    #[\ExplicitSql\Attributes\Column('v')]
    public int $value = 0;
}
