<?php

declare(strict_types=1);

namespace ExplicitSql\Internal\Types;

/**
 * 型の変換に失敗したことを、TypeHandler から呼び出し側に伝える例外(design.md 4.4)。
 *
 * 呼び出し側(Binding、Hydration)が受け止め、位置の情報を付けて公開の例外に包み直す。外には出ない前提である。
 *
 * @internal
 */
final class ConversionFailure extends \RuntimeException implements \ExplicitSql\Exceptions\ExplicitSqlException
{
    /** メッセージに含める文字列の値の最大の長さ(文字数) */
    private const int MAX_STRING_LENGTH = 40;

    /**
     * エラーのメッセージ用に、値を短く表す(`'12abc'`、`1.5`、`true`、`array`、クラス名など)。
     *
     * 長い文字列は切り詰める。
     *
     * @param mixed $value 表す値
     *
     * @return string 値を表す文字列
     */
    public static function describe(mixed $value): string
    {
        if (is_string($value)) {
            return mb_strlen($value) > self::MAX_STRING_LENGTH ? var_export(mb_substr($value, 0, self::MAX_STRING_LENGTH), true) . '...' : var_export($value, true);
        }

        if (is_int($value) || is_float($value)) {
            return var_export($value, true);
        }

        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        return get_debug_type($value);
    }
}
