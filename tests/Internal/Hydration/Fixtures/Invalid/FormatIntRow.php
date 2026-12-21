<?php

declare(strict_types=1);

namespace ExplicitSql\Tests\Internal\Hydration\Fixtures\Invalid;

/**
 * #[Format] を int に付けたデータクラス(定義の誤り)。
 */
final class FormatIntRow
{
    /** 日時でない型の #[Format] */
    #[\ExplicitSql\Attributes\Format('Y')]
    public int $year;
}
