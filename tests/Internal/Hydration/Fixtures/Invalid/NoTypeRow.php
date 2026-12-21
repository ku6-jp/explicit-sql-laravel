<?php

declare(strict_types=1);

namespace ExplicitSql\Tests\Internal\Hydration\Fixtures\Invalid;

/**
 * 型の宣言がないプロパティを持つデータクラス(定義の誤り)。
 */
final class NoTypeRow
{
    /** 型の宣言がない */
    public $value;
}
