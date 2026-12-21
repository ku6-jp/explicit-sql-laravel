<?php

declare(strict_types=1);

namespace ExplicitSql\Internal\Types;

use Brick\DateTime\LocalDateTime;

/**
 * brick/date-time の LocalDateTime の変換(requirements.md 4.2「日付のみ・時刻のみ・年月のみの型」)。
 *
 * 読み込みは日時のクラスと同じ規則とする(オフセットのある値は、アプリケーションのタイムゾーンに変換してからオフセットを除く)。
 * ナノ秒まで保持するため、SQL Server の7桁の小数秒も切り捨てない。書き込みの既定の書式は `Y-m-d H:i:s`(小数秒なし)。
 *
 * @internal
 */
final readonly class LocalDateTimeType implements TypeHandler
{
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
     * @return LocalDateTime 変換した日時
     */
    #[\Override]
    public function fromDatabase(mixed $value, Context $context): LocalDateTime
    {
        if ($this->format === null) {
            [$dateTime, $nano] = DatabaseDateTime::parseDateTime($value, $context);
        } else {
            $dateTime = DatabaseDateTime::parseWithFormat($value, $this->format, $this->formatHasTimezone, $context);
            $nano = null;
        }

        [$year, $month, $day, $hour, $minute, $second, $micro] = DatabaseDateTime::components($dateTime);

        return LocalDateTime::of($year, $month, $day, $hour, $minute, $second, $nano ?? ($micro * 1000));
    }

    /**
     * {@inheritDoc}
     *
     * @return string バインドする値(`Y-m-d H:i:s` または指定した書式)
     */
    #[\Override]
    public function toDatabase(mixed $value, Context $context): string
    {
        if (!$value instanceof LocalDateTime) {
            throw new \ExplicitSql\Exceptions\InternalErrorException(sprintf('LocalDateTimeType cannot bind %s.', get_debug_type($value)));
        }

        $text = sprintf('%04d-%02d-%02d %02d:%02d:%02d', $value->getYear(), $value->getMonthValue(), $value->getDayOfMonth(), $value->getHour(), $value->getMinute(), $value->getSecond());
        if ($this->format === null) {
            return $text;
        }

        return Formatting::format('!Y-m-d H:i:s.u', sprintf('%s.%06d', $text, intdiv($value->getNano(), 1000)), $this->format, $context);
    }
}
