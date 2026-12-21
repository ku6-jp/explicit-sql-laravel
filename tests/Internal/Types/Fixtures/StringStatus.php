<?php

declare(strict_types=1);

namespace ExplicitSql\Tests\Internal\Types\Fixtures;

/**
 * 背後の値が string の enum(BackedEnumType のテストに使う)。
 *
 * '1' は、PHP の配列のキーでは int の 1 になる値であり、その場合でも正しく探せることを確かめるために置く。
 */
enum StringStatus: string
{
    /** 有効 */
    case Active = 'active';

    /** 数字だけの値 */
    case One = '1';
}
