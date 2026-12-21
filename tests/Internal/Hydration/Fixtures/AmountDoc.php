<?php

declare(strict_types=1);

namespace ExplicitSql\Tests\Internal\Hydration\Fixtures;

/**
 * JSON の中の、10進数と大きな整数を持つデータクラス。
 */
final readonly class AmountDoc
{
    /** 金額 */
    public \BcMath\Number $amount;

    /** 大きな整数 */
    public int $big;
}
