<?php

declare(strict_types=1);

namespace ExplicitSql\Tests\Internal\Template;

use ExplicitSql\Internal\Template\Node;
use PHPUnit\Framework\Attributes\DataProvider;

final class ParserTest extends \PHPUnit\Framework\TestCase
{
    /**
     * SQL だけのテンプレートは、TEXT のノード1つになる。
     */
    public function testText(): void
    {
        self::assertSame([['type' => Node::TEXT, 'line' => 1, 'text' => 'SELECT 1']], self::parse('SELECT 1'));
    }

    /**
     * 空のテンプレートは、空のリストになる。
     */
    public function testEmpty(): void
    {
        self::assertSame([], self::parse(''));
    }

    /**
     * `{{ $v }}` は、オプションのない OUTPUT になる。
     */
    public function testOutput(): void
    {
        self::assertSame(
            [
                ['type' => Node::TEXT, 'line' => 1, 'text' => 'WHERE id = '],
                ['type' => Node::OUTPUT, 'line' => 1, 'value' => self::value('id'), 'option' => null, 'argument' => null],
            ],
            self::parse('WHERE id = {{ $id }}'),
        );
    }

    /**
     * プロパティと配列の要素の参照は、つなげて書ける。整数のキーは int になる。
     */
    public function testValuePath(): void
    {
        self::assertSame(
            [self::outputNode(self::value(
                'row',
                [Node::ACCESS_INDEX, 'user'],
                [Node::ACCESS_PROPERTY, 'tags'],
                [Node::ACCESS_INDEX, 0],
            ))],
            self::parse("{{ \$row['user']->tags[0] }}"),
        );
    }

    /**
     * `{{ ...$ids }}` は SPREAD になる。
     */
    public function testSpread(): void
    {
        self::assertSame([['type' => Node::SPREAD, 'line' => 1, 'value' => self::value('ids'), 'sqlType' => null]], self::parse('{{ ...$ids }}'));
    }

    /**
     * `{{ ...$ids<型> }}` は、型を sqlType に持つ。値の参照の後に書ける。
     */
    public function testSpreadWithSqlType(): void
    {
        self::assertSame(
            [
                ['type' => Node::SPREAD, 'line' => 1, 'value' => self::value('ids'), 'sqlType' => 'bigint'],
                ['type' => Node::TEXT, 'line' => 1, 'text' => ' '],
                ['type' => Node::SPREAD, 'line' => 1, 'value' => self::value('f', [Node::ACCESS_PROPERTY, 'ids']), 'sqlType' => 'numeric(10,2)'],
            ],
            self::parse('{{ ...$ids<bigint> }} {{ ...$f->ids <numeric(10,2)> }}'),
        );
    }

    /**
     * 値を1つだけ受け取るオプションは、OUTPUT の option になる。
     *
     * @return iterable<string, array{string, int}> オプションの名前と、Node の定数
     */
    public static function singleValueOptionProvider(): iterable
    {
        yield 'contains' => ['contains', Node::OPTION_CONTAINS];
        yield 'startsWith' => ['startsWith', Node::OPTION_STARTS_WITH];
        yield 'endsWith' => ['endsWith', Node::OPTION_ENDS_WITH];
        yield 'json' => ['json', Node::OPTION_JSON];
    }

    /**
     * 値を1つだけ受け取るオプションを解析できる。
     *
     * @param string $name オプションの名前
     * @param int $option 期待する Node の定数
     */
    #[DataProvider('singleValueOptionProvider')]
    public function testSingleValueOption(string $name, int $option): void
    {
        self::assertSame(
            [['type' => Node::OUTPUT, 'line' => 1, 'value' => self::value('v', [Node::ACCESS_PROPERTY, 'name']), 'option' => $option, 'argument' => null]],
            self::parse("{{ {$name}(\$v->name) }}"),
        );
    }

    /**
     * format() は、書式を argument に持つ。
     */
    public function testFormat(): void
    {
        self::assertSame(
            [['type' => Node::OUTPUT, 'line' => 1, 'value' => self::value('d'), 'option' => Node::OPTION_FORMAT, 'argument' => 'Y-m-d']],
            self::parse("{{ format(\$d, 'Y-m-d') }}"),
        );
    }

