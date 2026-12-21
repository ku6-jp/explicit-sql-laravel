<?php

declare(strict_types=1);

namespace ExplicitSql\Tests\Internal\Template;

use ExplicitSql\Internal\Template\Lexer;
use ExplicitSql\Internal\Template\Token;
use ExplicitSql\Internal\Template\TokenType;
use PHPUnit\Framework\Attributes\DataProvider;

final class LexerTest extends \PHPUnit\Framework\TestCase
{
    /**
     * 区切りのない SQL は、そのまま1つの Text になる。
     */
    public function testPlainSql(): void
    {
        self::assertSame([['Text', 'SELECT 1']], self::lex('SELECT 1'));
    }

    /**
     * 空のテンプレートは、End だけになる。
     */
    public function testEmptyTemplate(): void
    {
        self::assertSame([], self::lex(''));
    }

    /**
     * `{{ $id }}` は、開く区切り、変数、閉じる区切りに分かれる。
     */
    public function testOutputTag(): void
    {
        self::assertSame(
            [
                ['Text', 'SELECT * FROM users WHERE id = '],
                ['OutputStart', '{{'],
                ['Variable', 'id'],
                ['OutputEnd', '}}'],
            ],
            self::lex('SELECT * FROM users WHERE id = {{ $id }}'),
        );
    }

    /**
     * プロパティの参照(`->`)と配列の要素の参照(`[...]`)をトークンに分けられる。
     */
    public function testPropertyAndArrayAccess(): void
    {
        self::assertSame(
            [
                ['OutputStart', '{{'],
                ['Variable', 'user'],
                ['Arrow', '->'],
                ['Name', 'name'],
                ['OutputEnd', '}}'],
                ['Text', ', '],
                ['OutputStart', '{{'],
                ['Variable', 'row'],
                ['OpenBracket', '['],
                ['String', 'name'],
                ['CloseBracket', ']'],
                ['OutputEnd', '}}'],
            ],
            self::lex("{{ \$user->name }}, {{ \$row['name'] }}"),
        );
    }

    /**
     * 関数の呼び出し、完全修飾名と `::class`、配列の展開(`...`)をトークンに分けられる。
     */
    public function testFunctionCallsAndSpread(): void
    {
        self::assertSame(
            [
                ['OutputStart', '{{'],
                ['Name', 'cast'],
                ['OpenParen', '('],
                ['Variable', 'price'],
                ['Comma', ','],
                ['FullyQualifiedName', 'App\Casts\MoneyCaster'],
                ['DoubleColon', '::'],
                ['Name', 'class'],
                ['CloseParen', ')'],
                ['OutputEnd', '}}'],
                ['OutputStart', '{{'],
                ['Ellipsis', '...'],
                ['Variable', 'ids'],
                ['OutputEnd', '}}'],
            ],
            self::lex('{{ cast($price, \App\Casts\MoneyCaster::class) }}{{ ...$ids }}'),
        );
    }

    /**
     * 配列の展開の型(`<...>`)は、内側の前後の空白を除いて1つのトークンになる。
     *
     * @return iterable<string, array{string, string}> 型の部分と、トークンの値
     */
    public static function sqlTypeProvider(): iterable
    {
        yield 'simple' => ['<bigint>', 'bigint'];
        yield 'with spaces' => ['<timestamp with time zone>', 'timestamp with time zone'];
        yield 'with precision' => ['<numeric(10, 2)>', 'numeric(10, 2)'];
        yield 'array' => ['<int[]>', 'int[]'];
        yield 'schema qualified' => ['<public.my_type>', 'public.my_type'];
        yield 'surrounding spaces' => ['< uuid >', 'uuid'];
    }

    /**
     * 配列の展開の型をトークンにできる。
     *
     * @param string $source 型の部分
     * @param string $expected トークンの値
     */
    #[DataProvider('sqlTypeProvider')]
    public function testSqlType(string $source, string $expected): void
    {
        self::assertSame(
            [['OutputStart', '{{'], ['Ellipsis', '...'], ['Variable', 'ids'], ['SqlType', $expected], ['OutputEnd', '}}']],
            self::lex('{{ ...$ids' . $source . ' }}'),
        );
    }

    /**
     * 条件式の演算子(`===`、`!==`、`||`、`&&`、`!`)と括弧をトークンに分けられる。
     */
    public function testConditionOperators(): void
    {
        self::assertSame(
            [
                ['BlockStart', '{%'],
                ['Name', 'if'],
                ['OpenParen', '('],
                ['Variable', 'a'],
                ['Identical', '==='],
                ['Name', 'null'],
                ['Or', '||'],
                ['Variable', 'b'],
                ['NotIdentical', '!=='],
                ['Name', 'null'],
                ['CloseParen', ')'],
                ['And', '&&'],
                ['Not', '!'],
                ['Variable', 'c'],
                ['BlockEnd', '%}'],
            ],
            self::lex('{% if ($a === null || $b !== null) && !$c %}'),
        );
    }

