<?php

declare(strict_types=1);

namespace ExplicitSql\Tests\Fixtures\Scan\Valid\Nested;

/**
 * 走査で見つかる、自動実装の DAO(サブディレクトリのインターフェース)。
 */
#[\ExplicitSql\Attributes\AutoImplement]
interface StockFinder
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
}
