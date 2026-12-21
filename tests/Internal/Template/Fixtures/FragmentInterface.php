<?php

declare(strict_types=1);

namespace ExplicitSql\Tests\Internal\Template\Fixtures;

/**
 * 部品の解決のテストで、インターフェースに定義した部品を確かめるためのインターフェース。
 */
interface FragmentInterface
{
    // @mago-expect lint:missing-docs
    /** インターフェースに定義した部品 */
    #[\ExplicitSql\Attributes\Fragment]
    public const string FROM_INTERFACE = 'from_interface';
}
