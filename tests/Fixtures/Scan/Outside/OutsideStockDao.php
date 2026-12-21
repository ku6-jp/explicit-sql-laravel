<?php

declare(strict_types=1);

namespace ExplicitSql\Tests\Fixtures\Scan\Outside;

/**
 * 走査の範囲外にある、自動実装の DAO。
 */
#[\ExplicitSql\Attributes\AutoImplement]
abstract class OutsideStockDao extends \ExplicitSql\Dao
{
    /**
     * 行の数を数える。
     *
     * @return int 行の数
     */
    #[\ExplicitSql\Attributes\FetchValue('int', 'SELECT count(*) FROM items')]
    abstract public function countAll(): int;
}
