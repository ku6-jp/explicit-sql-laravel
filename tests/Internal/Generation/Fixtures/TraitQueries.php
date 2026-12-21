<?php

declare(strict_types=1);

namespace ExplicitSql\Tests\Internal\Generation\Fixtures;

/**
 * `#[AutoImplement]` を付けたトレイト(宣言の誤り)。
 */
#[\ExplicitSql\Attributes\AutoImplement]
trait TraitQueries {}
