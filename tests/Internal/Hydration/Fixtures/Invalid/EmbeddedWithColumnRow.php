<?php

declare(strict_types=1);

namespace ExplicitSql\Tests\Internal\Hydration\Fixtures\Invalid;

/**
 * #[Embedded] と #[Column] を併用したデータクラス(定義の誤り)。
 */
final class EmbeddedWithColumnRow
{
    /** #[Embedded] と #[Column] */
    #[\ExplicitSql\Attributes\Embedded]
    #[\ExplicitSql\Attributes\Column('a')]
    public \ExplicitSql\Tests\Internal\Hydration\Fixtures\Address $address;
}
