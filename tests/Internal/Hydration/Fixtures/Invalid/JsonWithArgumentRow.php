<?php

declare(strict_types=1);

namespace ExplicitSql\Tests\Internal\Hydration\Fixtures\Invalid;

/**
 * #[Json] に引数を渡したデータクラス(定義の誤り。以前の書き方)。
 */
final class JsonWithArgumentRow
{
    /**
     * 引数を渡した #[Json]
     *
     * @var list<\ExplicitSql\Tests\Internal\Hydration\Fixtures\Address>
     */
    // 定義の誤りを確かめるため、わざと引数を渡している
    // @mago-expect analysis:too-many-arguments
    #[\ExplicitSql\Attributes\Json(\ExplicitSql\Tests\Internal\Hydration\Fixtures\Address::class)]
    public array $addresses;
}
