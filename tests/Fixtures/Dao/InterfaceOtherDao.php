<?php

declare(strict_types=1);

namespace ExplicitSql\Tests\Fixtures\Dao;

/**
 * インターフェースだけで接続を指定した DAO。
 */
final class InterfaceOtherDao extends ItemDao implements OtherDaoInterface {}
