<?php

declare(strict_types=1);

namespace ExplicitSql\Tests\Integration\Fixtures;

/**
 * DB の関数で組み立てた JSON の中の日時。
 */
final class TimeJson
{
    /** ID */
    public readonly int $id;

    /** 日時 */
    public readonly \DateTimeImmutable $ts;

    /** 日時(タイムゾーンなし) */
    public readonly \Brick\DateTime\LocalDateTime $tsLocal;

    /** 日付 */
    public readonly \Brick\DateTime\LocalDate $d;
}
