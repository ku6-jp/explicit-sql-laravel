<?php

declare(strict_types=1);

namespace ExplicitSql\Tests\Internal\Hydration\Fixtures\Invalid;

/**
 * 値を持たない enum のプロパティを持つデータクラス(定義の誤り)。
 */
final class PureEnumRow
{
    /** 値を持たない enum */
    public \ExplicitSql\Tests\Internal\Binding\Fixtures\PureStatus $status;
}
