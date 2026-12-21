<?php

declare(strict_types=1);

namespace ExplicitSql\Tests\Internal\Execution\Fixtures;

/**
 * 型を指定しない配列の展開を含む部品を持つクラス。
 */
final class SpreadDao
{
    // @mago-expect lint:missing-docs
    /** ID の条件(2行目に配列の展開がある) */
    #[\ExplicitSql\Attributes\Fragment]
    public const string IN_IDS = <<<'SQL'
        id
        IN ({{ ...$ids }})
        SQL;
}
