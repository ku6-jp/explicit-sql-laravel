<?php

declare(strict_types=1);

namespace ExplicitSql\Internal\Types;

/**
 * 日時のクラスの変換(requirements.md 4.2「日時」「逆方向の変換」)。
 *
 * 読み込みでは、書式を指定しなければドライバごとの書式(DatabaseDateTime)で、指定すればその書式だけで解析する。
 * 返す日時は、常にアプリケーションのタイムゾーンとし、値ごとに新しいインスタンスを作る。
 * 書き込みでは、アプリケーションのタイムゾーンに変換し、オフセットなしの `Y-m-d H:i:s`(または指定した書式)にする。
 *
 * @internal
 */
final readonly class DateTimeType implements TypeHandler
{
    /** 対応する日時のクラス(requirements.md 4.2「日時」) */
    public const array CLASSES = [
        \DateTimeImmutable::class,
        \DateTimeInterface::class,
        \DateTime::class,
        \Carbon\CarbonImmutable::class,
        \Carbon\Carbon::class,
        \Illuminate\Support\Carbon::class,
    ];

    /** 書き込みの既定の書式(小数秒は出力しない。requirements.md 4.2) */
    private const string DEFAULT_FORMAT = 'Y-m-d H:i:s';

    /** 書式がタイムゾーンやオフセットを読むかどうか */
    private bool $formatHasTimezone;

    /**
     * 変換先のクラスと書式を指定して作る。
     *
     * @param string $class 変換先のクラス(CLASSES のいずれか)
     * @param ?string $format `#[Format]` や format() の書式。指定しなければ null
     */
    public function __construct(
        private string $class,
        private ?string $format = null,
    ) {
        if (!in_array($class, self::CLASSES, true)) {
            throw new \ExplicitSql\Exceptions\InternalErrorException(sprintf('DateTimeType does not support %s.', $class));
        }

        $this->formatHasTimezone = $format !== null && DatabaseDateTime::hasTimezone($format);
    }

    /**
     * {@inheritDoc}
     *
     * @return \DateTimeInterface 変換した日時(アプリケーションのタイムゾーン)
     */
    #[\Override]
    public function fromDatabase(mixed $value, Context $context): \DateTimeInterface
    {
        $dateTime = $this->format === null
            ? DatabaseDateTime::parseDateTime($value, $context)[0]
            : DatabaseDateTime::parseWithFormat($value, $this->format, $this->formatHasTimezone, $context);

        return match ($this->class) {
            \DateTime::class => \DateTime::createFromImmutable($dateTime),
            \Carbon\CarbonImmutable::class => \Carbon\CarbonImmutable::instance($dateTime),
            \Carbon\Carbon::class => \Carbon\Carbon::instance($dateTime),
            \Illuminate\Support\Carbon::class => \Illuminate\Support\Carbon::instance($dateTime),
            default => $dateTime,
        };
    }

    /**
     * {@inheritDoc}
     *
     * @return string バインドする値(アプリケーションのタイムゾーンの、オフセットなしの文字列)
     */
    #[\Override]
    public function toDatabase(mixed $value, Context $context): string
    {
        if (!$value instanceof \DateTimeInterface) {
            throw new \ExplicitSql\Exceptions\InternalErrorException(sprintf('DateTimeType cannot bind %s.', get_debug_type($value)));
        }

        // 可変の日時のクラスは setTimezone() で中身が変わるため、不変のクラスにしてから変換する
        $immutable = $value instanceof \DateTimeImmutable ? $value : \DateTimeImmutable::createFromInterface($value);

        return $immutable->setTimezone($context->timezone)->format($this->format ?? self::DEFAULT_FORMAT);
    }
}