    /**
     * cast() は、先頭の `\` を除いたクラス名を argument に持つ。
     */
    public function testCast(): void
    {
        self::assertSame(
            [['type' => Node::OUTPUT, 'line' => 1, 'value' => self::value('price'), 'option' => Node::OPTION_CAST, 'argument' => 'App\Casts\MoneyCaster']],
            self::parse('{{ cast($price, \App\Casts\MoneyCaster::class) }}'),
        );
    }

    /**
     * identifier() は IDENTIFIER になり、変数名を持つ。
     */
    public function testIdentifier(): void
    {
        self::assertSame([['type' => Node::IDENTIFIER, 'line' => 1, 'name' => 'alias']], self::parse('{{ identifier($alias) }}'));
    }

    /**
     * rows() は ROWS になり、項目名を書いた順に持つ。
     */
    public function testRows(): void
    {
        self::assertSame(
            [['type' => Node::ROWS, 'line' => 1, 'value' => self::value('users'), 'fields' => ['id', 'name', 'createdAt']]],
            self::parse("{{ rows(\$users, 'id', 'name', 'createdAt') }}"),
        );
    }

    /**
     * if は IF になる。else がなければ else は null である。行番号は `{%` の行になる。
     */
    public function testIf(): void
    {
        self::assertSame(
            [
                ['type' => Node::TEXT, 'line' => 1, 'text' => "WHERE 1 = 1\n"],
                [
                    'type' => Node::IF,
                    'line' => 2,
                    'condition' => ['type' => Node::COND_IS_NULL, 'value' => self::value('name'), 'negated' => true],
                    'then' => [
                        ['type' => Node::TEXT, 'line' => 3, 'text' => '  AND name = '],
                        self::outputNode(self::value('name'), 3),
                        ['type' => Node::TEXT, 'line' => 3, 'text' => "\n"],
                    ],
                    'else' => null,
                ],
            ],
            self::parse("WHERE 1 = 1\n{% if \$name !== null %}\n  AND name = {{ \$name }}\n{% endif %}\n"),
        );
    }

    /**
     * else を書くと、else 側のノードのリストを持つ。if は入れ子にできる。
     */
    public function testIfElseNested(): void
    {
        self::assertSame(
            [[
                'type' => Node::IF,
                'line' => 1,
                'condition' => ['type' => Node::COND_BOOL, 'value' => self::value('a')],
                'then' => [[
                    'type' => Node::IF,
                    'line' => 1,
                    'condition' => ['type' => Node::COND_IS_NULL, 'value' => self::value('b'), 'negated' => false],
                    'then' => [['type' => Node::TEXT, 'line' => 1, 'text' => 'x']],
                    'else' => null,
                ]],
                'else' => [['type' => Node::TEXT, 'line' => 1, 'text' => 'y']],
            ]],
            self::parse('{% if $a %}{% if $b === null %}x{% endif %}{% else %}y{% endif %}'),
        );
    }

    /**
     * 条件式の形を解析できる。
     *
     * @return iterable<string, array{string, array<string, mixed>}> 条件式と、期待する条件
     */
    public static function conditionProvider(): iterable
    {
        $a = ['type' => Node::COND_BOOL, 'value' => self::value('a')];
        $b = ['type' => Node::COND_BOOL, 'value' => self::value('b')];
        $c = ['type' => Node::COND_BOOL, 'value' => self::value('c')];

        yield 'bool' => ['$a', $a];
        yield 'bool with path' => ['$f->active', ['type' => Node::COND_BOOL, 'value' => self::value('f', [Node::ACCESS_PROPERTY, 'active'])]];
        yield 'not' => ['!$a', ['type' => Node::COND_NOT, 'operand' => $a]];
        yield 'double not' => ['!!$a', ['type' => Node::COND_NOT, 'operand' => ['type' => Node::COND_NOT, 'operand' => $a]]];
        yield 'not null check in parentheses' => [
            '!($a === null)',
            ['type' => Node::COND_NOT, 'operand' => ['type' => Node::COND_IS_NULL, 'value' => self::value('a'), 'negated' => false]],
        ];
        yield 'and chain is flat' => ['$a && $b && $c', ['type' => Node::COND_AND, 'operands' => [$a, $b, $c]]];
        yield 'or chain is flat' => ['$a || $b || $c', ['type' => Node::COND_OR, 'operands' => [$a, $b, $c]]];
        yield 'parentheses' => [
            '($a || $b) && !$c',
            [
                'type' => Node::COND_AND,
                'operands' => [
                    ['type' => Node::COND_OR, 'operands' => [$a, $b]],
                    ['type' => Node::COND_NOT, 'operand' => $c],
                ],
            ],
        ];
    }

