<?php

declare(strict_types=1);

namespace ExplicitSql\Tests\Fixtures\Dao;

/**
 * 別の接続を指定したインターフェース。
 */
#[\ExplicitSql\Attributes\Connection('other')]
interface OtherDaoInterface {}
