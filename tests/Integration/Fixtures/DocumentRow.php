<?php

declare(strict_types=1);

namespace ExplicitSql\Tests\Integration\Fixtures;

/**
 * documents テーブルの行。
 */
final class DocumentRow
{
    /**
     * JSON の本文
     *
     * @var array<array-key, mixed>
     */
    #[\ExplicitSql\Attributes\Json]
    public readonly array $body;
}
