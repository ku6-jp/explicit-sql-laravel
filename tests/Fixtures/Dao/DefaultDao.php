<?php

declare(strict_types=1);

namespace ExplicitSql\Tests\Fixtures\Dao;

/**
 * 今の接続と同じ接続名を指定した DAO。
 */
#[\ExplicitSql\Attributes\Connection('default')]
final class DefaultDao extends ItemDao {}