    /**
     * 部品の埋め込みの名前付き引数(`alias: 'u'`)をトークンに分けられる。
     */
    public function testIncludeWithNamedArguments(): void
    {
        self::assertSame(
            [
                ['BlockStart', '{%'],
                ['Name', 'include'],
                ['Name', 'VISIBLE'],
                ['OpenParen', '('],
                ['Name', 'alias'],
                ['Colon', ':'],
                ['String', 'u'],
                ['Comma', ','],
                ['Name', 'since'],
                ['Colon', ':'],
                ['Variable', 'since'],
                ['CloseParen', ')'],
                ['BlockEnd', '%}'],
            ],
            self::lex("{% include VISIBLE(alias: 'u', since: \$since) %}"),
        );
    }

    /**
     * 正しい整数のリテラル。
     *
     * @return iterable<string, array{string, string}> テンプレートに書く値と、トークンの値
     */
    public static function integerProvider(): iterable
    {
        yield 'zero' => ['0', '0'];
        yield 'positive' => ['42', '42'];
        yield 'negative' => ['-1', '-1'];
    }

    /**
     * 整数のリテラルを Integer のトークンにできる。
     *
     * @param string $source テンプレートに書く値
     * @param string $expected トークンの値
     */
    #[DataProvider('integerProvider')]
    public function testInteger(string $source, string $expected): void
    {
        self::assertSame(
            [['BlockStart', '{%'], ['Name', 'case'], ['Integer', $expected], ['BlockEnd', '%}']],
            self::lex("{% case {$source} %}"),
        );
    }

    /**
     * 正しい文字列のリテラル。
     *
     * @return iterable<string, array{string, string}> テンプレートに書く値(クォートを含む)と、エスケープを解除したトークンの値
     */
    public static function stringProvider(): iterable
    {
        yield 'plain' => ["'name'", 'name'];
        yield 'escaped quote' => ["'it\\'s'", "it's"];
        yield 'escaped backslash' => ["'a\\\\b'", 'a\\b'];
        yield 'other backslash is kept' => ["'a\\nb'", 'a\\nb'];
        yield 'closing delimiter inside' => ["'%}'", '%}'];
        yield 'empty' => ["''", ''];
    }

    /**
     * 文字列のリテラルを String のトークンにでき、エスケープを PHP と同じく解除する。
     *
     * @param string $source テンプレートに書く値(クォートを含む)
     * @param string $expected トークンの値
     */
    #[DataProvider('stringProvider')]
    public function testString(string $source, string $expected): void
    {
        self::assertSame(
            [['BlockStart', '{%'], ['Name', 'case'], ['String', $expected], ['BlockEnd', '%}']],
            self::lex("{% case {$source} %}"),
        );
    }

    /**
     * コメント(`{# #}`)はトークンにならず、前後の SQL は1つの Text にまとまる。
     */
    public function testCommentIsRemoved(): void
    {
        self::assertSame([['Text', 'SELECT 1, 2']], self::lex('SELECT 1{# 説明 #}, 2'));
    }

    /**
     * verbatim の中は解析せず、前後の SQL と1つの Text にまとまる。
     */
    public function testVerbatimIsNotParsed(): void
    {
        self::assertSame(
            [['Text', "SELECT '{{1,2},{3,4}}'::int[][]"]],
            self::lex("SELECT {% verbatim %}'{{1,2},{3,4}}'{% endverbatim %}::int[][]"),
        );
    }

    /**
     * verbatim の中の閉じる区切り(入れ子の JSON の `}}` など)は、エラーにならず SQL として扱う。
     */
    public function testClosingDelimitersInVerbatimAreText(): void
    {
        self::assertSame(
            [['Text', "SELECT '{\"a\":{\"b\":1}}'::jsonb, '%}', '#}'"]],
            self::lex("SELECT {% verbatim %}'{\"a\":{\"b\":1}}'::jsonb, '%}', '#}'{% endverbatim %}"),
        );
    }

    /**
     * コメントの中の閉じる区切りは、エラーにならない(コメントは `#}` で終わる)。
     */
    public function testClosingDelimitersInCommentAreIgnored(): void
    {
        self::assertSame([['Text', 'SELECT 1']], self::lex('SELECT 1{# }} %} #}'));
    }

