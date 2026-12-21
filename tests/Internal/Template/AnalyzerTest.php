<?php

declare(strict_types=1);

namespace ExplicitSql\Tests\Internal\Template;

use ExplicitSql\Internal\Template\Node;
use PHPUnit\Framework\Attributes\DataProvider;

final class AnalyzerTest extends \PHPUnit\Framework\TestCase
{
    /**
     * 解析結果は、構文木をそのまま持つ。変数のないテンプレートの集計は空になる。
     */
    public function testTreeAndEmptyAggregates(): void
    {
        $result = self::analyze('SELECT 1');

        self::assertSame([['type' => Node::TEXT, 'line' => 1, 'text' => 'SELECT 1']], $result['tree']);
        self::assertSame([], $result['variables']);
        self::assertSame([], $result['identifiers']);
        self::assertSame([], $result['includes']);
        self::assertSame(['typed' => [], 'untyped' => []], $result['spreads']);
        self::assertSame([], $result['casts']);
    }

    /**
     * 値を参照するすべての位置で、根の変数を記録する。名前は初出の順に並び、行番号は最初に参照した行になる。
     */
    public function testVariables(): void
    {
        $template = <<<'SQL'
            {{ $a }}
            {{ ...$b }}{{ rows($c, 'id') }}
            {{ contains($d->name) }}
            {% if $e && !($f === null) %}{% endif %}
            {% match $g['k'] %}{% case 1 %}{{ $h }}{% default %}{{ $i }}{% endmatch %}
            {% include X(v: $j->k, l: 'u') %}
            {{ $a }}
            SQL;

        self::assertSame(
            ['a' => 1, 'b' => 2, 'c' => 2, 'd' => 3, 'e' => 4, 'f' => 4, 'g' => 5, 'h' => 5, 'i' => 5, 'j' => 6],
            self::analyze($template)['variables'],
        );
    }

    /**
     * 実行されない分岐(else の側や、入れ子の if の中)の変数も記録する。
     */
    public function testVariablesInAllBranches(): void
    {
        $result = self::analyze('{% if $a %}{% if $b %}{{ $c }}{% endif %}{% else %}{{ $d }}{% endif %}');

        self::assertSame(['a', 'b', 'c', 'd'], array_keys($result['variables']));
    }

    /**
     * identifier() の変数は、variables と identifiers の両方に記録する。
     */
    public function testIdentifiers(): void
    {
        $result = self::analyze("{{ identifier(\$alias) }}.deleted_at IS NULL\nAND {{ identifier(\$alias) }}.created_at >= {{ \$since }}");

        self::assertSame(['alias' => 1, 'since' => 2], $result['variables']);
        self::assertSame(['alias' => 1], $result['identifiers']);
    }

    /**
     * include は部品名をキーにし、埋め込んだ回ごとに行と引数を出現順に持つ。
     */
    public function testIncludes(): void
    {
        $template = "{% include VISIBLE(alias: 'u') %}\n{% include ACTIVE %}\n{% include VISIBLE(alias: 'o', since: \$s) %}";

        self::assertSame(
            [
                'VISIBLE' => [
                    ['line' => 1, 'arguments' => ['alias' => ['kind' => Node::ARGUMENT_LITERAL, 'literal' => 'u']]],
                    [
                        'line' => 3,
                        'arguments' => [
                            'alias' => ['kind' => Node::ARGUMENT_LITERAL, 'literal' => 'o'],
                            'since' => ['kind' => Node::ARGUMENT_VALUE, 'value' => ['name' => 's', 'path' => []]],
                        ],
                    ],
                ],
                'ACTIVE' => [
                    ['line' => 2, 'arguments' => []],
                ],
            ],
            self::analyze($template)['includes'],
        );
    }

    /**
     * 配列の展開の行を、型の指定の有無で分けて出現順に記録する。実行されない分岐の中も含む。
     */
    public function testSpreads(): void
    {
        $template = "{{ ...\$a<bigint> }}\n{% if \$x %}{{ ...\$b }}{% else %}{{ ...\$c<uuid> }}{% endif %}\n{{ ...\$a }}";

        self::assertSame(['typed' => [1, 2], 'untyped' => [2, 3]], self::analyze($template)['spreads']);
    }

    /**
     * cast() のクラスを、先頭の `\` を除いた名前で、最初に使った行とともに記録する。実行されない分岐の中も含む。
     */
    public function testCasts(): void
    {
        $template = "{{ cast(\$a, \\App\\A::class) }}\n{% if \$x %}{{ cast(\$b, \\App\\B::class) }}{% endif %}\n{{ cast(\$c, \\App\\A::class) }}{{ \$d }}";

        self::assertSame(['App\A' => 1, 'App\B' => 2], self::analyze($template)['casts']);
    }

    /**
     * identifier() の変数を、それ以外の使い方にも使った場合。
     *
     * @return iterable<string, array{string, int}> テンプレートと、エラーの行番号(値として使った行)
     */
    public static function identifierConflictProvider(): iterable
    {
        yield 'output' => ["{{ identifier(\$a) }}\n{{ \$a }}", 2];
        yield 'output before identifier' => ["{{ \$a }}\n{{ identifier(\$a) }}", 1];
        yield 'condition' => ["{% if \$a !== null %}\n{{ identifier(\$a) }}\n{% endif %}", 1];
        yield 'include argument' => ["{{ identifier(\$a) }}\n\n{% include X(b: \$a) %}", 3];
        yield 'option' => ["{{ identifier(\$a) }}{{ contains(\$a) }}", 1];
        yield 'match subject' => ["{{ identifier(\$a) }}\n{% match \$a %}{% default %}{% endmatch %}", 2];
    }

    /**
     * identifier() の変数を、それ以外の使い方にも使うと SqlTemplateSyntaxException になる。
     *
     * @param string $template テンプレート
     * @param int $line エラーの行番号
     */
    #[DataProvider('identifierConflictProvider')]
    public function testIdentifierConflict(string $template, int $line): void
    {
        try {
            self::analyze($template);
            self::fail('SqlTemplateSyntaxException was not thrown.');
        } catch (\ExplicitSql\Exceptions\SqlTemplateSyntaxException $e) {
            self::assertStringContainsString('$a is used in identifier()', $e->getMessage());
            self::assertSame($line, $e->templateLine);
        }
    }

    /**
     * テンプレートを字句解析、構文解析、集計にかける。
     *
     * @param string $template テンプレート
     *
     * @return array{tree: list<array<string, mixed>>, variables: array<string, int>, identifiers: array<string, int>, includes: array<string, list<array<string, mixed>>>, spreads: array{typed: list<int>, untyped: list<int>}, casts: array<string, int>} 解析結果
     */
    private static function analyze(string $template): array
    {
        $tree = new \ExplicitSql\Internal\Template\Parser()->parse(new \ExplicitSql\Internal\Template\Lexer()->tokenize($template));

        return new \ExplicitSql\Internal\Template\Analyzer()->analyze($tree);
    }
}
