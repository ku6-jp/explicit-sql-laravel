<?php

declare(strict_types=1);

namespace ExplicitSql\Tests\Internal\Types;

use Brick\DateTime\LocalDate;
use Brick\DateTime\LocalDateTime;
use Brick\DateTime\LocalTime;
use Brick\DateTime\YearMonth;
use ExplicitSql\Internal\Types\Context;
use ExplicitSql\Internal\Types\LocalDateTimeType;
use ExplicitSql\Internal\Types\LocalDateType;
use ExplicitSql\Internal\Types\LocalTimeType;
use ExplicitSql\Internal\Types\YearMonthType;

/**
 * brick/date-time の型の変換(requirements.md 4.2「日付のみ・時刻のみ・年月のみの型」)。
 */
final class BrickTypesTest extends TypeTestCase
{
    /**
     * LocalDate は `Y-m-d` を読み書きする。存在しない日付と、時刻を含む値は受け入れない。
     */
    public function testLocalDate(): void
    {
        $type = new LocalDateType();

        self::assertTrue(LocalDate::of(2026, 12, 10)->isEqualTo($type->fromDatabase('2026-12-10', self::context())));
        self::assertSame('2026-12-10', $type->toDatabase(LocalDate::of(2026, 12, 10), self::context()));
        self::assertSame('0999-01-02', $type->toDatabase(LocalDate::of(999, 1, 2), self::context()));

        self::assertFromDatabaseFails($type, '2026-02-30', 'is not a valid date and time');
        self::assertFromDatabaseFails($type, '2026-12-10 10:00:00', 'is not a valid date and time');
        self::assertFromDatabaseFails($type, '2026-1-10', 'is not a valid date and time');
    }

    /**
     * LocalDate に書式を指定した場合は、その書式で読み書きし、時刻が 0 時ちょうどでない値は例外にする。
     */
    public function testLocalDateWithFormat(): void
    {
        $type = new LocalDateType('Ymd');

        self::assertTrue(LocalDate::of(2026, 12, 10)->isEqualTo($type->fromDatabase('20261210', self::context())));
        self::assertSame('20261210', $type->toDatabase(LocalDate::of(2026, 12, 10), self::context()));
        self::assertTrue(LocalDate::of(2026, 12, 10)->isEqualTo(new LocalDateType('Y-m-d H:i:s')->fromDatabase('2026-12-10 00:00:00', self::context())));

        self::assertFromDatabaseFails(new LocalDateType('Y-m-d H:i:s'), '2026-12-10 10:00:00', 'cannot be converted to LocalDate: the time part would be lost.');
    }

    /**
     * LocalTime は、ドライバごとの小数秒を読み、書き込みでは小数秒を付けない。
     */
    public function testLocalTime(): void
    {
        $type = new LocalTimeType();

        self::assertTrue(LocalTime::of(10, 0, 0)->isEqualTo($type->fromDatabase('10:00:00', self::context())));
        self::assertTrue(LocalTime::of(10, 0, 0, 120_000_000)->isEqualTo($type->fromDatabase('10:00:00.12', self::context())));
        self::assertTrue(LocalTime::of(10, 0, 0, 123_456_700)->isEqualTo($type->fromDatabase('10:00:00.1234567', self::contextFor('sqlsrv'))));
        self::assertSame('10:00:00', $type->toDatabase(LocalTime::of(10, 0, 0, 500_000_000), self::context()));

        self::assertFromDatabaseFails($type, '10:00:00.50', 'is not a valid date and time');
        self::assertFromDatabaseFails($type, '10:00:00+09', 'is not a valid date and time');
        self::assertFromDatabaseFails($type, '25:00:00', 'is not a valid date and time');
        self::assertFromDatabaseFails($type, '-01:00:00', 'is not a valid date and time');
        self::assertFromDatabaseFails(new LocalTimeType(), '838:59:59', 'is not a valid date and time');
    }

