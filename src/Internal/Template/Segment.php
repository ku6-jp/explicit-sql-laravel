<?php

declare(strict_types=1);

namespace ExplicitSql\Internal\Template;

/**
 * 字句解析で、テンプレートを切り分けた1つの部分(SQL の部分、区切り、コメント、verbatim)。
 *
 * 字句解析の途中でだけ使う(design.md 2.2)。
 *
 * @internal
 */
final class Segment
{
    /**
     * 行の除去で、先頭から取り除くバイト数。
     *
     * 行の判定は元の文字列で行うため、文字列そのものは変えずに、取り除く量だけを記録する。
     */
    public int $headCut = 0;

    /** 行の除去で、末尾から取り除くバイト数(headCut と同じく、量だけを記録する) */
    public int $tailCut = 0;

    /**
     * セグメントを作る。
     *
     * @param SegmentKind $kind セグメントの種類
     * @param int $line セグメントの開始位置の行番号(1から数える)
     * @param string $text 文字列(Sql と Raw だけが持つ。ほかは空文字列)
     * @param list<Token> $tokens 区切りの内側のトークン(Output と Block だけが持つ。ほかは空)
     */
    public function __construct(
        public readonly SegmentKind $kind,
        public readonly int $line,
        public readonly string $text = '',
        public readonly array $tokens = [],
    ) {}
}
