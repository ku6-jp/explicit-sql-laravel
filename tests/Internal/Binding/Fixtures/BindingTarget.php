<?php

declare(strict_types=1);

namespace ExplicitSql\Tests\Internal\Binding\Fixtures;

use ExplicitSql\Attributes\Cast;
use ExplicitSql\Attributes\Embedded;
use ExplicitSql\Attributes\Format;
use ExplicitSql\Attributes\Json;
use ExplicitSql\Tests\Internal\Types\Fixtures\UpperCaster;

/**
 * 変換に関わるアトリビュートを付けたプロパティを持つクラス(Binder のテストに使う)。
 */
final class BindingTarget
{
    /**
     * JSON にする配列
     *
     * @var ?array<array-key, mixed>
     */
    #[Json]
    public ?array $tags = null;

    /** 変換クラスで変換する値 */
    #[Cast(UpperCaster::class)]
    public ?string $code = null;

    /** 書式を指定した日時 */
    #[Format('Y-m-d')]
    public ?\DateTimeImmutable $day = null;

    /** 書式を指定したが、日時ではない値 */
    #[Format('Y-m-d')]
    public mixed $notDate = null;

    /** 埋め込んだ値 */
    #[Embedded]
    public ?object $address = null;

    /** アトリビュートを2つ付けた値 */
    #[Json]
    #[Cast(UpperCaster::class)]
    public ?string $both = null;

    /** 変換クラスとして使えないクラスを指定した値 */
    // 実行時の検査を確かめるため、わざと Caster を実装しないクラスを指定する
    // @mago-expect analysis:invalid-argument
    #[Cast(\stdClass::class)]
    public ?string $badCast = null;

    /** アトリビュートのない値 */
    public mixed $plain = null;
}
