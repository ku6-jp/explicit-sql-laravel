<?php

declare(strict_types=1);

namespace ExplicitSql\Internal\Types;

/**
 * `BcMath\Number` の変換(requirements.md 4.2「DECIMAL」)。
 *
 * 読み込みでは、int と、`BcMath\Number` が受け付ける10進数の表記の文字列を受け入れる。
 * float は、届いた時点で精度が失われているため、例外とする。
 * 書き込みでは、文字列にする。
 *
 * @internal
 */
final class DecimalType implements TypeHandler
{
    /** 受け入れる10進数の表記(符号は任意。指数表記と前後の空白は含まない) */
    private const string DECIMAL_PATTERN = '/\A[+-]?([0-9]+(\.[0-9]*)?|\.[0-9]+)\z/';

    /**
     * {@inheritDoc}
     *
     * @return \BcMath\Number 変換した値
     */
    #[\Override]
    public function fromDatabase(mixed $value, Context $context): \BcMath\Number
    {
        if (is_int($value)) {
            return new \BcMath\Number($value);
        }

        // BcMath\Number は、空文字列や '.'、'-' を 0 として受け入れるため、10進数の表記であることを先に確かめる(2026-12-17、PHP 8.6.0 で確認)
        if (is_string($value) && is_numeric($value) && preg_match(self::DECIMAL_PATTERN, $value) === 1) {
            return new \BcMath\Number($value);
        }

        if (is_float($value)) {
            // JSON の中の小数は、json_decode() が float にするため、精度が失われている(requirements.md 4.2「JSON」)
            throw new ConversionFailure(sprintf('%s cannot be converted to BcMath\Number: it is a float, which may have lost precision. In JSON, output the number as a string (e.g. price::text).', ConversionFailure::describe($value)));
        }

        throw new ConversionFailure(sprintf('%s cannot be converted to BcMath\Number: it is not a decimal number.', ConversionFailure::describe($value)));
    }

    /**
     * {@inheritDoc}
     *
     * @return string バインドする値(文字列にした数)
     */
    #[\Override]
    public function toDatabase(mixed $value, Context $context): string
    {
        if (!$value instanceof \BcMath\Number) {
            throw new \ExplicitSql\Exceptions\InternalErrorException(sprintf('DecimalType cannot bind %s.', get_debug_type($value)));
        }

        return (string) $value;
    }
}