    /**
     * `}` が1つだけなら、閉じる区切りではないので SQL として扱う(PostgreSQL の配列のリテラルなど)。
     */
    public function testSingleClosingBraceInSqlIsText(): void
    {
        self::assertSame([['Text', "SELECT '{1,2}', '}'"]], self::lex("SELECT '{1,2}', '}'"));
    }

    /**
     * 区切りの外の `$`(PostgreSQL のドル引用符、位置パラメータ)は、SQL として扱う。
     */
    public function testDollarQuoteInSqlIsText(): void
    {
        self::assertSame([['Text', 'SELECT $$a$$, $1']], self::lex('SELECT $$a$$, $1'));
    }

    /**
     * 制御構文だけの行は、行ごと取り除かれる。値の埋め込みのある行は残る。
     */
    public function testStandaloneBlockLinesAreRemoved(): void
    {
        $template = <<<'SQL'
            SELECT *
            FROM users
            WHERE 1 = 1
              {% if $name !== null %}
                AND name = {{ $name }}
              {% endif %}
            ORDER BY id
            SQL;

        self::assertSame("SELECT *\nFROM users\nWHERE 1 = 1\n    AND name = \nORDER BY id", self::text($template));
    }

    /**
     * 制御構文だけの行が続いても、それぞれ行ごと取り除かれる。
     */
    public function testAdjacentStandaloneLinesAreRemoved(): void
    {
        $template = "a\n{% if \$x %}\n{% endif %}\nb";

        self::assertSame("a\nb", self::text($template));
    }

    /**
     * コメントだけの行(前後に空白があってもよい)は、行ごと取り除かれる。
     */
    public function testCommentOnlyLineIsRemoved(): void
    {
        self::assertSame("a\nb", self::text("a\n  {# コメント #}  \nb"));
    }

    /**
     * 1行に制御構文とコメントが複数並んでいても、ほかに何もなければ行ごと取り除かれる。
     */
    public function testSeveralTagsOnOneLineAreRemoved(): void
    {
        self::assertSame("a\nb", self::text("a\n  {% endif %} {# x #}{% endif %}\nb"));
    }

    /**
     * テンプレートの最初の行と最後の行(改行で終わらない行)も、取り除かれる。
     */
    public function testFirstAndLastLinesAreRemoved(): void
    {
        self::assertSame("a\n", self::text("{% if \$x %}\na\n{% endif %}"));
    }

    /**
     * 値の埋め込みと同じ行にある制御構文は、取り除かない(行の空白も残る)。
     */
    public function testLineWithOutputTagIsKept(): void
    {
        self::assertSame("a\n   \nb", self::text("a\n  {% if \$x %} {{ \$y }}\nb"));
    }

    /**
     * SQL と同じ行にある制御構文は、取り除かない(行の空白も残る)。
     */
    public function testLineWithSqlIsKept(): void
    {
        self::assertSame("ORDER BY\n   u.name\n", self::text("ORDER BY\n  {% case 'name' %} u.name\n"));
    }

    /**
     * 改行が CRLF でも、制御構文だけの行を取り除ける。
     */
    public function testCrLfLineEndings(): void
    {
        self::assertSame("a\r\nb", self::text("a\r\n  {% if \$x %}\r\nb"));
    }

    /**
     * verbatim のタグだけの行も、行ごと取り除かれる。
     */
    public function testVerbatimOnOwnLines(): void
    {
        $template = "SELECT\n  {% verbatim %}\n  '{{1}}'\n  {% endverbatim %}\nFROM t";

        self::assertSame("SELECT\n  '{{1}}'\nFROM t", self::text($template));
    }

    /**
     * 各トークンに、テンプレートの中の行番号が記録される。End はテンプレートの最後の行になる。
     */
    public function testLineNumbers(): void
    {
        $tokens = new Lexer()->tokenize("SELECT\n  {% if \$a %}\n  x = {{\n \$b }}\n{% endif %}");
        $lines = array_map(static fn(Token $t): array => [$t->type->name, $t->line], $tokens);

        self::assertSame(
            [
                ['Text', 1],
                ['BlockStart', 2],
                ['Name', 2],
                ['Variable', 2],
                ['BlockEnd', 2],
                ['Text', 3],
                ['OutputStart', 3],
                ['Variable', 4],
                ['OutputEnd', 4],
                ['Text', 4],
                ['BlockStart', 5],
                ['Name', 5],
                ['BlockEnd', 5],
                ['End', 5],
            ],
            $lines,
        );
    }

