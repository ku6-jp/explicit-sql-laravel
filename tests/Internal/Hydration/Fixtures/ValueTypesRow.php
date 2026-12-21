<?php

declare(strict_types=1);

namespace ExplicitSql\Tests\Internal\Hydration\Fixtures;

/**
 * プリミティブ型以外の、自動で変換する型のプロパティを持つデータクラス。
 */
final readonly class ValueTypesRow
{
    /** 状態 */
    public \ExplicitSql\Tests\Internal\Types\Fixtures\IntStatus $status;

    /** メールアドレス */
    public ?\ExplicitSql\Tests\Internal\Types\Fixtures\EmailAddress $email;

    /** 変換しない値 */
    public mixed $raw;

    /** 有効かどうか */
    public bool $active;

    /** 得点 */
    public float $score;
}
