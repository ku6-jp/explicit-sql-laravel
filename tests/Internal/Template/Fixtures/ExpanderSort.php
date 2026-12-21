<?php

declare(strict_types=1);

namespace ExplicitSql\Tests\Internal\Template\Fixtures;

/**
 * 展開のテストで、match に enum を渡す場合に使う enum。
 */
enum ExpanderSort: string
{
    /** 名前の順 */
    case Name = 'name';

    /** 作成日時の順 */
    case Created = 'created';
}
