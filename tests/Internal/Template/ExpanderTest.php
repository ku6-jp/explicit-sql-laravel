<?php

declare(strict_types=1);

namespace ExplicitSql\Tests\Internal\Template;

use ExplicitSql\Internal\Template\Node;
use ExplicitSql\Tests\Internal\Template\Fixtures\ExpanderSort;
use ExplicitSql\Tests\Internal\Template\Fixtures\ExpanderUser;
use ExplicitSql\Tests\Internal\Template\Fixtures\FragmentDao;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * @phpstan-import-type Resolution from Node
 */
final class ExpanderTest extends \PHPUnit\Framework\TestCase
{
    /**
     * SQL の部分はそのまま出力し、値の埋め込みは `?` にして値を集める。
     */
    public function testOutput(): void
    {
        self::assertSame(
            ["SELECT * FROM users WHERE id = ?\n AND name = ?", [[1, null, null, null, 1], ['taro', null, null, null, 2]]],
            self::expand("SELECT * FROM users WHERE id = {{ \$id }}\n AND name = {{ \$name }}", ['id' => 1, 'name' => 'taro']),
        );
    }

    /**
     * null はそのまま値として集める(NULL をバインドする)。
     */
    public function testOutputNull(): void
    {
        self::assertSame(['x = ?', [[null, null, null, null, 1]]], self::expand('x = {{ $v }}', ['v' => null]));
    }

    /**
     * LIKE のオプションは ESCAPE 句付きのプレースホルダにし、オプションの種類を値に持たせる。値のエスケープはしない。
     */
    public function testLikeOptions(): void
    {
        self::assertSame(
            [
                "a LIKE ? ESCAPE '!' OR b LIKE ? ESCAPE '!' OR c LIKE ? ESCAPE '!'",
                [
                    ['50%', Node::OPTION_CONTAINS, null, null, 1],
                    ['x_', Node::OPTION_STARTS_WITH, null, null, 1],
                    ['y', Node::OPTION_ENDS_WITH, null, null, 1],
                ],
            ],
            self::expand('a LIKE {{ contains($a) }} OR b LIKE {{ startsWith($b) }} OR c LIKE {{ endsWith($c) }}', ['a' => '50%', 'b' => 'x_', 'c' => 'y']),
        );
    }

    /**
     * format、cast、json のオプションは、オプションの種類と引数を値に持たせる。json には配列を渡せる。
     */
    public function testConversionOptions(): void
    {
        self::assertSame(
            [
                '?, ?, ?',
                [
                    ['d', Node::OPTION_FORMAT, 'Y-m-d', null, 1],
                    [100, Node::OPTION_CAST, \ExplicitSql\Tests\Internal\Types\Fixtures\UpperCaster::class, null, 1],
                    [['k' => 1], Node::OPTION_JSON, null, null, 1],
                ],
            ],
            self::expand("{{ format(\$d, 'Y-m-d') }}, {{ cast(\$m, \\ExplicitSql\\Tests\\Internal\\Types\\Fixtures\\UpperCaster::class) }}, {{ json(\$j) }}", ['d' => 'd', 'm' => 100, 'j' => ['k' => 1]]),
        );
    }

    /**
     * プロパティから読んだ値は、取り出したプロパティ(クラス名とプロパティ名)を持つ。要素から読んだ値は持たない。
     */
    public function testPropertyAndElementAccess(): void
    {
        $user = new ExpanderUser('taro', new ExpanderUser('hanako'));

        self::assertSame(
            [
                '?, ?, ?, ?',
                [
                    ['taro', null, null, [ExpanderUser::class, 'name'], 1],
                    ['hanako', null, null, [ExpanderUser::class, 'name'], 1],
                    ['x', null, null, null, 1],
                    ['taro', null, null, null, 1],
                ],
            ],
            self::expand(
                "{{ \$u->name }}, {{ \$u->manager->name }}, {{ \$row['a'][0] }}, {{ \$row['user']->name['first'] }}",
                [
                    'u' => $user,
                    'row' => [
                        'a' => ['x'],
                        'user' => new class {
                            /** 名前(配列のプロパティの要素の参照を確かめる) */
                            public array $name = ['first' => 'taro'];
                        },
                    ],
                ],
            ),
        );
    }

