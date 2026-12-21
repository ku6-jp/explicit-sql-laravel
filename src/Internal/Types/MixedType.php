<?php

declare(strict_types=1);

namespace ExplicitSql\Internal\Types;

/**
 * mixed の変換(requirements.md 4.2「基本原則」)。読み込みでは、変換せずにそのまま返す。
 *
 * 書き込みでは、宣言された型ではなく値の実際の型で変換を選ぶため(design.md 4.4)、このクラスは使わない。
 *
 * @internal
 */
final class MixedType implements TypeHandler
{
    /**
     * {@inheritDoc}
     *
     * @return mixed 受け取った値(そのまま)
     */
    #[\Override]
    public function fromDatabase(mixed $value, Context $context): mixed
    {
        return $value;
    }

    /**
     * 書き込みでは使わない。呼ばれた場合は、ライブラリの不具合である。
     *
     * @param mixed $value 変換する値
     * @param Context $context 接続ごとの情報
     *
     * @return never 常に例外を投げる
     */
    #[\Override]
    public function toDatabase(mixed $value, Context $context): never
    {
        throw new \ExplicitSql\Exceptions\InternalErrorException('MixedType is not used for binding; the handler is chosen by the actual type of the value.');
    }
}
