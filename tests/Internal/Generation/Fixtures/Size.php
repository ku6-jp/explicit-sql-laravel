<?php

declare(strict_types=1);

namespace ExplicitSql\Tests\Internal\Generation\Fixtures;

/**
 * 背後の値が文字列の enum(引数の既定値のテストに使う)。
 */
enum Size: string
{
    /** 小 */
    case Small = 'small';

    /** 大 */
    case Large = 'large';
}
