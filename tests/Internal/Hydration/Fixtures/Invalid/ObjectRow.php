<?php

declare(strict_types=1);

namespace ExplicitSql\Tests\Internal\Hydration\Fixtures\Invalid;

/**
 * 対応しないクラスのプロパティを持つデータクラス(定義の誤り)。
 */
final class ObjectRow
{
    /** 対応しないクラス */
    public \stdClass $value;
}
