<?php

declare(strict_types=1);

namespace ExplicitSql\Internal\Template;

use ExplicitSql\Exceptions\SqlTemplateSyntaxException;

/**
 * テンプレートの字句解析(design.md 2.1 の①)。
 *
 * - SQL の部分と `{{ }}` / `{% %}` / `{# #}` を切り分け、区切りの内側をトークンに分ける。
 * - `{% verbatim %}` から `{% endverbatim %}` までの中身は解析せず、SQL の部分として扱う。
 * - 制御構文(`{% %}`)とコメント(`{# #}`)だけの行は、行ごと取り除く(requirements.md 3.4)。
 * - コメントはトークンにしない。
 *
 * @internal
 */
final class Lexer
{
    /**
     * 区切りの内側のトークン(文字列リテラルを除く)。
     *
     * 整数は、先頭の 0 や 16 進数などを誤って受け入れないよう、数字で始まる語をまとめて取り出してから検査する。
     */
    private const string TOKEN_PATTERN = <<<'REGEX'
        /\G(?:
            (?<variable>\$[A-Za-z_][A-Za-z0-9_]*)
          | (?<fqn>\\[A-Za-z_][A-Za-z0-9_]*(?:\\[A-Za-z_][A-Za-z0-9_]*)*)
          | (?<name>[A-Za-z_][A-Za-z0-9_]*)
          | (?<number>-?[0-9][A-Za-z0-9_]*)
          | (?<punct>===|!==|&&|\|\||\.\.\.|::|->|[!()\[\],:])
        )/x
        REGEX;

    /**
     * 記号とトークンの種類の対応。
     *
     * キーは TOKEN_PATTERN の punct で取り出せる記号と一致させる。
     *
     * @var array<string, TokenType>
     */
    private const array PUNCTUATION = [
        '===' => TokenType::Identical,
        '!==' => TokenType::NotIdentical,
        '!' => TokenType::Not,
        '&&' => TokenType::And,
        '||' => TokenType::Or,
        '(' => TokenType::OpenParen,
        ')' => TokenType::CloseParen,
        '[' => TokenType::OpenBracket,
        ']' => TokenType::CloseBracket,
        ',' => TokenType::Comma,
        ':' => TokenType::Colon,
        '::' => TokenType::DoubleColon,
        '->' => TokenType::Arrow,
        '...' => TokenType::Ellipsis,
    ];

    /**
     * 配列の展開の型(`<...>` の内側)に使える文字(requirements.md 3.4)。
     */
    private const string SQL_TYPE_CHARACTERS = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789_ ()[],.';

    /** 解析中のテンプレート(tokenize() の呼び出しごとに設定する) */
    private string $source = '';

    /** 解析中のテンプレートの長さ(バイト数) */
    private int $length = 0;

    /** lineAt() が前回に行番号を求めた位置(バイト単位) */
    private int $lineCacheOffset = 0;

    /** lineAt() が前回に求めた行番号(1から数える) */
    private int $lineCacheLine = 1;

    /**
     * テンプレートをトークン列に分ける。
     *
     * @param string $template テンプレートの文字列
     *
     * @return list<Token> トークン列。最後は必ず TokenType::End
     *
     * @throws SqlTemplateSyntaxException テンプレートの構文が誤っている場合
     */
    public function tokenize(string $template): array
    {
        $this->source = $template;
        $this->length = strlen($template);
        $this->lineCacheOffset = 0;
        $this->lineCacheLine = 1;

        $segments = $this->split();
        $this->trimStandaloneLines($segments);

        return $this->emit($segments);
    }

