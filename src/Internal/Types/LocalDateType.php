<?php

declare(strict_types=1);

namespace ExplicitSql\Internal\Types;

use Brick\DateTime\LocalDate;

/**
 * brick/date-time の LocalDate の変換(requirements.md 4.2「日付のみ・時刻のみ・年月のみの型」)。
 *
 * 既定の書式は `Y-m-d`。`#[Format]` を指定した場合は、DateTimeImmutable を経由して変換し、時刻が 0 時ちょうどでない値は例外とする。
 *
 * @internal
 */
final readonly class LocalDateType implements TypeHandler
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
     * @return LocalDate 変換した日付
     */
    #[\Override]
    public function fromDatabase(mixed $value, Context $context): LocalDate
    {
        if ($this->format === null) {
            $dateTime = DatabaseDateTime::parseDate($value, $context);
        } else {
            $dateTime = DatabaseDateTime::parseWithFormat($value, $this->format, $this->formatHasTimezone, $context);
            if ($dateTime->format('H:i:s.u') !== '00:00:00.000000') {
                throw new ConversionFailure(sprintf('%s cannot be converted to LocalDate: the time part would be lost.', ConversionFailure::describe($value)));
            }
        }

        [$year, $month, $day] = DatabaseDateTime::components($dateTime);

        return LocalDate::of($year, $month, $day);
    }

    /**
     * {@inheritDoc}
     *
     * @return string バインドする値(`Y-m-d` または指定した書式)
     */
    #[\Override]
    public function toDatabase(mixed $value, Context $context): string
    {
        if (!$value instanceof LocalDate) {
            throw new \ExplicitSql\Exceptions\InternalErrorException(sprintf('LocalDateType cannot bind %s.', get_debug_type($value)));
        }

        $text = sprintf('%04d-%02d-%02d', $value->getYear(), $value->getMonthValue(), $value->getDayOfMonth());

        return $this->format === null ? $text : Formatting::format('!Y-m-d', $text, $this->format, $context);
    }
}
