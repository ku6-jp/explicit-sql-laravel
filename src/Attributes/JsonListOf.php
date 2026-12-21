<?php

declare(strict_types=1);

namespace ExplicitSql\Attributes;

/**
 * プロパティの値を、データクラスの JSON の配列として読み書きする(requirements.md 4.2「JSON」)。プロパティの型は `array` に限る。
 *
 * ```php
 * #[JsonListOf(PostRow::class)] public readonly array $posts;    // PostRow の list
 * ```
 *
 * 配列やデータクラス1つを JSON として読み書きする場合は、`#[Json]` を使う。
 */
#[\Attribute(\Attribute::TARGET_PROPERTY)]
final readonly class JsonListOf
{
    /**
     * データクラスの JSON の配列として読み書きすることを指定する。
     *
     * @param class-string $class 配列の要素のデータクラス
     */
    public function __construct(
        public string $class,
    ) {}
}
