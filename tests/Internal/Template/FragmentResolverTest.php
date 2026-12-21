<?php

declare(strict_types=1);

namespace ExplicitSql\Tests\Internal\Template;

use ExplicitSql\Tests\Internal\Template\Fixtures\FragmentDao;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * @phpstan-import-type Resolution from \ExplicitSql\Internal\Template\Node
 */
final class FragmentResolverTest extends \PHPUnit\Framework\TestCase
{
    /**
     * include のないテンプレートは、クラスを結び付けていなくても解決できる。
     */
    public function testNoInclude(): void
    {
        $result = self::resolve('SELECT {{ $a }}', null);

        self::assertSame([], $result['includes']);
        self::assertSame([], $result['fragments']);
        self::assertSame(['a' => 1], $result['analysis']['variables']);
    }

    /**
     * 部品名を、宣言したクラスと定数名の ID に対応付ける。部品の中の include も、平らな表に加える。
     */
    public function testIncludesAndFragments(): void
    {
        $result = self::resolve("{% include NESTED(id: \$id) %} {% include VISIBLE(alias: 'u') %} {% include NESTED(id: \$id) %}", FragmentDao::class);

        $nested = FragmentDao::class . '::NESTED';
        $visible = FragmentDao::class . '::VISIBLE';

        self::assertSame(['NESTED' => $nested, 'VISIBLE' => $visible], $result['includes']);
        self::assertSame([$nested, $visible], array_keys($result['fragments']));
        self::assertSame(['VISIBLE' => $visible], $result['fragments'][$nested]['includes']);
        self::assertSame([], $result['fragments'][$visible]['includes']);
        self::assertSame(['alias' => 1], $result['fragments'][$visible]['analysis']['identifiers']);
    }

    /**
     * 子クラスが上書きした部品は、子クラスで宣言した ID になる。上書きしていない部品は、親クラスの ID のままである。
     */
    public function testOverriddenFragmentId(): void
    {
        $child = \ExplicitSql\Tests\Internal\Template\Fixtures\FragmentChildDao::class;
        $result = self::resolve('{% include NESTED(id: $id) %}', $child);

        self::assertSame(['NESTED' => FragmentDao::class . '::NESTED'], $result['includes']);
        self::assertSame(['VISIBLE' => $child . '::VISIBLE'], $result['fragments'][FragmentDao::class . '::NESTED']['includes']);
    }

    /**
     * トレイトとインターフェースに定義した部品も使える。トレイトの部品は、使ったクラスで宣言したものとして扱われる。
     */
    public function testFragmentsFromTraitAndInterface(): void
    {
        $result = self::resolve('{% include FROM_TRAIT %}{% include FROM_INTERFACE %}', FragmentDao::class);

        self::assertSame(
            ['FROM_TRAIT' => FragmentDao::class . '::FROM_TRAIT', 'FROM_INTERFACE' => \ExplicitSql\Tests\Internal\Template\Fixtures\FragmentInterface::class . '::FROM_INTERFACE'],
            $result['includes'],
        );
    }

