<?php

declare(strict_types=1);

namespace ExplicitSql\Tests\Internal\Hydration\Fixtures;

/**
 * 変換クラスが、プロパティの型に合わない値を返すデータクラス。
 */
final class CastTypeMismatchRow
{
    /** 変換クラスは string を返すが、型は int */
    #[\ExplicitSql\Attributes\Cast(\ExplicitSql\Tests\Internal\Types\Fixtures\UpperCaster::class)]
    public int $value;
}
