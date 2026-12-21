<?php

declare(strict_types=1);

namespace ExplicitSql\Attributes;

/**
 * 複数のカラムを、プロパティの型のクラスにまとめる(requirements.md 4.2「ユーザー定義型」)。
 *
 * ```php
 * #[Embedded] public readonly Address $address;                              // postal_code → $address->postalCode
 * #[Embedded(prefix: 'shipping_')] public readonly ?Address $shippingAddress; // shipping_postal_code → $shippingAddress->postalCode
 * ```
 *
 * テンプレートでは、このプロパティそのものは埋め込めない。中のプロパティを個別に参照する(`{{ $user->address->postalCode }}`)。
 */
#[\Attribute(\Attribute::TARGET_PROPERTY)]
final readonly class Embedded
{
    /**
     * 埋め込むことを指定する。
     *
     * @param string $prefix カラム名の接頭辞(`shipping_` など)。既定は接頭辞なし
     */
    public function __construct(
        public string $prefix = '',
    ) {}
}