    /**
     * テンプレートを、SQL の部分、区切り、コメント、verbatim に切り分ける。
     *
     * @return list<Segment> 出現順のセグメント
     *
     * @throws SqlTemplateSyntaxException 区切りが閉じていない場合など
     */
    private function split(): array
    {
        $segments = [];
        $pos = 0;

        while ($pos < $this->length) {
            if (preg_match('/\{[{%#]/', $this->source, $match, PREG_OFFSET_CAPTURE, $pos) !== 1) {
                $segments[] = $this->sqlSegment($pos, substr($this->source, $pos));
                break;
            }

            $start = $match[0][1];
            if ($start > $pos) {
                $segments[] = $this->sqlSegment($pos, substr($this->source, $pos, $start - $pos));
            }

            $opener = $this->source[$start + 1];

            if ($opener === '#') {
                [$segment, $pos] = $this->readComment($start);
                $segments[] = $segment;
                continue;
            }

            if ($opener === '%' && preg_match('/\G\{%\s*verbatim\s*%\}/', $this->source, $open, 0, $start) === 1) {
                [$verbatim, $pos] = $this->readVerbatim($start, $start + strlen($open[0]));
                $segments = [...$segments, ...$verbatim];
                continue;
            }

            $isOutput = $opener === '{';
            [$tokens, $pos] = $this->tokenizeTag($start, $isOutput);
            $segments[] = $this->tagSegment($isOutput ? SegmentKind::Output : SegmentKind::Block, $start, $tokens);
        }

        return $segments;
    }

    /**
     * コメント(`{# ... #}`)を読む。
     *
     * @param int $start `{#` の位置
     *
     * @return array{Segment, int} コメントのセグメントと、`#}` の次の位置
     *
     * @throws SqlTemplateSyntaxException コメントが閉じていない場合
     */
    private function readComment(int $start): array
    {
        $end = strpos($this->source, '#}', $start + 2);
        if ($end === false) {
            throw new SqlTemplateSyntaxException('Unclosed comment. Expected "#}".', $this->lineAt($start));
        }

        return [$this->tagSegment(SegmentKind::Comment, $start, []), $end + 2];
    }

    /**
     * verbatim(`{% verbatim %} ... {% endverbatim %}`)を読む。中身は解釈せず、そのまま出力する部分とする。
     *
     * @param int $start `{% verbatim %}` の位置
     * @param int $contentStart `{% verbatim %}` の次の位置(中身の先頭)
     *
     * @return array{list<Segment>, int} 開く区切り、中身、閉じる区切りのセグメントと、`{% endverbatim %}` の次の位置
     *
     * @throws SqlTemplateSyntaxException verbatim が閉じていない場合
     */
    private function readVerbatim(int $start, int $contentStart): array
    {
        $close = [];
        if (preg_match('/\{%\s*endverbatim\s*%\}/', $this->source, $close, PREG_OFFSET_CAPTURE, $contentStart) !== 1) {
            throw new SqlTemplateSyntaxException('Unclosed verbatim block. Expected "{% endverbatim %}".', $this->lineAt($start));
        }

        $closeStart = $close[0][1];
        $segments = [
            $this->tagSegment(SegmentKind::VerbatimTag, $start, []),
            $this->textSegment(SegmentKind::Raw, $contentStart, substr($this->source, $contentStart, $closeStart - $contentStart)),
            $this->tagSegment(SegmentKind::VerbatimTag, $closeStart, []),
        ];

        return [$segments, $closeStart + strlen($close[0][0])];
    }

    /**
     * `{{ ... }}` または `{% ... %}` の内側をトークンに分ける。
     *
     * 閉じる区切りは、トークンを順に読みながら探す。文字列リテラルの中の `}}` や `%}` を区切りと取り違えないため。
     *
     * @param int $start 開く区切り(`{{` / `{%`)の位置
     * @param bool $isOutput `{{ }}` なら true、`{% %}` なら false
     *
     * @return array{list<Token>, int} 開く区切りと閉じる区切りを含むトークンと、閉じる区切りの次の位置
     *
     * @throws SqlTemplateSyntaxException 区切りが閉じていない場合、使えない文字や書き方がある場合
     */
    private function tokenizeTag(int $start, bool $isOutput): array
    {
        $close = $isOutput ? '}}' : '%}';
        $tokens = [
            new Token(
                $isOutput ? TokenType::OutputStart : TokenType::BlockStart,
                $isOutput ? '{{' : '{%',
                $this->lineAt($start),
            ),
        ];
        $pos = $start + 2;

        while (true) {
            $pos += strspn($this->source, " \t\r\n", $pos);

            if ($pos >= $this->length) {
                throw new SqlTemplateSyntaxException(sprintf('Unclosed tag. Expected "%s".', $close), $this->lineAt($start));
            }

            $line = $this->lineAt($pos);

            if (substr_compare($this->source, $close, $pos, 2) === 0) {
                $tokens[] = new Token($isOutput ? TokenType::OutputEnd : TokenType::BlockEnd, $close, $line);

                return [$tokens, $pos + 2];
            }

            [$tokens[], $pos] = $this->readToken($pos, $line);
        }
    }

