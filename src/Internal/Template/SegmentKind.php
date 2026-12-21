<?php

declare(strict_types=1);

namespace ExplicitSql\Internal\Template;

/**
 * 字句解析のセグメントの種類。
 *
 * @internal
 */
enum SegmentKind
{
    /** SQL の部分(verbatim の外)。閉じる区切りが単独で現れたらエラーにする */
    case Sql;

    /** verbatim の中身。解析せず、SQL の部分として出力する */
    case Raw;

    /** `{{ ... }}`。行の除去の対象にしない */
    case Output;

    /** `{% ... %}`(verbatim を除く)。行の除去の対象にする */
    case Block;

    /** `{# ... #}`。トークンにしない。行の除去の対象にする */
    case Comment;

    /** `{% verbatim %}` / `{% endverbatim %}`。トークンにしない。行の除去の対象にする */
    case VerbatimTag;

    /**
     * 行の除去の対象になる種類か。
     *
     * @return bool Block、Comment、VerbatimTag なら true
     */
    public function isStandalone(): bool
    {
        return $this === self::Block || $this === self::Comment || $this === self::VerbatimTag;
    }

    /**
     * 文字列を持つ種類(SQL の部分として出力するもの)か。
     *
     * @return bool Sql、Raw なら true
     */
    public function isText(): bool
    {
        return $this === self::Sql || $this === self::Raw;
    }
}
