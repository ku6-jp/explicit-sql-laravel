<?php

declare(strict_types=1);

namespace ExplicitSql\Attributes;

/**
 * プロパティの値の変換に使う変換クラスを指定する(requirements.md 4.2「ユーザー定義型」)。
 *
 * 型が `DatabaseValue` を実装していても、こちらを優先する。
 *
 * ```php
 * #[Cast(MoneyCaster::class)]
 * public readonly Money $price;
 * ```
 */
#[\Attribute(\Attribute::TARGET_PROPERTY)]
final readonly class Cast
{
    /**
     * 変換クラスを指定する。
     *
     * @param class-string<\ExplicitSql\Caster<mixed>> $class 変換クラス
     */
    public function __construct(
        public string $class,
    ) {}
}
