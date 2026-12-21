<?php

declare(strict_types=1);

namespace ExplicitSql\Tests\Fixtures\Scan\Broken;

/**
 * 定義に誤りのある、自動実装の DAO。
 */
#[\ExplicitSql\Attributes\AutoImplement]
abstract class BrokenStockDao extends \ExplicitSql\Dao
{
    /**
     * 戻り値の型が nullable でない。
     *
     * @return \ExplicitSql\Tests\Fixtures\ItemRow 行
     */
    #[\ExplicitSql\Attributes\FetchOne(\ExplicitSql\Tests\Fixtures\ItemRow::class, 'SELECT id, name FROM items')]
    abstract public function first(): \ExplicitSql\Tests\Fixtures\ItemRow;
}