    /**
     * 条件式を、期待する条件の構造に解析できる。
     *
     * @param string $source 条件式
     * @param array<string, mixed> $expected 期待する条件
     */
    #[DataProvider('conditionProvider')]
    public function testCondition(string $source, array $expected): void
    {
        $nodes = self::parse("{% if {$source} %}{% endif %}");

        self::assertSame($expected, $nodes[0]['condition'] ?? null);
    }

    /**
     * match は MATCH になる。case には複数の値を書け、default の位置は問わない。最初の分岐の前の空白は捨てる。
     */
    public function testMatch(): void
    {
        $template = "{% match \$sort %}\n  {% default %}id\n  {% case 'name', 'title' %}name\n  {% case 'created' %}created_at\n{% endmatch %}";

        self::assertSame(
            [[
                'type' => Node::MATCH,
                'line' => 1,
                'subject' => self::value('sort'),
                'arms' => [
                    ['values' => ['name', 'title'], 'body' => [['type' => Node::TEXT, 'line' => 3, 'text' => "name\n  "]]],
                    ['values' => ['created'], 'body' => [['type' => Node::TEXT, 'line' => 4, 'text' => "created_at\n"]]],
                ],
                'default' => [['type' => Node::TEXT, 'line' => 2, 'text' => "id\n  "]],
            ]],
            self::parse($template),
        );
    }

    /**
     * 整数の case の値は int になる。
     */
    public function testMatchIntegerLabels(): void
    {
        self::assertSame(
            [[
                'type' => Node::MATCH,
                'line' => 1,
                'subject' => self::value('v'),
                'arms' => [
                    ['values' => [1, -2], 'body' => [['type' => Node::TEXT, 'line' => 1, 'text' => 'a']]],
                    ['values' => [0], 'body' => [['type' => Node::TEXT, 'line' => 1, 'text' => 'b']]],
                ],
                'default' => null,
            ]],
            self::parse('{% match $v %}{% case 1, -2 %}a{% case 0 %}b{% endmatch %}'),
        );
    }

    /**
     * default だけの match は、エラーにならない。
     */
    public function testMatchWithOnlyDefault(): void
    {
        self::assertSame(
            [[
                'type' => Node::MATCH,
                'line' => 1,
                'subject' => self::value('v'),
                'arms' => [],
                'default' => [['type' => Node::TEXT, 'line' => 1, 'text' => 'x']],
            ]],
            self::parse('{% match $v %}{% default %}x{% endmatch %}'),
        );
    }

    /**
     * 引数のない include と、文字列リテラルと値の引数を持つ include を解析できる。
     */
    public function testInclude(): void
    {
        self::assertSame(
            [
                ['type' => Node::INCLUDE, 'line' => 1, 'name' => 'ACTIVE', 'arguments' => []],
                [
                    'type' => Node::INCLUDE,
                    'line' => 1,
                    'name' => 'VISIBLE',
                    'arguments' => [
                        'alias' => ['kind' => Node::ARGUMENT_LITERAL, 'literal' => 'u'],
                        'since' => ['kind' => Node::ARGUMENT_VALUE, 'value' => self::value('f', [Node::ACCESS_PROPERTY, 'since'])],
                    ],
                ],
            ],
            self::parse("{% include ACTIVE %}{% include VISIBLE(alias: 'u', since: \$f->since) %}"),
        );
    }

