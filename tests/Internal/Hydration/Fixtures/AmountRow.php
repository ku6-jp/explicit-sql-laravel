<?php

declare(strict_types=1);

namespace ExplicitSql\Tests\Internal\Hydration\Fixtures;

/**
 * AmountDoc を JSON のカラムから読むデータクラス。
 */
final readonly class AmountRow
{
    /** 金額など */
    #[\ExplicitSql\Attributes\Json]
    public AmountDoc $doc;
}
