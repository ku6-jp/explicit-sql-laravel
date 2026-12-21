<?php

declare(strict_types=1);

namespace ExplicitSql\Tests\Fixtures\Dao;

/**
 * 親の部品を上書きする DAO。親の手書きのメソッドは、この部品を使う。
 */
final class OverridingItemDao extends ItemDao
{
    // @mago-expect lint:missing-docs
    /** 対象の行の条件(すべての行) */
    #[\ExplicitSql\Attributes\Fragment]
    protected const string TARGET = <<<'SQL'
        {{ identifier($alias) }}.id > 0
        SQL;
}
