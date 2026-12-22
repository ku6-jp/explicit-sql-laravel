<?php

declare(strict_types=1);

namespace ExplicitSql\Tests\Internal\Generation\Fixtures;

/**
 * 部品だけを持つ親のインターフェース(インターフェースで宣言した DAO が、部品を受け継ぐことを確かめる)。
 */
interface ItemFragments
{
    // @mago-expect lint:missing-docs
    /**
     * ID で絞り込む条件。
     */
    #[\ExplicitSql\Attributes\Fragment]
    public const string BY_ID = 'id = {{ $id }}';
}
