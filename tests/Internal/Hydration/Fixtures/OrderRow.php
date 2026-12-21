<?php

declare(strict_types=1);

namespace ExplicitSql\Tests\Internal\Hydration\Fixtures;

use ExplicitSql\Attributes\Embedded;

/**
 * 埋め込みを持つデータクラス。
 */
final readonly class OrderRow
{
    /** ID */
    public int $id;

    /** 住所(接頭辞なし) */
    #[Embedded]
    public Address $address;

    /** 配送先の住所(接頭辞あり、nullable) */
    #[Embedded(prefix: 'shipping_')]
    public ?Address $shippingAddress;
}