    /**
     * 構文エラーになるテンプレート。
     *
     * @return iterable<string, array{string, int, string}> テンプレート、エラーの行番号、メッセージに含まれる文字列
     */
    public static function errorProvider(): iterable
    {
        // 構文の細部(requirements.md 3.4)
        yield 'variable index' => ['{{ $row[$k] }}', 1, 'string or integer literal inside "[...]"'];
        yield 'not before null check' => ['{% if !$x === null %}{% endif %}', 1, '"!" cannot be applied'];
        yield 'null on the left' => ['{% if null === $x %}{% endif %}', 1, 'null on the right side'];
        yield 'text before first case' => ["{% match \$v %}\nx\n{% case 1 %}{% endmatch %}", 2, 'Only whitespace'];
        yield 'output before first case' => ['{% match $v %}{{ $x }}{% case 1 %}{% endmatch %}', 1, 'Only whitespace'];
        yield 'duplicate case' => ["{% match \$v %}{% case 'a' %}{% case 'b', 'a' %}{% endmatch %}", 1, "Duplicate value 'a'"];
        yield 'duplicate integer case' => ['{% match $v %}{% case 1 %}{% case 2, 1 %}{% endmatch %}', 1, 'Duplicate value 1'];
        yield 'mixed case labels in one case' => ["{% match \$v %}{% case 'name', 1 %}{% endmatch %}", 1, 'Cannot mix string and integer values'];
        yield 'mixed case labels across cases' => ["{% match \$v %}\n{% case 1 %}a\n{% case '1' %}b\n{% endmatch %}", 3, 'Cannot mix string and integer values'];
        yield 'match without arms' => ["{% match \$v %}\n{% endmatch %}", 1, 'must have at least one {% case %} or {% default %}'];
        yield 'trailing comma in case' => ["{% match \$v %}{% case 'a', %}{% endmatch %}", 1, 'a string or integer literal in {% case %}'];
        yield 'trailing comma in rows' => ["{{ rows(\$u, 'id',) }}", 1, 'a field name'];
        yield 'trailing comma in include' => ["{% include X(a: 'u',) %}", 1, 'an argument name'];
        yield 'two defaults' => ["{% match \$v %}{% default %}\n{% default %}{% endmatch %}", 2, 'Only one {% default %}'];
        yield 'include with empty parentheses' => ['{% include X() %}', 1, 'without parentheses'];
        yield 'duplicate include argument' => ["{% include X(a: 'u', a: 'v') %}", 1, 'Duplicate argument "a"'];
        yield 'identifier with path' => ['{{ identifier($o->alias) }}', 1, 'without property or element access'];
        yield 'duplicate rows field' => ["{{ rows(\$u, 'id', 'id') }}", 1, 'Duplicate field "id"'];
        yield 'uppercase keyword' => ['{% IF $a %}{% endif %}', 1, 'Unknown tag {% IF %}'];
        yield 'uppercase function' => ['{{ Contains($a) }}', 1, 'Unknown function "Contains"'];

        // 条件式
        yield 'mixed and or' => ['{% if $a && $b || $c %}{% endif %}', 1, 'Mixing "&&" and "||"'];
        yield 'comparison with non-null' => ["{% if \$a === 'x' %}{% endif %}", 1, 'Only comparison with null'];
        yield 'literal as condition' => ['{% if 1 %}{% endif %}', 1, 'Expected a variable, "!" or "("'];
        yield 'unclosed parenthesis' => ['{% if ($a %}{% endif %}', 1, 'Expected ")"'];

        // タグの対応
        yield 'unclosed if' => ["{% if \$a %}\nx\n", 3, 'Unclosed {% if %} opened on line 1. Expected {% else %} or {% endif %}'];
        yield 'unclosed match' => ['{% match $v %}{% case 1 %}', 1, 'Unclosed {% match %}'];
        yield 'else without if' => ['{% else %}', 1, 'without a matching opening tag'];
        yield 'endif without if' => ["a\n{% endif %}", 2, 'without a matching opening tag'];
        yield 'mismatched end' => ['{% if $a %}{% endmatch %}', 1, 'Unexpected {% endmatch %}. Expected {% else %} or {% endif %}'];
        yield 'two elses' => ['{% if $a %}{% else %}{% else %}{% endif %}', 1, 'Unexpected {% else %}. Expected {% endif %}'];
        yield 'case outside match' => ['{% case 1 %}', 1, 'without a matching opening tag'];
        yield 'unknown tag' => ['{% for $x %}', 1, 'Unknown tag {% for %}'];
        yield 'empty tag' => ['{% %}', 1, 'Expected a keyword after "{%"'];
        yield 'extra tokens after endif' => ['{% if $a %}{% endif $a %}', 1, 'Expected "%}"'];
        yield 'stray endverbatim' => ['{% endverbatim %}', 1, 'Unknown tag {% endverbatim %}'];

        // 値の埋め込み
        yield 'empty output' => ['{{ }}', 1, 'Expected a variable, "..." or a function name'];
        yield 'literal output' => ["{{ 'a' }}", 1, 'Expected a variable'];
        yield 'two values' => ['{{ $a $b }}', 1, 'Expected "}}"'];
        yield 'unknown function' => ['{{ upper($a) }}', 1, 'Unknown function "upper"'];
        yield 'nested options' => ['{{ contains(json($a)) }}', 1, 'Functions cannot be nested'];
        yield 'format without format string' => ['{{ format($a) }}', 1, 'Expected "," and the next argument of format()'];
        yield 'cast without ::class' => ['{{ cast($a, \Foo) }}', 1, 'Expected "::class"'];
        yield 'cast with string' => ["{{ cast(\$a, 'Foo') }}", 1, 'fully qualified class name'];
        yield 'rows without fields' => ['{{ rows($u) }}', 1, 'Expected "," and the next argument of rows()'];
        yield 'spread with option' => ['{{ ...contains($a) }}', 1, 'Expected a variable'];
        yield 'sql type on output' => ['{{ $a<int> }}', 1, 'Expected "}}", but found "<int>"'];
        yield 'sql type before value' => ['{{ ...<int>$a }}', 1, 'Expected a variable, but found "<int>"'];
        yield 'two sql types' => ['{{ ...$a<int><text> }}', 1, 'Expected "}}", but found "<text>"'];
        yield 'property name missing' => ['{{ $a-> }}', 1, 'Expected a property name after "->"'];

        // include
        yield 'positional include argument' => ["{% include X('u') %}", 1, 'an argument name'];
        yield 'integer include argument' => ['{% include X(a: 1) %}', 1, 'a string literal or a variable as a fragment argument'];
        yield 'include without name' => ['{% include $x %}', 1, 'a fragment name'];

        // 行番号は、誤りのあるトークンの行になる
        yield 'line of the error token' => ["SELECT\n{% if \$a\n&& \$b\n|| \$c %}{% endif %}", 4, 'Mixing'];
    }

