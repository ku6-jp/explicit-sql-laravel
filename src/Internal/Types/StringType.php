<?php

declare(strict_types=1);

namespace ExplicitSql\Internal\Types;

/**
 * string の変換(requirements.md 4.2「プリミティブ型」)。
 *
 * 読み込みでは、string と int を受け入れる。float(書式が環境によって変わるため)と bool は例外とする。
 *
 * @internal
 */
final class StringType implements TypeHandler
{
    /**
     * {@inheritDoc}
     *
     * @return string 変換した値
     */
    #[\Override]
    public function fromDatabase(mixed $value, Context $context): string
    {
        return self::toString($value);
    }

    /**
     * {@inheritDoc}
     *
     * @return string バインドする値(そのまま)
     */
    #[\Override]
    public function toDatabase(mixed $value, Context $context): string
    {
        if (!is_string($value)) {
            throw new \ExplicitSql\Exceptions\InternalErrorException(sprintf('StringType cannot bind %s.', get_debug_type($value)));
        }

        return $value;
    }

    /**
     * string の規則で値を変換する。文字列を背後の値に持つ enum の読み込みでも使う。
     *
     * @param mixed $value 変換する値
     *
     * @return string 変換した値
     *
     * @throws ConversionFailure 変換できない値の場合
     */
    public static function toString(mixed $value): string
    {
        if (is_string($value)) {
            return $value;
        }

        if (is_int($value)) {
            return (string) $value;
        }

        throw new ConversionFailure(sprintf('%s cannot be converted to string.', ConversionFailure::describe($value)));
    }
}
