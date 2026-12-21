<?php

declare(strict_types=1);

namespace ExplicitSql\Tests\Internal\Template\Fixtures;

/**
 * 部品の解決のテストで、トレイトに定義した部品を確かめるためのトレイト。
 */
trait FragmentTrait
{
    // @mago-expect lint:missing-docs
    /** トレイトに定義した部品 */
    #[\ExplicitSql\Attributes\Fragment]
    protected const string FROM_TRAIT = 'from_trait';
}
