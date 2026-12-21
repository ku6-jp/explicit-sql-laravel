<?php

declare(strict_types=1);

namespace ExplicitSql\Tests\Internal\Hydration\Fixtures\Invalid;

/**
 * #[Json] のない配列のプロパティを持つデータクラス(定義の誤り)。
 */
final class ArrayRow
{
    /**
     * #[Json] のない配列
     *
     * @var list<int>
     */
    public array $values;
}
