<?php

declare(strict_types=1);

namespace ExplicitSql\Internal\Types;

use Brick\DateTime\YearMonth;

/**
 * brick/date-time の YearMonth の変換(requirements.md 4.2「日付のみ・時刻のみ・年月のみの型」)。
 *
 * 既定の形式は整数の `YYYYMM`(1000年1月〜9999年12月)。int と整数の形式の文字列を受け入れ、書き込みでは int にする。
 * `#[Format]` を指定した場合は、DateTimeImmutable を経由して変換し、日が1日でない値や時刻が 0 時ちょうどでない値は例外とする。
 *
 * @internal
 */
final readonly class YearMonthType implements TypeHandler
{
    /** 既定の形式で扱える最小の値(1000年1月) */
    private const int MIN = 100_001;

    /** 既定の形式で扱える最大の値(9999年12月) */
    private const int MAX = 999_912;

    /** 書式がタイムゾーンやオフセットを読むかどうか */
    private bool $formatHasTimezone;

    /**
     * 書式を指定して作る。
     *
     * @param ?string $format `#[Format]` や format() の書式。指定しなければ null
     */
    public function __construct(
        private ?string $format = null,
    ) {
        $this->formatHasTimezone = $format !== null && DatabaseDateTime::hasTimezone($format);
    }

    /**
     * {@inheritDoc}
     *
     * @return YearMonth 変換した年月
     */
    #[\Override]
    public function fromDatabase(mixed $value, Context $context): YearMonth
    {
        if ($this->format === null) {
            $number = IntType::toInt($value);
            $month = $number % 100;
            if ($number < self::MIN || $number > self::MAX || $month < 1 || $month > 12) {
                throw new ConversionFailure(sprintf('%s cannot be converted to YearMonth: it must be YYYYMM between 100001 and 999912 with a month from 01 to 12.', ConversionFailure::describe($value)));
            }

            return YearMonth::of(intdiv($number, 100), $month);
        }

        $dateTime = DatabaseDateTime::parseWithFormat($value, $this->format, $this->formatHasTimezone, $context);
        if ($dateTime->format('d H:i:s.u') !== '01 00:00:00.000000') {
            throw new ConversionFailure(sprintf('%s cannot be converted to YearMonth: the day or time part would be lost.', ConversionFailure::describe($value)));
        }

        [$year, $month] = DatabaseDateTime::components($dateTime);

        return YearMonth::of($year, $month);
    }

    /**
     * {@inheritDoc}
     *
     * @return int|string バインドする値(既定は `YYYYMM` の int、書式を指定すれば文字列)
     */
    #[\Override]
    public function toDatabase(mixed $value, Context $context): int|string
    {
        if (!$value instanceof YearMonth) {
            throw new \ExplicitSql\Exceptions\InternalErrorException(sprintf('YearMonthType cannot bind %s.', get_debug_type($value)));
        }

        if ($this->format !== null) {
            return Formatting::format('!Y-m-d', sprintf('%04d-%02d-01', $value->getYear(), $value->getMonthValue()), $this->format, $context);
        }

        $number = ($value->getYear() * 100) + $value->getMonthValue();
        if ($number < self::MIN || $number > self::MAX) {
            throw new ConversionFailure(sprintf('%s cannot be bound as YYYYMM: the year must be between 1000 and 9999.', (string) $value));
        }

        return $number;
    }
}
