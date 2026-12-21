<?php

declare(strict_types=1);

namespace ExplicitSql\Tests\Fixtures\Dao;

/**
 * 別の接続を使う DAO。
 */
#[\ExplicitSql\Attributes\Connection('other')]
class OtherDao extends ItemDao {}