    /**
     * 区切りの内側の、トークンを1つ読む。
     *
     * @param int $pos トークンの先頭の位置(空白ではない)
     * @param int $line トークンの行番号
     *
     * @return array{Token, int} トークンと、トークンの次の位置
     *
     * @throws SqlTemplateSyntaxException 使えない文字や書き方がある場合
     */
    private function readToken(int $pos, int $line): array
    {
        $char = $this->source[$pos];

        if ($char === "'") {
            [$value, $next] = $this->readString($pos);

            return [new Token(TokenType::String, $value, $line), $next];
        }

        if ($char === '<') {
            [$value, $next] = $this->readSqlType($pos);

            return [new Token(TokenType::SqlType, $value, $line), $next];
        }

        if ($char === '"') {
            throw new SqlTemplateSyntaxException('Double-quoted strings are not supported. Use single quotes.', $line);
        }

        $match = [];
        if (preg_match(self::TOKEN_PATTERN, $this->source, $match, PREG_UNMATCHED_AS_NULL, $pos) !== 1) {
            throw new SqlTemplateSyntaxException(sprintf('Unexpected character "%s".', $char), $line);
        }

        $text = $match[0];
        if ($text === null) {
            // PREG_UNMATCHED_AS_NULL のため型の上では null になりうるが、マッチした以上、全体は必ず文字列である
            throw new \ExplicitSql\Exceptions\InternalErrorException('The whole match of TOKEN_PATTERN must not be null.');
        }

        $next = $pos + strlen($text);

        if ($match['variable'] !== null) {
            return [new Token(TokenType::Variable, substr($text, 1), $line), $next];
        }

        if ($match['fqn'] !== null) {
            return [new Token(TokenType::FullyQualifiedName, substr($text, 1), $line), $next];
        }

        if ($match['name'] !== null) {
            if ($next < $this->length && $this->source[$next] === '\\') {
                throw new SqlTemplateSyntaxException(
                    sprintf('Class names must be fully qualified with a leading backslash: "\\%s...".', $text),
                    $line,
                );
            }

            return [new Token(TokenType::Name, $text, $line), $next];
        }

        if ($match['number'] !== null) {
            if (preg_match('/^-?(?:0|[1-9][0-9]*)$/', $text) !== 1) {
                throw new SqlTemplateSyntaxException(
                    sprintf('Invalid integer "%s". Only decimal integers without leading zeros are allowed.', $text),
                    $line,
                );
            }

            return [new Token(TokenType::Integer, $text, $line), $next];
        }

        return [new Token(self::PUNCTUATION[$text], $text, $line), $next];
    }

    /**
     * シングルクォートの文字列リテラルを読む。
     *
     * エスケープは PHP と同じく `\'` と `\\` だけを解釈し、それ以外のバックスラッシュはそのまま残す(requirements.md 3.4)。
     *
     * @param int $start 開くクォートの位置
     *
     * @return array{string, int} エスケープを解除した値と、閉じるクォートの次の位置
     *
     * @throws SqlTemplateSyntaxException 文字列リテラルが閉じていない場合
     */
    private function readString(int $start): array
    {
        $value = '';
        $pos = $start + 1;

        while (true) {
            $span = strcspn($this->source, "'\\", $pos);
            $value .= substr($this->source, $pos, $span);
            $pos += $span;

            if ($pos >= $this->length) {
                throw new SqlTemplateSyntaxException('Unclosed string literal.', $this->lineAt($start));
            }

            if ($this->source[$pos] === "'") {
                return [$value, $pos + 1];
            }

            $next = $this->source[$pos + 1] ?? '';
            if ($next === "'" || $next === '\\') {
                $value .= $next;
                $pos += 2;
            } else {
                $value .= '\\';
                $pos += 1;
            }
        }
    }

