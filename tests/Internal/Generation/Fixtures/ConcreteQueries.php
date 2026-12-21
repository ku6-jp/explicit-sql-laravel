<?php

declare(strict_types=1);

namespace ExplicitSql\Tests\Internal\Generation\Fixtures;

/**
 * `#[AutoImplement]` を付けた具象クラス(宣言の誤り)。
 */
#[\ExplicitSql\Attributes\AutoImplement]
final class ConcreteQueries extends \ExplicitSql\Dao {}
