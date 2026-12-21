<?php

declare(strict_types=1);

namespace ExplicitSql\Tests\Internal\Generation\Fixtures;

/**
 * 生成したクラスが使う定数の名前を、親で宣言したクラス(宣言の誤り)。
 */
#[\ExplicitSql\Attributes\AutoImplement]
abstract class ReservedQueries extends \ExplicitSql\Dao
{
    /** 生成したクラスと衝突する定数 */
    protected const array EXPLICIT_SQL = [];
}