    /**
     * get フックの仮想プロパティと、enum の value を参照できる。
     */
    public function testVirtualPropertyAndEnumValue(): void
    {
        self::assertSame(
            ['?, ?', [[true, null, null, [ExpanderUser::class, 'hasName'], 1], ['name', null, null, [ExpanderSort::class, 'value'], 1]]],
            self::expand('{{ $u->hasName }}, {{ $s->value }}', ['u' => new ExpanderUser(), 's' => ExpanderSort::Name]),
        );
    }

    /**
     * 配列の展開は、要素ごとに `?` を並べる。キーは無視する。
     */
    public function testSpread(): void
    {
        self::assertSame(
            ['id IN (?, ?, ?)', [[1, null, null, null, 1], [2, null, null, null, 1], [3, null, null, null, 1]]],
            self::expand('id IN ({{ ...$ids }})', ['ids' => ['a' => 1, 'b' => 2, 9 => 3]]),
        );
    }

    /**
     * 空配列は、空集合を返すサブクエリにする。型の指定があれば CAST する。
     */
    public function testSpreadEmpty(): void
    {
        self::assertSame(['id IN (SELECT NULL WHERE 1 = 0)', []], self::expand('id IN ({{ ...$ids }})', ['ids' => []]));
        self::assertSame(['id IN (SELECT CAST(NULL AS numeric(10,2)) WHERE 1 = 0)', []], self::expand('id IN ({{ ...$ids<numeric(10,2)> }})', ['ids' => []]));
    }

    /**
     * 配列が空でなければ、型の指定は使わない。
     */
    public function testSpreadWithTypeIsNotCast(): void
    {
        self::assertSame(['id IN (?)', [[1, null, null, null, 1]]], self::expand('id IN ({{ ...$ids<bigint> }})', ['ids' => [1]]));
    }

    /**
     * 行の展開は、行ごとに項目の数だけ `?` を並べた組を作る。行がオブジェクトなら、値を取り出したプロパティを持つ。
     */
    public function testRows(): void
    {
        self::assertSame(
            [
                'VALUES (?, ?), (?, ?)',
                [
                    [1, null, null, null, 1],
                    ['a', null, null, null, 1],
                    ['taro', null, null, [ExpanderUser::class, 'name'], 1],
                    [true, null, null, [ExpanderUser::class, 'hasName'], 1],
                ],
            ],
            self::expand("VALUES {{ rows(\$rows, 'name', 'hasName') }}", ['rows' => [['name' => 1, 'hasName' => 'a', 'extra' => 'ignored'], new ExpanderUser()]]),
        );
    }

    /**
     * 行の中の項目の値が null なら、そのまま値として集める。
     */
    public function testRowsWithNullField(): void
    {
        self::assertSame(['(?)', [[null, null, null, null, 1]]], self::expand("{{ rows(\$rows, 'a') }}", ['rows' => [['a' => null]]]));
    }

    /**
     * if は、条件が真なら then、偽なら else を展開する。
     *
     * @return iterable<string, array{array<string, mixed>, string}> パラメータと、期待する SQL
     */
    public static function ifProvider(): iterable
    {
        yield 'true' => [['a' => true], 'A'];
        yield 'false' => [['a' => false], 'B'];
    }

    /**
     * if の分岐を展開する。実行されない分岐の値は集めない。
     *
     * @param array<string, mixed> $parameters パラメータ
     * @param string $expected 期待する SQL
     */
    #[DataProvider('ifProvider')]
    public function testIf(array $parameters, string $expected): void
    {
        self::assertSame($expected, self::expand('{% if $a %}A{% else %}B{% endif %}', $parameters)[0]);
    }

