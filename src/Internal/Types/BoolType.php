<?php

declare(strict_types=1);

namespace ExplicitSql\Internal\Types;

/**
 * bool の変換(requirements.md 4.2「プリミティブ型」)。
 *
 * 読み込みでは、bool、int の 1 / 0、文字列の '1' / '0'、't' / 'f'、'true' / 'false' を受け入れる。それ以外は例外とする。
 * 書き込みでは bool のまま渡し、Laravel の変換に任せる。
 *
 * @internal
 */
final class BoolType implements TypeHandler
{
    /** 受け入れる値と、変換した値(true の値) */
    private const array TRUE_VALUES = [1, '1', 't', 'true'];

    /** 受け入れる値と、変換した値(false の値) */
    private const array FALSE_VALUES = [0, '0', 'f', 'false'];

    /**
     * {@inheritDoc}
     *
     * @return bool 変換した値
     */
    #[\Override]
    public function fromDatabase(mixed $value, Context $context): bool
    {
        if (is_bool($value)) {
            return $value;
        }

        if (in_array($value, self::TRUE_VALUES, true)) {
            return true;
        }

        if (in_array($value, self::FALSE_VALUES, true)) {
            return false;
        }

        throw new ConversionFailure(sprintf("%s cannot be converted to bool: only 1, 0, '1', '0', 't', 'f', 'true' and 'false' are accepted.", ConversionFailure::describe($value)));
    }

    /**
     * {@inheritDoc}
     *
     * @return bool バインドする値(そのまま)
     */
    #[\Override]
    public function toDatabase(mixed $value, Context $context): bool
    {
        if (!is_bool($value)) {
            throw new \ExplicitSql\Exceptions\InternalErrorException(sprintf('BoolType cannot bind %s.', get_debug_type($value)));
        }

        return $value;
    }
}
