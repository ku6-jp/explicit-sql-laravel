<?php

declare(strict_types=1);

namespace ExplicitSql\Internal\Hydration;

/**
 * 1つのクラスの計画: 生成するクラスと、設定するプロパティの項目の並び(design.md 4.3)。
 *
 * @internal
 */
final readonly class ClassPlan
{
    /**
     * クラスの計画を作る。
     *
     * @param \ReflectionClass<object> $class 生成するクラス
     * @param list<ValueMember|EmbeddedMember> $members 設定するプロパティの項目
     */
    public function __construct(
        public \ReflectionClass $class,
        public array $members,
    ) {}
}
