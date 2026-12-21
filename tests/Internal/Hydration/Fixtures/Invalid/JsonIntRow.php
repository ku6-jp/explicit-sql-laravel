<?php

declare(strict_types=1);

namespace ExplicitSql\Tests\Internal\Hydration\Fixtures\Invalid;

/**
 * #[Json] を int に付けたデータクラス(定義の誤り)。
 */
final class JsonIntRow
{
    /** 配列でもクラスでもない型の #[Json] */
    #[\ExplicitSql\Attributes\Json]
    public int $value;
}