    /**
     * 構文の誤りは SqlTemplateSyntaxException になり、行番号とメッセージを持つ。
     *
     * @param string $template テンプレート
     * @param int $line エラーの行番号
     * @param string $message メッセージに含まれる文字列
     */
    #[DataProvider('errorProvider')]
    public function testSyntaxErrors(string $template, int $line, string $message): void
    {
        try {
            self::parse($template);
            self::fail('SqlTemplateSyntaxException was not thrown.');
        } catch (\ExplicitSql\Exceptions\SqlTemplateSyntaxException $e) {
            self::assertStringContainsString($message, $e->getMessage());
            self::assertSame($line, $e->templateLine);
        }
    }

    /**
     * テンプレートを字句解析と構文解析にかける。
     *
     * @param string $template テンプレート
     *
     * @return list<array<string, mixed>> 構文木
     */
    private static function parse(string $template): array
    {
        return new \ExplicitSql\Internal\Template\Parser()->parse(new \ExplicitSql\Internal\Template\Lexer()->tokenize($template));
    }

    /**
     * 値の構造を作る。
     *
     * @param string $name 変数名
     * @param array{int, string|int} ...$path たどる経路([Node::ACCESS_*, 名前またはキー] のリスト)
     *
     * @return array{name: string, path: list<array{access: int, key: string|int}>} 値
     */
    private static function value(string $name, array ...$path): array
    {
        return ['name' => $name, 'path' => array_values(array_map(static fn(array $p): array => ['access' => $p[0], 'key' => $p[1]], $path))];
    }

    /**
     * オプションのない OUTPUT のノードを作る。
     *
     * @param array{name: string, path: list<array{access: int, key: string|int}>} $value 値
     * @param int $line 行番号
     *
     * @return array<string, mixed> ノード
     */
    private static function outputNode(array $value, int $line = 1): array
    {
        return ['type' => Node::OUTPUT, 'line' => $line, 'value' => $value, 'option' => null, 'argument' => null];
    }
}
