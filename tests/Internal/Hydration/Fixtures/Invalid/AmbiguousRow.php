<?php

declare(strict_types=1);

namespace ExplicitSql\Tests\Internal\Hydration\Fixtures\Invalid;

/**
 * 接頭辞の重なりで、1つのカラムが2つのプロパティに対応しうるデータクラス(結果を見たときの誤り)。
 */
final class AmbiguousRow
{
    /** shipping_postal_code に対応する */
    public string $shippingPostalCode;

    /** 接頭辞 shipping_ の住所(postal_code が shipping_postal_code になる) */
    #[\ExplicitSql\Attributes\Embedded(prefix: 'shipping_')]
    public \ExplicitSql\Tests\Internal\Hydration\Fixtures\Address $shipping;
}
