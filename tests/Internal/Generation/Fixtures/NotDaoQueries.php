<?php

declare(strict_types=1);

namespace ExplicitSql\Tests\Internal\Generation\Fixtures;

/**
 * `Dao` を継承していない抽象クラス(宣言の誤り)。
 */
#[\ExplicitSql\Attributes\AutoImplement]
abstract class NotDaoQueries {}