    /**
     * 条件の評価。
     *
     * @return iterable<string, array{string, array<string, mixed>, bool}> 条件、パラメータ、期待する結果
     */
    public static function conditionProvider(): iterable
    {
        yield 'is null' => ['$a === null', ['a' => null], true];
        yield 'is null with value' => ['$a === null', ['a' => 0], false];
        yield 'is not null' => ['$a !== null', ['a' => ''], true];
        yield 'not' => ['!$a', ['a' => false], true];
        yield 'not with parentheses' => ['!($a === null)', ['a' => 1], true];
        yield 'and' => ['$a && $b && $c', ['a' => true, 'b' => true, 'c' => false], false];
        yield 'and all true' => ['$a && $b', ['a' => true, 'b' => true], true];
        yield 'or' => ['$a || $b || $c', ['a' => false, 'b' => false, 'c' => true], true];
        yield 'or all false' => ['$a || $b', ['a' => false, 'b' => false], false];
        yield 'nested' => ['$a && ($b || $c)', ['a' => true, 'b' => false, 'c' => true], true];
        // 短絡評価: 左辺で null を除けば、右辺でプロパティを参照できる
        yield 'and short circuit' => ['$u !== null && $u->hasName', ['u' => null], false];
        yield 'or short circuit' => ['$u === null || $u->hasName', ['u' => null], true];
        yield 'and with property' => ['$u !== null && $u->hasName', ['u' => new ExpanderUser()], true];
    }

    /**
     * 条件を評価する。
     *
     * @param string $condition 条件
     * @param array<string, mixed> $parameters パラメータ
     * @param bool $expected 期待する結果
     */
    #[DataProvider('conditionProvider')]
    public function testCondition(string $condition, array $parameters, bool $expected): void
    {
        self::assertSame($expected ? 'T' : 'F', self::expand('{% if ' . $condition . ' %}T{% else %}F{% endif %}', $parameters)[0]);
    }

    /**
     * match の分岐の選択。
     *
     * @return iterable<string, array{string, mixed, string}> テンプレート、値、期待する SQL
     */
    public static function matchProvider(): iterable
    {
        $strings = "{% match \$v %}{% case 'name', 'title' %}N{% case 'created' %}C{% default %}D{% endmatch %}";
        $integers = '{% match $v %}{% case 1 %}one{% case 2, 3 %}many{% endmatch %}';

        yield 'string' => [$strings, 'title', 'N'];
        yield 'second arm' => [$strings, 'created', 'C'];
        yield 'default' => [$strings, 'other', 'D'];
        yield 'null goes to default' => [$strings, null, 'D'];
        yield 'integer' => [$integers, 3, 'many'];
        yield 'only default with int' => ['{% match $v %}{% default %}D{% endmatch %}', 1, 'D'];
        yield 'only default with string' => ['{% match $v %}{% default %}D{% endmatch %}', 'x', 'D'];
        yield 'enum value' => ["{% match \$v->value %}{% case 'name' %}N{% endmatch %}", ExpanderSort::Name, 'N'];
    }

    /**
     * match は、値に === で一致する分岐を展開する。
     *
     * @param string $template テンプレート
     * @param mixed $value match の値
     * @param string $expected 期待する SQL
     */
    #[DataProvider('matchProvider')]
    public function testMatch(string $template, mixed $value, string $expected): void
    {
        self::assertSame($expected, self::expand($template, ['v' => $value])[0]);
    }

    /**
     * 実行されない分岐の中で参照する変数も、パラメータになければエラーにする。
     */
    public function testMissingParameterInUnexecutedBranch(): void
    {
        self::assertParameterError("{% if \$a %}\n{{ \$b }}\n{% endif %}", ['a' => false], 2, 'Parameter "b" is referenced');
    }

    /**
     * 値が null であることと、キーがないことは区別する。
     */
    public function testNullParameterIsNotMissing(): void
    {
        self::assertSame(['?', [[null, null, null, null, 1]]], self::expand('{{ $a }}', ['a' => null]));
    }

    /**
     * 使われないパラメータはエラーにする。行番号は持たない。
     */
    public function testUnusedParameters(): void
    {
        self::assertParameterError('{{ $a }}', ['a' => 1, 'b' => 2, 'c' => 3], null, 'Parameter(s) "b", "c" were passed but are not used');
    }

    /**
     * 実行されない分岐でしか参照しないパラメータも、使われているとみなす。プロパティを参照しなくても、根の変数が使われていればよい。
     */
    public function testParameterUsedOnlyInUnexecutedBranch(): void
    {
        self::assertSame('', self::expand('{% if $a %}{{ $b->name }}{% endif %}', ['a' => false, 'b' => new ExpanderUser()])[0]);
    }

