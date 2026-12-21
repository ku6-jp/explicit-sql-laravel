<?php

declare(strict_types=1);

namespace ExplicitSql\Tests\Internal\Hydration\Fixtures\Invalid;

/**
 * #[JsonListOf] をクラスの型に付けたデータクラス(定義の誤り)。
 */
final class JsonListOnClassRow
{
    /** 配列でない型の #[JsonListOf] */
    #[\ExplicitSql\Attributes\JsonListOf(\ExplicitSql\Tests\Internal\Hydration\Fixtures\Address::class)]
    public \ExplicitSql\Tests\Internal\Hydration\Fixtures\Address $address;
}
