<?php

declare(strict_types=1);

namespace ExplicitSql\Tests\Internal\Generation\Fixtures;

/**
 * 自動実装の DAO(インターフェースで宣言したもの)。
 */
#[\ExplicitSql\Attributes\AutoImplement]
interface ItemFinder extends ItemFragments
{
    /**
     * ID で行を取得する。
     *
     * @param int $id ID
     *
     * @return ?\ExplicitSql\Tests\Fixtures\ItemRow 行。なければ null
     */
    #[\ExplicitSql\Attributes\FetchOne(\ExplicitSql\Tests\Fixtures\ItemRow::class, 'SELECT id, name FROM items WHERE id = {{ $id }}')]
    public function find(int $id): ?\ExplicitSql\Tests\Fixtures\ItemRow;

    /**
     * 親のインターフェースの部品を使い、ID で行を取得する。
     *
     * @param int $id ID
     *
     * @return ?\ExplicitSql\Tests\Fixtures\ItemRow 行。なければ null
     */
    #[\ExplicitSql\Attributes\FetchOne(\ExplicitSql\Tests\Fixtures\ItemRow::class, 'SELECT id, name FROM items WHERE {% include BY_ID(id: $id) %}')]
    public function findByFragment(int $id): ?\ExplicitSql\Tests\Fixtures\ItemRow;
}