    /**
     * 配列の展開の型(`<bigint>` など)を読む。
     *
     * `<` から `>` までをそのまま型とする。使える文字は SQL_TYPE_CHARACTERS に限る(requirements.md 3.4)。
     *
     * @param int $start `<` の位置
     *
     * @return array{string, int} 前後の空白を除いた型と、`>` の次の位置
     *
     * @throws SqlTemplateSyntaxException 使えない文字がある場合、`>` で閉じていない場合、型が空の場合
     */
    private function readSqlType(int $start): array
    {
        $contentStart = $start + 1;
        $end = $contentStart + strspn($this->source, self::SQL_TYPE_CHARACTERS, $contentStart);

        if ($end >= $this->length || $this->source[$end] !== '>') {
            // 改行などの制御文字は、メッセージが崩れないよう \n の形で示す
            $found = $end >= $this->length ? 'end of template' : sprintf('"%s"', addcslashes($this->source[$end], "\0..\37"));

            throw new SqlTemplateSyntaxException(
                sprintf('Expected ">" to close the SQL type, but found %s. Only letters, digits, "_", spaces, "(", ")", "[", "]", "," and "." are allowed in the SQL type.', $found),
                $this->lineAt($end < $this->length ? $end : $start),
            );
        }

        $type = trim(substr($this->source, $contentStart, $end - $contentStart));
        if ($type === '') {
            throw new SqlTemplateSyntaxException('The SQL type in "<...>" must not be empty.', $this->lineAt($start));
        }

        return [$type, $end + 1];
    }

    /**
     * 制御構文とコメントだけの行を、行ごと取り除く。
     *
     * 行の判定は元の文字列で行い、取り除く量(headCut / tailCut)だけを各セグメントに記録する。
     * 1つの改行を挟んで前後の行がどちらも取り除かれる場合に、判定が先の除去の影響を受けないようにするため。
     *
     * @param list<Segment> $segments split() の結果。取り除く量を書き込む
     */
    private function trimStandaloneLines(array $segments): void
    {
        $count = count($segments);
        $i = 0;

        while ($i < $count) {
            if (!$segments[$i]->kind->isStandalone()) {
                $i++;
                continue;
            }

            $last = self::standaloneGroupEnd($segments, $i);
            $before = $i - 1;
            $after = $last + 1;
            $startsLine = $before < 0 || $this->endsWithLineStart($segments[$before], $before === 0);
            $endsLine = $after >= $count || $this->startsWithLineEnd($segments[$after], $after === ($count - 1));

            if ($startsLine && $endsLine) {
                self::cutLine($segments, $i, $last);
            }

            $i = $last + 1;
        }
    }

    /**
     * 同じ行に並ぶ制御構文とコメント(間は空白だけ)のまとまりの、最後のセグメントを探す。
     *
     * @param list<Segment> $segments セグメント
     * @param int $first まとまりの最初のセグメント(制御構文かコメント)
     *
     * @return int まとまりの最後のセグメント(制御構文かコメント)
     */
    private static function standaloneGroupEnd(array $segments, int $first): int
    {
        $count = count($segments);
        $last = $first;
        for ($j = $first + 1; $j < $count; $j++) {
            if ($segments[$j]->kind->isStandalone()) {
                $last = $j;
                continue;
            }

            // 空白だけのテキストは、次が制御構文かコメントなら、まとまりの間の空白とする
            $isGap =
                $segments[$j]->kind->isText()
                && self::isHorizontalWhitespace($segments[$j]->text)
                && ($j + 1) < $count
                && $segments[$j + 1]->kind->isStandalone();
            if (!$isGap) {
                break;
            }
        }

        return $last;
    }