    /**
     * 構文エラーになるテンプレート。
     *
     * @return iterable<string, array{string, int, string}> テンプレート、エラーの行番号、メッセージに含まれる文字列
     */
    public static function errorProvider(): iterable
    {
        yield 'unclosed output' => ["SELECT\n{{ \$a", 2, 'Unclosed tag'];
        yield 'unclosed block' => ['{% if $a', 1, 'Unclosed tag'];
        yield 'unclosed comment' => ["a\n\n{# x", 3, 'Unclosed comment'];
        yield 'unclosed verbatim' => ["a\n{% verbatim %}{{", 2, 'Unclosed verbatim'];
        yield 'unclosed string' => ["{{ 'a\n }}", 1, 'Unclosed string'];
        yield 'double quote' => ['{{ "a" }}', 1, 'Double-quoted'];
        yield 'leading zero' => ['{% case 007 %}', 1, 'Invalid integer'];
        yield 'hex' => ['{% case 0x1F %}', 1, 'Invalid integer'];
        yield 'float' => ['{% case 1.5 %}', 1, 'Unexpected character'];
        yield 'unknown operator' => ['{% if $a == null %}', 1, 'Unexpected character'];
        yield 'not fully qualified' => ['{{ cast($a, App\Foo::class) }}', 1, 'fully qualified'];
        yield 'variable without dollar' => ['{{ taro }}{{ @x }}', 1, 'Unexpected character'];
        yield 'mismatched closing' => ['{{ $a %}', 1, 'Unexpected character'];
        yield 'stray output closing' => ["SELECT\n  WHERE id = { \$id }}", 2, 'Unexpected "}}"'];
        yield 'stray block closing' => ["SELECT 1\n%}", 2, 'Unexpected "%}"'];
        yield 'stray comment closing' => ['SELECT 1 #}', 1, 'Unexpected "#}"'];
        yield 'stray closing after tag' => ['{{ $a }} }}', 1, 'Unexpected "}}"'];
        yield 'unclosed sql type' => ['{{ ...$ids<bigint }}', 1, 'Expected ">" to close the SQL type, but found "}"'];
        yield 'newline in sql type' => ["{{ ...\$ids<big\nint", 1, 'Expected ">" to close the SQL type, but found "\\n"'];
        yield 'invalid character in sql type' => ['{{ ...$ids<text;drop> }}', 1, 'but found ";"'];
        yield 'quote in sql type' => ["{{ ...\$ids<'x'> }}", 1, "but found \"'\""];
        yield 'empty sql type' => ['{{ ...$ids< > }}', 1, 'must not be empty'];
        yield 'sql type until end of template' => ['{{ ...$ids<bigint', 1, 'but found end of template'];
        yield 'nested json without verbatim' => ["SELECT '{\"a\":{\"b\":1}}'", 1, 'Unexpected "}}"'];
    }

    /**
     * 構文の誤りは SqlTemplateSyntaxException になり、行番号とメッセージを持つ。
     * 例外は ExplicitSqlException を実装している。
     *
     * @param string $template テンプレート
     * @param int $line エラーの行番号
     * @param string $message メッセージに含まれる文字列
     */
    #[DataProvider('errorProvider')]
    public function testSyntaxErrors(string $template, int $line, string $message): void
    {
        try {
            new Lexer()->tokenize($template);
            self::fail('SqlTemplateSyntaxException was not thrown.');
        } catch (\ExplicitSql\Exceptions\SqlTemplateSyntaxException $e) {
            self::assertSame($line, $e->templateLine);
            self::assertStringContainsString($message, $e->getMessage());
            self::assertInstanceOf(\ExplicitSql\Exceptions\ExplicitSqlException::class, $e);
        }
    }

    /**
     * トークンを [種類, 値] の配列にして比べやすくする(End は除く)。
     *
     * @param string $template 字句解析するテンプレート
     *
     * @return list<array{string, string}> トークンごとの [種類の名前, 値]
     */
    private static function lex(string $template): array
    {
        $tokens = new Lexer()->tokenize($template);
        $last = array_pop($tokens);
        self::assertInstanceOf(Token::class, $last);
        self::assertSame(TokenType::End, $last->type);

        return array_map(static fn(Token $t): array => [$t->type->name, $t->value], $tokens);
    }

    /**
     * SQL の部分だけをつなげる(行の除去の確認用)。
     *
     * @param string $template 字句解析するテンプレート
     *
     * @return string Text のトークンの値をつなげた文字列
     */
    private static function text(string $template): string
    {
        $text = '';
        foreach (new Lexer()->tokenize($template) as $token) {
            if ($token->type !== TokenType::Text) {
                continue;
            }

            $text .= $token->value;
        }

        return $text;
    }
}