    /**
     * LocalTime に書式を指定した場合は、その書式で読み書きし、日付を含む値は例外にする。
     */
    public function testLocalTimeWithFormat(): void
    {
        self::assertTrue(LocalTime::of(10, 30)->isEqualTo(new LocalTimeType('Hi')->fromDatabase('1030', self::context())));
        self::assertSame('10:00:00.500000', new LocalTimeType('H:i:s.u')->toDatabase(LocalTime::of(10, 0, 0, 500_000_000), self::context()));

        self::assertFromDatabaseFails(new LocalTimeType('Y-m-d H:i:s'), '2026-12-10 10:00:00', 'cannot be converted to LocalTime: the date part would be lost.');
    }

    /**
     * LocalDateTime は日時のクラスと同じ規則で読み、ナノ秒まで保持する。オフセットのある値は、アプリケーションのタイムゾーンに変換してから除く。
     */
    public function testLocalDateTime(): void
    {
        $type = new LocalDateTimeType();

        self::assertTrue(LocalDateTime::of(2026, 12, 10, 10, 0, 0, 123_456_700)->isEqualTo($type->fromDatabase('2026-12-10 10:00:00.1234567', self::contextFor('sqlsrv'))));
        self::assertTrue(LocalDateTime::of(2026, 12, 10, 10, 0, 0, 500_000_000)->isEqualTo($type->fromDatabase('2026-12-10 01:00:00.5+00', self::context())));
        self::assertTrue(LocalDateTime::of(2026, 12, 10, 10, 0)->isEqualTo(new LocalDateTimeType('Y-m-d\TH:i')->fromDatabase('2026-12-10T10:00', self::context())));
        self::assertSame('2026-12-10 10:00:00', $type->toDatabase(LocalDateTime::of(2026, 12, 10, 10, 0, 0, 500_000_000), self::context()));
        self::assertSame('2026-12-10 10:00:00.500000', new LocalDateTimeType('Y-m-d H:i:s.u')->toDatabase(LocalDateTime::of(2026, 12, 10, 10, 0, 0, 500_000_000), self::context()));

        self::assertFromDatabaseFails($type, '2026-12-10', 'is a date without a time');
    }

    /**
     * YearMonth の既定の形式は、整数の YYYYMM とする。
     */
    public function testYearMonth(): void
    {
        $type = new YearMonthType();

        self::assertTrue(YearMonth::of(2026, 12)->isEqualTo($type->fromDatabase(202_612, self::context())));
        self::assertTrue(YearMonth::of(1000, 1)->isEqualTo($type->fromDatabase('100001', self::context())));
        self::assertSame(202_612, $type->toDatabase(YearMonth::of(2026, 12), self::context()));

        $message = 'cannot be converted to YearMonth: it must be YYYYMM between 100001 and 999912 with a month from 01 to 12.';
        self::assertFromDatabaseFails($type, 202_613, $message);
        self::assertFromDatabaseFails($type, 202_600, $message);
        self::assertFromDatabaseFails($type, 99_912, $message);
        self::assertFromDatabaseFails($type, 1_000_001, $message);
        self::assertFromDatabaseFails($type, '2026-12', 'cannot be converted to int');
        self::assertToDatabaseFails($type, YearMonth::of(999, 12), '0999-12 cannot be bound as YYYYMM: the year must be between 1000 and 9999.');
    }

    /**
     * YearMonth に書式を指定した場合は、その書式で読み書きし、日が1日でない値は例外にする。
     */
    public function testYearMonthWithFormat(): void
    {
        self::assertTrue(YearMonth::of(2026, 12)->isEqualTo(new YearMonthType('Y-m')->fromDatabase('2026-12', self::context())));
        self::assertTrue(YearMonth::of(2026, 12)->isEqualTo(new YearMonthType('Y-m-d')->fromDatabase('2026-12-01', self::context())));
        self::assertSame('2026-12-01', new YearMonthType('Y-m-d')->toDatabase(YearMonth::of(2026, 12), self::context()));

        self::assertFromDatabaseFails(new YearMonthType('Y-m-d'), '2026-12-15', 'cannot be converted to YearMonth: the day or time part would be lost.');
    }

    /**
     * ドライバを指定して、接続ごとの情報を作る。
     *
     * @param string $driver ドライバ名
     *
     * @return Context 接続ごとの情報(アプリケーションのタイムゾーンは Asia/Tokyo)
     */
    private static function contextFor(string $driver): Context
    {
        return new Context($driver, new \DateTimeZone('Asia/Tokyo'));
    }
}
