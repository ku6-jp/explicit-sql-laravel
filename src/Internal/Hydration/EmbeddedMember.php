<?php

declare(strict_types=1);

namespace ExplicitSql\Internal\Hydration;

/**
 * 計画の埋め込みの項目(`#[Embedded]`): 埋め込んだクラスを生成して、1つのプロパティに設定する(design.md 4.3)。
 *
 * @internal
 */
final readonly class EmbeddedMember
{
    /**
     * 埋め込みの項目を作る。
     *
     * @param \ReflectionProperty $property 設定するプロパティ
     * @param bool $nullable null を設定できるかどうか
     * @param ClassPlan $plan 埋め込んだクラスの計画(接頭辞を付けたもの)
     * @param list<int> $indexes 中のすべての値の項目の番号(入れ子の埋め込みの中も含む。すべて NULL なら null にするため)
     */
    public function __construct(
        public \ReflectionProperty $property,
        public bool $nullable,
        public ClassPlan $plan,
        public array $indexes,
    ) {}
}
