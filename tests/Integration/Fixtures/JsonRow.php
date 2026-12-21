<?php

declare(strict_types=1);

namespace ExplicitSql\Tests\Integration\Fixtures;

use ExplicitSql\Attributes\Json;
use ExplicitSql\Attributes\JsonListOf;

/**
 * JSON を受け取る行。
 */
final class JsonRow
{
    /** 1行目の JSON のオブジェクト */
    #[Json]
    public readonly TimeJson $first;

    /**
     * すべての行の JSON の配列
     *
     * @var list<TimeJson>
     */
    #[JsonListOf(TimeJson::class)]
    public readonly array $all;
}