    /**
     * include は、部品を展開する。識別子の引数はリテラルをそのまま出力し、値の引数は部品の中でバインドする値になる。
     */
    public function testInclude(): void
    {
        self::assertSame(
            ["WHERE u.deleted_at IS NULL AND o.created_at >= ?\n AND x = ?", [['2026-01-01', null, null, null, 1], [5, null, null, null, 2]]],
            self::expand(
                "WHERE {% include VISIBLE(alias: 'u') %} AND {% include SINCE(alias: 'o', since: \$from) %}\n AND x = {{ \$x }}",
                ['from' => '2026-01-01', 'x' => 5],
                FragmentDao::class,
            ),
        );
    }

    /**
     * 部品の中の include も展開する。外側のパラメータは、部品の中からは見えない(部品の引数だけが変数になる)。
     */
    public function testNestedInclude(): void
    {
        self::assertSame(
            ['n.deleted_at IS NULL AND n.id = ? AND ?', [[1, null, null, null, 1], [2, null, null, null, 1]]],
            self::expand('{% include NESTED(id: $userId) %} AND {{ $id }}', ['userId' => 1, 'id' => 2], FragmentDao::class),
        );
    }

    /**
     * バインドする値には、値を埋め込んだ部品の名前を持たせる(Binding のエラーのメッセージに使う)。
     *
     * 部品の中の include から戻った後は、その部品の名前に戻る。部品の外では null になる。
     */
    public function testBoundValueFragment(): void
    {
        $expansion = new \ExplicitSql\Internal\Template\Expander()->expand(
            self::resolve("{% include NESTED(id: \$a) %} AND {% include SINCE(alias: 'o', since: \$b) %} AND {{ \$c }}", FragmentDao::class),
            ['a' => 1, 'b' => 2, 'c' => 3],
        );

        self::assertSame(
            [FragmentDao::class . '::NESTED', FragmentDao::class . '::SINCE', null],
            array_map(static fn(\ExplicitSql\Internal\Template\BoundValue $v): ?string => $v->fragment, $expansion->values),
        );
    }

    /**
     * 子クラスが上書きした部品は、子クラスで展開したときに使われる。部品の中の include も、結び付けたクラスから探す。
     */
    public function testOverriddenFragment(): void
    {
        self::assertSame(
            'n.deleted_at IS NULL AND n.suspended = false AND n.id = ?',
            self::expand('{% include NESTED(id: $id) %}', ['id' => 1], \ExplicitSql\Tests\Internal\Template\Fixtures\FragmentChildDao::class)[0],
        );
    }

    /**
     * 値の引数にプロパティを渡すと、部品の中で使った値も、そのプロパティの情報を持つ。
     */
    public function testIncludeKeepsProperty(): void
    {
        self::assertSame(
            ['settings = ?', [['taro', null, null, [ExpanderUser::class, 'name'], 1]]],
            self::expand('{% include SETTINGS(settings: $u->name) %}', ['u' => new ExpanderUser()], FragmentDao::class),
        );
    }

    /**
     * 部品の中で起きたパラメータの誤りは、部品の名前と、部品の中の行番号を持つ。入れ子では、最も内側の部品の名前になる。
     *
     * @return iterable<string, array{string}> テンプレート
     */
    public static function errorInFragmentProvider(): iterable
    {
        yield 'direct' => ['{% include FLAGGED(flag: $flag) %}'];
        yield 'nested' => ['{% include OUTER_FLAGGED(flag: $flag) %}'];
    }

    /**
     * 部品の中のパラメータの誤りを確かめる。
     *
     * @param string $template テンプレート
     */
    #[DataProvider('errorInFragmentProvider')]
    public function testParameterErrorInFragment(string $template): void
    {
        try {
            self::expand($template, ['flag' => 1], FragmentDao::class);
            self::fail('SqlTemplateParameterException was not thrown.');
        } catch (\ExplicitSql\Exceptions\SqlTemplateParameterException $e) {
            self::assertSame(FragmentDao::class . '::FLAGGED', $e->fragment);
            self::assertSame(3, $e->templateLine);
            self::assertStringContainsString('Template parameter error in fragment ' . FragmentDao::class . '::FLAGGED on line 3: $flag must be a bool', $e->getMessage());
        }
    }

