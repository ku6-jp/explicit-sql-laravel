<?php

declare(strict_types=1);

namespace ExplicitSql\Internal\Types;

use Brick\DateTime\LocalTime;

/**
 * brick/date-time の LocalTime の変換(requirements.md 4.2「日付のみ・時刻のみ・年月のみの型」)。
 *
 * 読み込みの既定の書式は `H:i:s` にドライバごとの小数秒を任意で付けた形、書き込みの既定の書式は `H:i:s`(小数秒なし)。
 * `#[Format]` を指定した場合は、DateTimeImmutable を経由して変換し、書式に日付が含まれる値(日付が 1970-01-01 以外になる)は例外とする。
 *
 * @internal
 */
final readonly class LocalTimeType implements TypeHandler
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
     * @return LocalTime 変換した時刻
     */
    #[\Override]
    public function fromDatabase(mixed $value, Context $context): LocalTime
    {
        if ($this->format === null) {
            [$dateTime, $nano] = DatabaseDateTime::parseTime($value, $context);
        } else {
            $dateTime = DatabaseDateTime::parseWithFormat($value, $this->format, $this->formatHasTimezone, $context);
            if ($dateTime->format('Y-m-d') !== '1970-01-01') {
                throw new ConversionFailure(sprintf('%s cannot be converted to LocalTime: the date part would be lost.', ConversionFailure::describe($value)));
            }

            $nano = null;
        }

        [, , , $hour, $minute, $second, $micro] = DatabaseDateTime::components($dateTime);

        return LocalTime::of($hour, $minute, $second, $nano ?? ($micro * 1000));
    }

    /**
     * {@inheritDoc}
     *
     * @return string バインドする値(`H:i:s` または指定した書式)
     */
    #[\Override]
    public function toDatabase(mixed $value, Context $context): string
    {
        if (!$value instanceof LocalTime) {
            throw new \ExplicitSql\Exceptions\InternalErrorException(sprintf('LocalTimeType cannot bind %s.', get_debug_type($value)));
        }

        if ($this->format === null) {
            return sprintf('%02d:%02d:%02d', $value->getHour(), $value->getMinute(), $value->getSecond());
        }

        $text = sprintf('%02d:%02d:%02d.%06d', $value->getHour(), $value->getMinute(), $value->getSecond(), intdiv($value->getNano(), 1000));

        return Formatting::format('!H:i:s.u', $text, $this->format, $context);
    }
}
