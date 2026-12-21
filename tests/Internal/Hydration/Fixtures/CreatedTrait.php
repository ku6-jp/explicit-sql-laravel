<?php

declare(strict_types=1);

namespace ExplicitSql\Tests\Internal\Hydration\Fixtures;

/**
 * プロパティを持つトレイト。
 */
trait CreatedTrait
{
    /** 作成者 */
    public string $createdBy;
}