    /**
     * パラメータの誤り。
     *
     * @return iterable<string, array{string, array<string, mixed>, int, string}> テンプレート、パラメータ、エラーの行番号、メッセージに含まれる文字列
     */
    public static function parameterErrorProvider(): iterable
    {
        $user = new ExpanderUser();

        // 参照
        yield 'missing parameter' => ["a\n{{ \$x }}", [], 2, 'Parameter "x" is referenced in the template but was not passed'];
        yield 'missing property' => ['{{ $u->nope }}', ['u' => $user], 1, '$u (' . ExpanderUser::class . ') has no property "nope"'];
        yield 'private property' => ['{{ $u->memo }}', ['u' => $user], 1, 'must be public and non-static'];
        yield 'static property' => ['{{ $u->count }}', ['u' => $user], 1, 'must be public and non-static'];
        yield 'property of null' => ['{{ $u->manager->name }}', ['u' => $user], 1, 'Cannot read property "name" of $u->manager, because it is null'];
        yield 'property of array' => ['{{ $a->name }}', ['a' => []], 1, 'Cannot read property "name" of $a, because it is array'];
        yield 'missing element' => ["{{ \$a['x'] }}", ['a' => ['y' => 1]], 1, "\$a has no element ['x']"];
        yield 'element of object' => ["{{ \$u['name'] }}", ['u' => $user], 1, 'Only arrays support "[...]"'];
        yield 'element of array access' => ['{{ $a[0] }}', ['a' => new \ArrayObject([1])], 1, 'because it is ArrayObject'];

        // 値の埋め込み
        yield 'array output' => ['{{ $a }}', ['a' => [1]], 1, '$a is an array. Use {{ ...$a }}'];
        yield 'like null' => ['{{ contains($a) }}', ['a' => null], 1, '$a is null. LIKE with null never matches'];
        yield 'like array' => ['{{ startsWith($a) }}', ['a' => ['x']], 1, '$a is an array'];

        // 配列の展開
        yield 'spread null' => ['{{ ...$ids }}', ['ids' => null], 1, '$ids is null'];
        yield 'spread not array' => ['{{ ...$ids }}', ['ids' => 1], 1, '$ids must be an array to expand, int given'];
        yield 'spread null element' => ['{{ ...$ids }}', ['ids' => [1, null]], 1, '$ids contains null at key 1'];

        // 行の展開
        yield 'rows null' => ["{{ rows(\$r, 'a') }}", ['r' => null], 1, '$r must be an array of rows, null given'];
        yield 'rows empty' => ["{{ rows(\$r, 'a') }}", ['r' => []], 1, '$r is empty'];
        yield 'rows null row' => ["{{ rows(\$r, 'a') }}", ['r' => [['a' => 1], null]], 1, 'Each row of $r must be an array or an object, null given at key 1'];
        yield 'rows missing element' => ["{{ rows(\$r, 'a', 'b') }}", ['r' => [['a' => 1]]], 1, 'The row at key 0 of $r has no element "b"'];
        yield 'rows missing property' => ["{{ rows(\$r, 'nope') }}", ['r' => [$user]], 1, 'has no property "nope"'];
        yield 'rows private property' => ["{{ rows(\$r, 'memo') }}", ['r' => [$user]], 1, 'must be public and non-static'];

        // 条件
        yield 'non-bool condition' => ["\n{% if \$a %}{% endif %}", ['a' => 1], 2, '$a must be a bool in {% if %}, int given'];
        yield 'string condition' => ['{% if !$a %}{% endif %}', ['a' => '0'], 1, 'must be a bool'];

        // match
        yield 'match float' => ['{% match $v %}{% default %}{% endmatch %}', ['v' => 1.0], 1, '$v must be an int, a string or null in {% match %}, float given'];
        yield 'match bool' => ['{% match $v %}{% default %}{% endmatch %}', ['v' => true], 1, 'bool given'];
        yield 'match enum' => ["{% match \$v %}{% case 'name' %}{% endmatch %}", ['v' => ExpanderSort::Name], 1, 'For an enum, write {% match $v->value %}'];
        yield 'match int against string labels' => ["{% match \$v %}{% case '1' %}{% default %}{% endmatch %}", ['v' => 1], 1, '$v is int, but the {% case %} labels are string'];
        yield 'match string against int labels' => ['{% match $v %}{% case 1 %}{% default %}{% endmatch %}', ['v' => '1'], 1, '$v is string, but the {% case %} labels are int'];
        yield 'match no arm' => ["{% match \$v %}{% case 'a' %}{% endmatch %}", ['v' => 'b'], 1, "No {% case %} matched \$v ('b'), and there is no {% default %}"];
        yield 'match null without default' => ["{% match \$v %}{% case 'a' %}{% endmatch %}", ['v' => null], 1, 'No {% case %} matched $v (NULL)'];
    }

