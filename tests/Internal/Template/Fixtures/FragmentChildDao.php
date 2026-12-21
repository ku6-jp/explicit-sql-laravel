<?php

declare(strict_types=1);

namespace ExplicitSql\Tests\Internal\Template\Fixtures;

/**
 * 部品の解決のテストで、親クラスの部品を上書きする子クラス(design.md 3.3 の例)。
 */
final class FragmentChildDao extends \ExplicitSql\Tests\Internal\Template\Fixtures\FragmentDao
{
    // @mago-expect lint:missing-docs
    /** 親クラスの VISIBLE を上書きする部品 */
    #[\ExplicitSql\Attributes\Fragment]
    protected const string VISIBLE = '{{ identifier($alias) }}.deleted_at IS NULL AND {{ identifier($alias) }}.suspended = false';
}
