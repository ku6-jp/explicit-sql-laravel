<?php

declare(strict_types=1);

namespace ExplicitSql\Internal\Hydration;

/**
 * データクラスのマッピング計画(design.md 4.3)。クラスの計画の木と、カラムから値の項目を探すための表を持つ。
 *
 * @internal
 */
final readonly class MappingPlan
{
    /**
     * 計画を作る。
     *
     * @param ClassPlan $root データクラスの計画
     * @param list<ValueMember> $values すべての値の項目(番号の順。入れ子の埋め込みの中も含む)
     * @param array<string, int> $columns `#[Column]` で明示したカラム名 => 値の項目の番号
     * @param array<string, array<string, int>> $properties 接頭辞 => (プロパティ名 => 値の項目の番号)。`#[Column]` のない値の項目
     * @param bool $json JSON の中のクラスの計画かどうか(カラムの代わりに JSON のオブジェクトのキーに対応する)
     */
    public function __construct(
        public ClassPlan $root,
        public array $values,
        public array $columns,
        public array $properties,
        public bool $json,
    ) {}
}
