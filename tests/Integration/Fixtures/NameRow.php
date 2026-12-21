<?php

declare(strict_types=1);

namespace ExplicitSql\Tests\Integration\Fixtures;

/**
 * names テーブルの行。
 */
final class NameRow
{
    /** ID */
    public readonly int $id;

    /** 名前 */
    public readonly string $name;

    /** 備考 */
    public readonly ?string $note;
}
