<?php

declare(strict_types=1);

namespace ExplicitSql\Tests\Internal\Binding\Fixtures;

/**
 * 値を持たない enum(バインドできないことを確かめる)。
 */
enum PureStatus
{
    /** 有効 */
    case Active;
}
