<?php

declare(strict_types=1);

namespace ExplicitSql\Attributes;

/**
 * プロパティに対応するカラム名を明示する(requirements.md 4.2「カラム名とプロパティ名の対応」)。
 *
 * カラム名からプロパティ名への自動の変換(`created_at` → `createdAt`)の代わりに、この名前のカラムを対応させる。
 * `#[Embedded]` で埋め込んだクラスの中では、接頭辞を付けた名前になる。
 *
 * ```php
 * #[Column('UserId')]
 * public readonly int $userId;
 * ```
 */
#[\Attribute(\Attribute::TARGET_PROPERTY)]
final readonly class Column
{
    /**
     * カラム名を指定する。
     *
     * @param string $name カラム名(大文字と小文字を区別する)
     */
    public function __construct(
        public string $name,
    ) {}
}
