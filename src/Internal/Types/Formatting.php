<?php

declare(strict_types=1);

namespace ExplicitSql\Internal\Types;

/**
 * brick/date-time の値を、`#[Format]` の書式で書き込むための補助(DateTimeImmutable を経由する。requirements.md 4.2)。
 *
 * @internal
 */
final class Formatting
{
    /**
     * 決まった書式の文字列を DateTimeImmutable にしてから、指定した書式で出力する。
     *
     * タイムゾーンを持たない値なので、アプリケーションのタイムゾーンの時刻として扱う(変換はしない)。
     *
     * @param string $sourceFormat 文字列の書式(`!Y-m-d` など)
     * @param string $text brick/date-time の値を、その書式で表した文字列
     * @param string $format 出力する書式(`#[Format]` や format() の書式)
     * @param Context $context 接続ごとの情報
     *
     * @return string 指定した書式で出力した文字列
     *
     * @throws ConversionFailure DateTimeImmutable で表せない値(年が4桁を超えるなど)の場合
     */
    public static function format(string $sourceFormat, string $text, string $format, Context $context): string
    {
        $dateTime = \DateTimeImmutable::createFromFormat($sourceFormat, $text, $context->timezone);
        if ($dateTime === false || \DateTimeImmutable::getLastErrors() !== false) {
            throw new ConversionFailure(sprintf("%s cannot be formatted with '%s'.", var_export($text, true), $format));
        }

        return $dateTime->format($format);
    }
}
