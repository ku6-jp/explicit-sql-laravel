<?php

declare(strict_types=1);

namespace ExplicitSql\Tests\Fixtures\Dao;

/**
 * 部品を持つ、手書きの DAO。
 */
class ItemDao extends \ExplicitSql\Dao
{
    // @mago-expect lint:missing-docs
    /** 対象の行の条件 */
    #[\ExplicitSql\Attributes\Fragment]
    protected const string TARGET = <<<'SQL'
        {{ identifier($alias) }}.id = 1
        SQL;

    /**
     * 部品の条件に合う行の名前を返す。
     *
     * @return list<mixed> 名前
     */
    public function targetNames(): array
    {
        return $this->sql->fetchColumn('string', <<<'SQL'
            SELECT i.name FROM items i WHERE {% include TARGET(alias: 'i') %} ORDER BY i.id
            SQL);
    }
}
