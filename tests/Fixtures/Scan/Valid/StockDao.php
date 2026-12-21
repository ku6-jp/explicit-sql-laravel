<?php

declare(strict_types=1);

namespace ExplicitSql\Tests\Fixtures\Scan\Valid;

/**
 * 走査で見つかる、自動実装の DAO(抽象クラス)。
 */
#[\ExplicitSql\Attributes\AutoImplement]
abstract class StockDao extends \ExplicitSql\Dao
{
    /**
     * 行の数を数える。
     *
     * @return int 行の数
     */
    #[\ExplicitSql\Attributes\FetchValue('int', 'SELECT count(*) FROM items')]
    abstract public function countAll(): int;
}
