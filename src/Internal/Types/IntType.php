<?php

declare(strict_types=1);

namespace ExplicitSql\Internal\Types;

/**
 * int の変換(requirements.md 4.2「プリミティブ型」)。
 *
 * 読み込みでは、int と、整数の形式の文字列(`'42'`、`'-1'`)を受け入れる。
 * 小数を含む文字列、先頭に 0 や `+` のある文字列、int の範囲を超える値、float、bool は例外とする。
 *
 * @internal
 */
final class IntType implements TypeHandler
{
    /**
     * {@inheritDoc}
     *
     * @return int 変換した値
     */
    #[\Override]
    public function fromDatabase(mixed $value, Context $context): int
    {
        return self::toInt($value);
    }

    /**
     * {@inheritDoc}
     *
     * @return int バインドする値(そのまま)
     */
    #[\Override]
    public function toDatabase(mixed $value, Context $context): int
    {
        if (!is_int($value)) {
            throw new \ExplicitSql\Exceptions\InternalErrorException(sprintf('IntType cannot bind %s.', get_debug_type($value)));
        }

        return $value;
    }

    /**
     * int の規則で値を変換する。int を背後の値に持つ enum の読み込みでも使う。
     *
     * @param mixed $value 変換する値
     *
     * @return int 変換した値
     *
     * @throws ConversionFailure 変換できない値の場合
     */
    public static function toInt(mixed $value): int
    {
        if (is_int($value)) {
            return $value;
        }

        if (!is_string($value) || preg_match('/\A(0|-?[1-9][0-9]*)\z/', $value) !== 1) {
            throw new ConversionFailure(sprintf('%s cannot be converted to int: it is not an integer.', ConversionFailure::describe($value)));
        }

        // 範囲を超える文字列は、(int) で PHP_INT_MAX などに丸められ、元の文字列と一致しなくなる
        $int = (int) $value;
        if ((string) $int !== $value) {
            throw new ConversionFailure(sprintf('%s cannot be converted to int: it is out of the int range.', ConversionFailure::describe($value)));
        }

        return $int;
    }
}
