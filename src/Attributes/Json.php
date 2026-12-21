<?php

declare(strict_types=1);

namespace ExplicitSql\Attributes;

/**
 * プロパティの値を JSON として読み書きする(requirements.md 4.2「JSON」)。変換先は、プロパティの型で決まる。
 *
 * ```php
 * #[Json] public readonly array $tags;            // 配列
 * #[Json] public readonly PostRow $latestPost;    // データクラス
 * ```
 *
 * データクラスの配列は、`#[JsonListOf]` を使う。
 */
#[\Attribute(\Attribute::TARGET_PROPERTY)]
final readonly class Json {}
