<?php

declare(strict_types=1);

namespace ExplicitSql\Internal\Template;

/**
 * 展開(design.md 2.1 の⑤)の結果。SQL と、バインドする値の一覧を持つ。
 *
 * @internal
 */
final readonly class Expansion
{
    /**
     * 展開の結果を作る。
     *
     * @param string $sql プレースホルダ(`?`)を含む SQL
     * @param list<BoundValue> $values バインドする値(`?` の順)
     */
    public function __construct(
        public string $sql,
        public array $values,
    ) {}
}