    /**
     * 制御構文とコメントだけの行を取り除くよう、前後と間のセグメントに取り除く量を記録する。
     *
     * @param list<Segment> $segments セグメント。取り除く量を書き込む
     * @param int $first まとまりの最初のセグメント
     * @param int $last まとまりの最後のセグメント
     */
    private static function cutLine(array $segments, int $first, int $last): void
    {
        // 前のセグメントからは、行頭の字下げを取り除く
        if ($first > 0) {
            $text = $segments[$first - 1]->text;
            $newline = strrpos($text, "\n");
            $segments[$first - 1]->tailCut = $newline === false ? strlen($text) : strlen($text) - $newline - 1;
        }

        // まとまりの間の空白は、すべて取り除く
        for ($k = $first; $k <= $last; $k++) {
            if (!$segments[$k]->kind->isText()) {
                continue;
            }

            $segments[$k]->headCut = strlen($segments[$k]->text);
        }

        // 次のセグメントからは、行末の改行までを取り除く
        if (($last + 1) < count($segments)) {
            $text = $segments[$last + 1]->text;
            $newline = strpos($text, "\n");
            $segments[$last + 1]->headCut = $newline === false ? strlen($text) : $newline + 1;
        }
    }

    /**
     * セグメントからトークン列を作る。
     *
     * SQL の部分は、記録した量を取り除いてから Text にする。隣り合った Text は1つにまとめ、最後に End を加える。
     *
     * @param list<Segment> $segments trimStandaloneLines() の結果
     *
     * @return list<Token> トークン列。最後は必ず TokenType::End
     */
    private function emit(array $segments): array
    {
        $tokens = [];

        foreach ($segments as $segment) {
            if ($segment->kind->isText()) {
                $text = $segment->text;
                $length = strlen($text) - $segment->headCut - $segment->tailCut;
                if ($length <= 0) {
                    continue;
                }

                $value = substr($text, $segment->headCut, $length);
                $line = $segment->line + substr_count($text, "\n", 0, $segment->headCut);

                $lastKey = array_key_last($tokens);
                if ($lastKey !== null && $tokens[$lastKey]->type === TokenType::Text) {
                    // コメントや verbatim を取り除いた結果、隣り合った SQL の部分は1つにまとめる
                    $previous = $tokens[$lastKey];
                    $tokens[$lastKey] = new Token(TokenType::Text, $previous->value . $value, $previous->line);
                } else {
                    $tokens[] = new Token(TokenType::Text, $value, $line);
                }

                continue;
            }

            foreach ($segment->tokens as $token) {
                $tokens[] = $token;
            }
        }

        $tokens[] = new Token(TokenType::End, '', substr_count($this->source, "\n") + 1);

        return $tokens;
    }

    /**
     * 直前の SQL の部分が、行の先頭(改行の後に空白だけ)で終わっているか。
     *
     * @param Segment $segment 制御構文の直前のセグメント
     * @param bool $isFirst $segment がテンプレートの先頭のセグメントか(改行がなくても、空白だけなら行の先頭とみなす)
     *
     * @return bool 行の先頭で終わっていれば true。SQL の部分でなければ false
     */
    private function endsWithLineStart(Segment $segment, bool $isFirst): bool
    {
        if (!$segment->kind->isText()) {
            return false;
        }

        $text = $segment->text;
        $newline = strrpos($text, "\n");
        if ($newline === false) {
            return $isFirst && self::isHorizontalWhitespace($text);
        }

        return self::isHorizontalWhitespace(substr($text, $newline + 1));
    }

