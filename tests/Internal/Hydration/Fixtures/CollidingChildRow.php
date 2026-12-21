<?php

declare(strict_types=1);

namespace ExplicitSql\Tests\Internal\Hydration\Fixtures;

/**
 * 親クラスの private プロパティと同じ名前のプロパティを宣言したデータクラス(定義の誤り)。
 */
final class CollidingChildRow extends ParentRow
{
    /** 親クラスの private プロパティと同じ名前 */
    public string $note;
}
