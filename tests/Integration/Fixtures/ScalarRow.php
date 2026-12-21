<?php

declare(strict_types=1);

namespace ExplicitSql\Tests\Integration\Fixtures;

/**
 * scalars テーブルの行。同じカラムを、型を変えて受け取る。
 */
final class ScalarRow
{
    /** 真偽値 */
    public readonly bool $flag;

    /** int の範囲の大きな整数 */
    public readonly int $big;

    /** 浮動小数点数 */
    public readonly float $ratio;

    /** DECIMAL を文字列で */
    public readonly string $amount;

    /** DECIMAL を BcMath\Number で */
    public readonly \BcMath\Number $amountNumber;

    /** DECIMAL を float で */
    public readonly float $amountFloat;
}