    /**
     * パラメータの誤りは SqlTemplateParameterException になり、行番号とメッセージを持つ。
     *
     * @param string $template テンプレート
     * @param array<string, mixed> $parameters パラメータ
     * @param int $line エラーの行番号
     * @param string $message メッセージに含まれる文字列
     */
    #[DataProvider('parameterErrorProvider')]
    public function testParameterErrors(string $template, array $parameters, int $line, string $message): void
    {
        self::assertParameterError($template, $parameters, $line, $message);
    }

    /**
     * `__get()` には頼らない(存在しないプロパティは、`__get()` があってもエラーにする)。
     */
    public function testMagicGetIsNotUsed(): void
    {
        self::assertSame('magic', new ExpanderUser()->nope);
        self::assertParameterError('{{ $u->nope }}', ['u' => new ExpanderUser()], 1, 'has no property "nope"');
    }

    /**
     * 同じ Expander で続けて展開しても、前回の結果が残らない。
     */
    public function testExpanderCanBeReused(): void
    {
        $expander = new \ExplicitSql\Internal\Template\Expander();
        $resolution = self::resolve('{{ $a }}', null);

        $expander->expand($resolution, ['a' => 1]);
        $second = $expander->expand($resolution, ['a' => 2]);

        self::assertSame('?', $second->sql);
        self::assertCount(1, $second->values);
        self::assertSame(2, $second->values[0]->value);
    }

    /**
     * テンプレートを解析して展開し、比べやすい形にする。
     *
     * @param string $template テンプレート
     * @param array<array-key, mixed> $parameters パラメータ
     * @param ?class-string $class 部品を探すクラス
     *
     * @return array{string, list<array{mixed, ?int, ?string, ?array{class-string, string}, int}>} SQL と、値ごとの [値, オプション, 引数, プロパティ, 行番号]
     */
    private static function expand(string $template, array $parameters, ?string $class = null): array
    {
        $expansion = new \ExplicitSql\Internal\Template\Expander()->expand(self::resolve($template, $class), $parameters);

        return [
            $expansion->sql,
            array_map(
                static fn(\ExplicitSql\Internal\Template\BoundValue $v): array => [$v->value, $v->option, $v->argument, $v->property, $v->line],
                $expansion->values,
            ),
        ];
    }

    /**
     * テンプレートを解析し、部品を解決する。
     *
     * @param string $template テンプレート
     * @param ?class-string $class 部品を探すクラス
     *
     * @return Resolution 部品の解決の結果
     */
    private static function resolve(string $template, ?string $class): array
    {
        $parser = new \ExplicitSql\Internal\Template\TemplateParser();

        return new \ExplicitSql\Internal\Template\FragmentResolver($parser)->resolve($parser->parse($template), $class);
    }

    /**
     * 展開すると SqlTemplateParameterException になり、行番号とメッセージが期待どおりであることを確かめる。
     *
     * @param string $template テンプレート
     * @param array<array-key, mixed> $parameters パラメータ
     * @param ?int $line エラーの行番号(行に結び付かない誤りなら null)
     * @param string $message メッセージに含まれる文字列
     */
    private static function assertParameterError(string $template, array $parameters, ?int $line, string $message): void
    {
        try {
            self::expand($template, $parameters);
            self::fail('SqlTemplateParameterException was not thrown.');
        } catch (\ExplicitSql\Exceptions\SqlTemplateParameterException $e) {
            self::assertStringContainsString($message, $e->getMessage());
            self::assertSame($line, $e->templateLine);
        }
    }
}
