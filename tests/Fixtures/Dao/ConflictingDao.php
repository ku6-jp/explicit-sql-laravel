<?php

declare(strict_types=1);

namespace ExplicitSql\Tests\Fixtures\Dao;

/**
 * 親クラスと異なる接続名を指定した DAO(定義の誤り)。
 */
#[\ExplicitSql\Attributes\Connection('default')]
final class ConflictingDao extends OtherDao {}
