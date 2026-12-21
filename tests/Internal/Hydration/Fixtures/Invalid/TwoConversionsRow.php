<?php

declare(strict_types=1);

namespace ExplicitSql\Tests\Internal\Hydration\Fixtures\Invalid;

/**
 * #[Json] と #[Cast] を併用したデータクラス(定義の誤り)。
 */
final class TwoConversionsRow
{
    /** #[Json] と #[Cast] */
    #[\ExplicitSql\Attributes\Json]
    #[\ExplicitSql\Attributes\Cast(\ExplicitSql\Tests\Internal\Types\Fixtures\UpperCaster::class)]
    public string $value;
}
