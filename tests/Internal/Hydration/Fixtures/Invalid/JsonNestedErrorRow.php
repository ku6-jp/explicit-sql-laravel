<?php

declare(strict_types=1);

namespace ExplicitSql\Tests\Internal\Hydration\Fixtures\Invalid;

/**
 * JSON の中のクラスに定義の誤りがあるデータクラス。
 */
final class JsonNestedErrorRow
{
    /**
     * JSON の中のクラス(型の宣言がないプロパティを持つ)
     *
     * @var list<NoTypeRow>
     */
    #[\ExplicitSql\Attributes\JsonListOf(NoTypeRow::class)]
    public array $rows;
}
