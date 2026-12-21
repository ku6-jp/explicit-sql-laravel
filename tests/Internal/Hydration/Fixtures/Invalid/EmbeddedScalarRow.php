<?php

declare(strict_types=1);

namespace ExplicitSql\Tests\Internal\Hydration\Fixtures\Invalid;

/**
 * #[Embedded] を int に付けたデータクラス(定義の誤り)。
 */
final class EmbeddedScalarRow
{
    /** クラスでない型の #[Embedded] */
    #[\ExplicitSql\Attributes\Embedded]
    public int $value;
}
