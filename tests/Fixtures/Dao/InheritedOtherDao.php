<?php

declare(strict_types=1);

namespace ExplicitSql\Tests\Fixtures\Dao;

/**
 * 親クラスとインターフェースから、同じ接続名を受け継ぐ DAO(誤りではない)。
 */
final class InheritedOtherDao extends OtherDao implements OtherDaoInterface {}