    /**
     * 直後の SQL の部分が、行の終わり(空白の後に改行)で始まっているか。
     *
     * @param Segment $segment 制御構文の直後のセグメント
     * @param bool $isLast $segment がテンプレートの最後のセグメントか(改行がなくても、空白だけなら行の終わりとみなす)
     *
     * @return bool 行の終わりで始まっていれば true。SQL の部分でなければ false
     */
    private function startsWithLineEnd(Segment $segment, bool $isLast): bool
    {
        if (!$segment->kind->isText()) {
            return false;
        }

        $text = $segment->text;
        $newline = strpos($text, "\n");
        if ($newline === false) {
            return $isLast && self::isHorizontalWhitespace($text);
        }

        return self::isHorizontalWhitespace(substr($text, 0, $newline));
    }

    /**
     * SQL の部分(verbatim の中を除く)のセグメントを作る。
     *
     * 閉じる区切りが、対応する開く区切りなしに現れた場合はエラーにする(requirements.md 3.4)。
     * 開く区切りの書き忘れ(`{ $id }}` など)の可能性が高いため。
     *
     * @param int $offset SQL の部分の開始位置
     * @param string $text SQL の部分の文字列
     *
     * @return Segment 種類が Sql のセグメント
     *
     * @throws SqlTemplateSyntaxException 閉じる区切りが単独で現れた場合
     */
    private function sqlSegment(int $offset, string $text): Segment
    {
        $match = [];
        if (preg_match('/[}%#]\}/', $text, $match, PREG_OFFSET_CAPTURE) === 1) {
            throw new SqlTemplateSyntaxException(
                sprintf('Unexpected "%s" without a matching opening delimiter. Use {%% verbatim %%} to write it in SQL.', $match[0][0]),
                $this->lineAt($offset + $match[0][1]),
            );
        }

        return $this->textSegment(SegmentKind::Sql, $offset, $text);
    }

    /**
     * 文字列を持つセグメント(SQL の部分、verbatim の中身)を作る。
     *
     * @param SegmentKind $kind セグメントの種類(Sql または Raw)
     * @param int $offset 文字列の開始位置
     * @param string $text 文字列
     *
     * @return Segment 作ったセグメント
     */
    private function textSegment(SegmentKind $kind, int $offset, string $text): Segment
    {
        return new Segment($kind, $this->lineAt($offset), text: $text);
    }

    /**
     * 区切りのセグメント(`{{ }}`、`{% %}`、`{# #}`、verbatim のタグ)を作る。
     *
     * @param SegmentKind $kind セグメントの種類(Output、Block、Comment、VerbatimTag のいずれか)
     * @param int $offset 開く区切りの位置
     * @param list<Token> $tokens 区切りの内側のトークン(コメントと verbatim のタグは空)
     *
     * @return Segment 作ったセグメント
     */
    private function tagSegment(SegmentKind $kind, int $offset, array $tokens): Segment
    {
        return new Segment($kind, $this->lineAt($offset), tokens: $tokens);
    }

    /**
     * 位置から行番号を求める。
     *
     * 字句解析では位置が前に進む順に呼ぶため、前回の結果から差分だけを数える。
     * 前回より前の位置を渡された場合は、先頭から数え直す。
     *
     * @param int $offset テンプレートの中の位置(バイト単位)
     *
     * @return int 行番号(1から数える)
     */
    private function lineAt(int $offset): int
    {
        if ($offset < $this->lineCacheOffset) {
            $this->lineCacheOffset = 0;
            $this->lineCacheLine = 1;
        }

        $this->lineCacheLine += substr_count(
            $this->source,
            "\n",
            $this->lineCacheOffset,
            $offset - $this->lineCacheOffset,
        );
        $this->lineCacheOffset = $offset;

        return $this->lineCacheLine;
    }

    /**
     * 空白(改行を除く)だけからなるか。空文字列も含む。
     *
     * @param string $text 調べる文字列
     *
     * @return bool 空白(スペース、タブ、CR)だけ、または空文字列なら true
     */
    private static function isHorizontalWhitespace(string $text): bool
    {
        return strspn($text, " \t\r") === strlen($text);
    }
}
