<?php

declare(strict_types=1);

namespace ExplicitSql\Tests\Internal\Hydration\Fixtures;

/**
 * 埋め込むクラス(住所)。
 */
final readonly class Address
{
    /** 郵便番号 */
    public string $postalCode;

    /** 都道府県(カラム名を明示する。接頭辞が付く) */
    #[\ExplicitSql\Attributes\Column('pref')]
    public ?string $prefecture;
}
