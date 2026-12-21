<?php

declare(strict_types=1);

namespace ExplicitSql\Internal\Types;

/**
 * float の変換(requirements.md 4.2「プリミティブ型」「逆方向の変換」)。
 *
 * 読み込みでは、float、int、数値の形式の文字列を受け入れる。bool と、数値でない文字列は例外とする。
 * 書き込みでは、php.ini の precision に左右されない、値を正確に表す最短の表記の文字列にする。
 *
 * @internal
 */
final class FloatType implements TypeHandler
{
    /**
     * {@inheritDoc}
     *
     * @return float 変換した値
     */
    #[\Override]
    public function fromDatabase(mixed $value, Context $context): float
    {
        if (is_float($value)) {
            // JSON の中の無限大は、範囲を超えた数を json_decode() が INF にしたものであり、値が失われているため例外とする。
            // カラムの無限大と NaN(PostgreSQL の Infinity など)は、DB に保存された値のため受け付ける(requirements.md 4.2「JSON」)
            if ($context->driver === Context::JSON_DRIVER && !is_finite($value)) {
                throw new ConversionFailure(sprintf('%s cannot be converted to float: the number in JSON is out of the float range.', ConversionFailure::describe($value)));
            }

            return $value;
        }

        if (is_int($value)) {
            return (float) $value;
        }

        // is_numeric() は前後の空白を許すため、空白を含む文字列は別に除く。範囲を超えて無限大になる文字列も除く
        if (is_string($value) && is_numeric($value) && trim($value) === $value && is_finite((float) $value)) {
            return (float) $value;
        }

        throw new ConversionFailure(sprintf('%s cannot be converted to float: it is not a number.', ConversionFailure::describe($value)));
    }

    /**
     * {@inheritDoc}
     *
     * @return string バインドする値(文字列にした float)
     */
    #[\Override]
    public function toDatabase(mixed $value, Context $context): string
    {
        if (!is_float($value)) {
            throw new \ExplicitSql\Exceptions\InternalErrorException(sprintf('FloatType cannot bind %s.', get_debug_type($value)));
        }

        return self::format($value);
    }

    /**
     * float を、値を正確に表す最短の数字の並びで、指数表記を使わない文字列にする(`0.30000000000000004`、`0.0000001` など)。
     *
     * 数字の並びは var_export() で得る。var_export() は serialize_precision に従うため、既定の -1 でない場合だけ、一時的に -1 にする。
     * 指数表記は、SQL Server の decimal 型が受け付けないため、通常の表記に書き直す(requirements.md 4.2「逆方向の変換」)。
     *
     * @param float $value 文字列にする値
     *
     * @return string 文字列にした値
     *
     * @throws ConversionFailure 無限大か NaN の場合(どの DB でも同じように書ける表記がないため)
     */
    public static function format(float $value): string
    {
        if (!is_finite($value)) {
            throw new ConversionFailure(sprintf('%s cannot be bound: infinity and NaN are not supported.', ConversionFailure::describe($value)));
        }

        return self::withoutExponent(self::shortest($value));
    }

    /**
     * float を、値を正確に表す最短の表記にする(var_export() の表記。`1.0E-7` のような指数表記を含む)。
     *
     * @param float $value 文字列にする値(有限の値)
     *
     * @return string var_export() の表記
     */
    private static function shortest(float $value): string
    {
        $precision = ini_get('serialize_precision');
        if ($precision === '-1') {
            return var_export($value, true);
        }

        // php.ini の設定に左右されずに正確な表記にするため、一時的に変えて finally で戻す(requirements.md 4.2「逆方向の変換」)
        // @mago-expect lint:no-ini-set
        ini_set('serialize_precision', '-1');
        try {
            return var_export($value, true);
        } finally {
            // 変えた設定を元に戻す
            // @mago-expect lint:no-ini-set
            ini_set('serialize_precision', (string) $precision);
        }
    }

    /**
     * var_export() の指数表記(`1.2345678901234568E+17`、`1.0E-7`)を、同じ数字の並びの通常の表記に書き直す。
     *
     * @param string $text var_export() の表記
     *
     * @return string 指数表記を含まない表記(指数表記でなければ、そのまま)
     */
    private static function withoutExponent(string $text): string
    {
        $e = strpos($text, 'E');
        if ($e === false) {
            return $text;
        }

        $sign = $text[0] === '-' ? '-' : '';
        $mantissa = substr($text, $sign === '' ? 0 : 1, $e - ($sign === '' ? 0 : 1));
        $exponent = (int) substr($text, $e + 1);

        // 仮数は「1桁の整数部 . 小数部」の形(`1.2345678901234568`、`1.0`)。小数部の末尾の 0 は数字の並びに含めない
        [$integer, $fraction] = explode('.', $mantissa) + [1 => ''];
        $digits = $integer . rtrim($fraction, '0');
        $point = strlen($integer) + $exponent;

        if ($point <= 0) {
            return $sign . '0.' . str_repeat('0', -$point) . $digits;
        }

        $zeros = $point - strlen($digits);
        if ($zeros >= 0) {
            return $sign . $digits . str_repeat('0', $zeros);
        }

        return $sign . substr($digits, 0, $point) . '.' . substr($digits, $point);
    }
}
