<?php

declare(strict_types=1);

namespace ExplicitSql\Tests\Internal\Types\Fixtures;

/**
 * 背後の値が int の enum(BackedEnumType のテストに使う)。
 */
enum IntStatus: int
{
    /** 有効 */
    case Active = 1;

    /** 無効 */
    case Inactive = 0;
}
