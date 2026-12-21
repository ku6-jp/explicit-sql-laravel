<?php

declare(strict_types=1);

namespace ExplicitSql\Tests\Integration\Fixtures;

use Brick\DateTime\LocalDate;
use Brick\DateTime\LocalDateTime;
use Brick\DateTime\LocalTime;

/**
 * times テーブルの行。
 */
final class TimeRow
{
    /** 日時 */
    public readonly \DateTimeImmutable $ts;

    /** 日時(タイムゾーンなし) */
    public readonly LocalDateTime $tsLocal;

    /** 日付 */
    public readonly LocalDate $d;

    /** 日付を日時のクラスで */
    #[\ExplicitSql\Attributes\Format('Y-m-d')]
    public readonly \DateTimeImmutable $dTime;

    /** 時刻 */
    public readonly LocalTime $t;
}
