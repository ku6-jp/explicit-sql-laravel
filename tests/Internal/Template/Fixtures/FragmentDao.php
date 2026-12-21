<?php

declare(strict_types=1);

namespace ExplicitSql\Tests\Internal\Template\Fixtures;

use ExplicitSql\Attributes\Fragment;

/**
 * 部品の解決と展開のテストで、部品を探すクラス(DAO の代わり)。
 */
class FragmentDao implements \ExplicitSql\Tests\Internal\Template\Fixtures\FragmentInterface
{
    use FragmentTrait;

    // @mago-expect lint:missing-docs

    /** 識別子の引数だけを持つ部品 */
    #[Fragment]
    protected const string VISIBLE = '{{ identifier($alias) }}.deleted_at IS NULL';

    // @mago-expect lint:missing-docs

    /** 識別子の引数と値の引数を持つ部品 */
    #[Fragment]
    public const string SINCE = '{{ identifier($alias) }}.created_at >= {{ $since }}';

    // @mago-expect lint:missing-docs

    /** 別の部品を include する部品 */
    #[Fragment]
    protected const string NESTED = <<<'SQL'
        {% include VISIBLE(alias: 'n') %} AND n.id = {{ $id }}
        SQL;

    // @mago-expect lint:missing-docs

    /** 値の引数をそのまま埋め込む部品(プロパティの情報の引き継ぎを確かめる) */
    #[Fragment]
    protected const string SETTINGS = 'settings = {{ $settings }}';

    // @mago-expect lint:missing-docs

    /** 3行目で、値の引数を bool の判定に使う部品(部品の中のパラメータの誤りを確かめる) */
    #[Fragment]
    protected const string FLAGGED = <<<'SQL'
        a
        b
        {% if $flag %}x{% endif %}
        SQL;

    // @mago-expect lint:missing-docs

    /** FLAGGED を include する部品(入れ子の部品の中のパラメータの誤りを確かめる) */
    #[Fragment]
    protected const string OUTER_FLAGGED = '{% include FLAGGED(flag: $flag) %}';

    // @mago-expect lint:missing-docs

    /** 2行目に構文の誤りがある部品 */
    #[Fragment]
    protected const string BROKEN = "a\n{{ \$ }}";

    // @mago-expect lint:missing-docs

    /** 2行目で、存在しない部品を include する部品 */
    #[Fragment]
    protected const string INCLUDES_MISSING = "a\n{% include MISSING %}";

    // @mago-expect lint:missing-docs

    /** 互いに include し合う部品(1つ目) */
    #[Fragment]
    protected const string CYCLE_A = '{% include CYCLE_B %}';

    // @mago-expect lint:missing-docs

    /** 互いに include し合う部品(2つ目) */
    #[Fragment]
    protected const string CYCLE_B = '{% include CYCLE_A %}';

    // @mago-expect lint:missing-docs

    /** 自分自身を include する部品 */
    #[Fragment]
    protected const string SELF = '{% include SELF %}';

    // @mago-expect lint:missing-docs

    /** 2行目で、存在しないクラスを cast() に指定する部品 */
    #[Fragment]
    protected const string BAD_CAST = "a\n{{ cast(\$v, \\App\\Missing::class) }}";

    /** #[Fragment] のない定数 */
    protected const string NOT_FRAGMENT = 'x';

    // @mago-expect lint:missing-docs

    /** 値が文字列でない部品 */
    #[Fragment]
    protected const int NOT_STRING = 1;

    // @mago-expect lint:missing-docs

    /** private の部品 */
    #[Fragment]
    private const string PRIVATE_FRAGMENT = 'x';

    /**
     * private の部品の値を返す(定数を使わないままにしないため)。
     *
     * @return string private の部品のテンプレート
     */
    public function privateFragment(): string
    {
        return self::PRIVATE_FRAGMENT;
    }
}
