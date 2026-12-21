<?php

declare(strict_types=1);

namespace ExplicitSql\Attributes;

/**
 * 日時のプロパティの書式を指定する(requirements.md 4.2「日時」)。
 *
 * 読み込みでは、この書式だけを受け入れる。書き込みでは、この書式で出力する。
 * 書式は PHP の `DateTimeInterface::format()` と同じ書き方とする。
 *
 * ```php
 * #[Format('Y-m-d')]
 * public readonly \DateTimeImmutable $birthday;
 * ```
 */
#[\Attribute(\Attribute::TARGET_PROPERTY)]
final readonly class Format
{
    /**
     * 書式を指定する。
     *
     * @param string $format PHP の日時の書式(`Y-m-d` など)
     */
    public function __construct(
        public string $format,
    ) {}
}
