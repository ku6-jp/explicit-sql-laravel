<?php

declare(strict_types=1);

namespace ExplicitSql\Tests\Internal\Hydration\Fixtures;

/**
 * 親クラスを継承したデータクラス。
 */
final class ChildRow extends ParentRow
{
    /** ID */
    public int $id;
}