    /**
     * 部品を解決できない場合。
     *
     * @return iterable<string, array{string, int, ?string, string}> テンプレート、エラーの行番号、エラーのある部品(なければ null)、メッセージに含まれる文字列
     */
    public static function errorProvider(): iterable
    {
        $dao = FragmentDao::class;

        // 部品の定数
        yield 'missing fragment' => ["a\n{% include MISSING %}", 2, null, "Fragment MISSING is not defined in {$dao}"];
        yield 'case sensitive' => ['{% include visible %}', 1, null, 'Fragment visible is not defined'];
        yield 'not a fragment' => ['{% include NOT_FRAGMENT %}', 1, null, "Constant {$dao}::NOT_FRAGMENT is not a fragment. Add #[Fragment]"];
        yield 'private fragment' => ['{% include PRIVATE_FRAGMENT %}', 1, null, "Fragment {$dao}::PRIVATE_FRAGMENT must be protected or public"];
        yield 'not a string' => ['{% include NOT_STRING %}', 1, null, "Fragment {$dao}::NOT_STRING must be a string, int given"];
        yield 'include in unexecuted branch' => ["{% if \$a %}\n{% include MISSING %}\n{% endif %}", 2, null, 'Fragment MISSING is not defined'];

        // 部品の中
        yield 'syntax error in fragment' => ['{% include BROKEN %}', 2, "{$dao}::BROKEN", 'Unexpected character "$"'];
        yield 'missing fragment in fragment' => ['{% include INCLUDES_MISSING %}', 2, "{$dao}::INCLUDES_MISSING", 'Fragment MISSING is not defined'];

        // 循環
        yield 'cycle' => ['{% include CYCLE_A %}', 1, "{$dao}::CYCLE_B", "Fragments include each other in a cycle: {$dao}::CYCLE_A -> {$dao}::CYCLE_B -> {$dao}::CYCLE_A"];
        yield 'self' => ['{% include SELF %}', 1, "{$dao}::SELF", "cycle: {$dao}::SELF -> {$dao}::SELF"];

        // 引数
        yield 'missing argument' => ['{% include VISIBLE %}', 1, null, "Fragment {$dao}::VISIBLE requires the argument \"alias\""];
        yield 'unused argument' => ["{% include VISIBLE(alias: 'u', x: \$x) %}", 1, null, "Fragment {$dao}::VISIBLE does not use the argument \"x\""];
        yield 'variable for identifier' => ['{% include VISIBLE(alias: $a) %}', 1, null, 'is used in identifier(), so it must be a string literal'];
        yield 'invalid identifier' => ["{% include VISIBLE(alias: 'u; DROP') %}", 1, null, "must be an identifier matching [A-Za-z_][A-Za-z0-9_]*, 'u; DROP' given"];
        yield 'identifier starting with digit' => ["{% include VISIBLE(alias: '1u') %}", 1, null, 'must be an identifier'];
        yield 'literal for value' => ["{% include SINCE(alias: 'u', since: '2026-01-01') %}", 1, null, 'is used as a value, so it must be a variable'];
        yield 'second use is checked' => ["{% include VISIBLE(alias: 'u') %}\n{% include VISIBLE(alias: \$a) %}", 2, null, 'must be a string literal'];

        // 部品ではないテンプレートでの identifier()
        yield 'identifier outside fragment' => ["SELECT\n{{ identifier(\$alias) }}.id", 2, null, 'identifier($alias) can only be used in a fragment'];

        // cast() のクラス
        $fixtures = 'ExplicitSql\Tests\Internal\Types\Fixtures';
        yield 'missing cast class' => ["a\n{{ cast(\$v, \\App\\Missing::class) }}", 2, null, 'The class \App\Missing given to cast() does not exist.'];
        yield 'not a caster' => ["{{ cast(\$v, \\{$fixtures}\\EmailAddress::class) }}", 1, null, "The class \\{$fixtures}\\EmailAddress given to cast() must implement ExplicitSql\\Caster."];
        yield 'abstract caster' => ["{{ cast(\$v, \\{$fixtures}\\AbstractCaster::class) }}", 1, null, 'must be instantiable without arguments'];
        yield 'caster with argument' => ["{{ cast(\$v, \\{$fixtures}\\CasterWithArgument::class) }}", 1, null, 'must be instantiable without arguments'];
        yield 'cast in unexecuted branch' => ["{% if \$a %}\n{{ cast(\$v, \\App\\Missing::class) }}\n{% endif %}", 2, null, 'does not exist'];
        yield 'cast in fragment' => ['{% include BAD_CAST %}', 2, "{$dao}::BAD_CAST", 'The class \App\Missing given to cast() does not exist.'];
    }

    /**
     * 部品を解決できない誤りは SqlTemplateSyntaxException になり、行番号と部品の名前を持つ。
     *
     * @param string $template テンプレート
     * @param int $line エラーの行番号
     * @param ?string $fragment エラーのある部品(なければ null)
     * @param string $message メッセージに含まれる文字列
     */
    #[DataProvider('errorProvider')]
    public function testErrors(string $template, int $line, ?string $fragment, string $message): void
    {
        try {
            self::resolve($template, FragmentDao::class);
            self::fail('SqlTemplateSyntaxException was not thrown.');
        } catch (\ExplicitSql\Exceptions\SqlTemplateSyntaxException $e) {
            self::assertStringContainsString($message, $e->getMessage());
            self::assertSame($line, $e->templateLine);
            self::assertSame($fragment, $e->fragment);
        }
    }

    /**
     * クラスを結び付けずに include を使うと、構文エラーにする。
     */
    public function testIncludeWithoutClass(): void
    {
        try {
            self::resolve("a\n{% include VISIBLE(alias: 'u') %}", null);
            self::fail('SqlTemplateSyntaxException was not thrown.');
        } catch (\ExplicitSql\Exceptions\SqlTemplateSyntaxException $e) {
            self::assertStringContainsString('no class is bound', $e->getMessage());
            self::assertSame(2, $e->templateLine);
        }
    }

    /**
     * 部品の中の構文の誤りは、メッセージに部品の名前と部品の中の行番号を含む。
     */
    public function testSyntaxErrorMessageInFragment(): void
    {
        try {
            self::resolve('{% include BROKEN %}', FragmentDao::class);
            self::fail('SqlTemplateSyntaxException was not thrown.');
        } catch (\ExplicitSql\Exceptions\SqlTemplateSyntaxException $e) {
            self::assertStringStartsWith('Template syntax error in fragment ' . FragmentDao::class . '::BROKEN on line 2: ', $e->getMessage());
        }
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
}
