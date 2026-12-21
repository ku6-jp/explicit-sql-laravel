<?php

declare(strict_types=1);

namespace ExplicitSql\Tests\Internal\Generation;

use ExplicitSql\Internal\Generation\DeclaredType;
use ExplicitSql\Tests\Internal\Generation\Fixtures\Filter;

/**
 * 型の照合(T2。requirements.md 3.3、design.md 5.3)。
 */
final class TypeCheckerTest extends \PHPUnit\Framework\TestCase
{
    /**
     * テンプレートの使い方と引数の型を照合し、誤りを返す。
     *
     * @param string $template テンプレート
     * @param array<string, DeclaredType> $parameters 引数の型
     * @param list<string> $expected 誤り
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('cases')]
    public function testCheck(string $template, array $parameters, array $expected): void
    {
        $parser = new \ExplicitSql\Internal\Template\TemplateParser();
        $resolver = new \ExplicitSql\Internal\Template\FragmentResolver($parser);
        $resolution = $resolver->resolve($parser->parse($template), \ExplicitSql\Tests\Internal\Template\Fixtures\FragmentDao::class);
        $checker = new \ExplicitSql\Internal\Generation\TypeChecker(new \ExplicitSql\Internal\Hydration\PlanBuilder());

        self::assertSame($expected, $checker->check($resolution, $parameters));
    }

    /**
     * テンプレート、引数の型、誤り。
     *
     * @return iterable<string, array{string, array<string, DeclaredType>, list<string>}> 入力と誤り
     */
    public static function cases(): iterable
    {
        $int = new DeclaredType(['int'], false);
        $nullableInt = new DeclaredType(['int'], true);
        $nullableString = new DeclaredType(['string'], true);
        $bool = new DeclaredType(['bool'], false);
        $nullableBool = new DeclaredType(['bool'], true);
        $array = new DeclaredType(['array'], false);
        $object = new DeclaredType([\stdClass::class], false);
        $filter = new DeclaredType([Filter::class], false);

        yield '値: バインドできる' => ['{{ $a }}', ['a' => $nullableInt], []];
        yield '値: バインドできない' => ['{{ $a }}', ['a' => $object], ['Template type error on line 1: $a (stdClass) cannot be bound: stdClass is not a bindable type.']];
        yield '値: 型が不明な変数' => ['{{ $a }}', [], []];
        yield 'LIKE: nullable' => ['{{ contains($a) }}', ['a' => $nullableString], ['Template type error on line 1: $a (?string) must be string for LIKE options (contains(), startsWith(), endsWith()). If it can be null, check it with {% if $a !== null %}.']];
        yield 'LIKE: !== null の内側' => ['{% if $a !== null %}{{ contains($a) }}{% endif %}', ['a' => $nullableString], []];
        yield 'LIKE: === null の else' => ['{% if $a === null %}x{% else %}{{ startsWith($a) }}{% endif %}', ['a' => $nullableString], []];
        yield 'LIKE: && の右辺と内側' => ['{% if $a !== null && $b %}{{ endsWith($a) }}{% endif %}', ['a' => $nullableString, 'b' => $bool], []];
        yield 'LIKE: || の else' => ['{% if $a === null || $b %}x{% else %}{{ contains($a) }}{% endif %}', ['a' => $nullableString, 'b' => $bool], []];
        yield 'LIKE: !' => ['{% if !($a === null) %}{{ contains($a) }}{% endif %}', ['a' => $nullableString], []];
        yield 'LIKE: || の内側は絞り込まない' => ['{% if $a !== null || $b %}{{ contains($a) }}{% endif %}', ['a' => $nullableString, 'b' => $bool], ['Template type error on line 1: $a (?string) must be string for LIKE options (contains(), startsWith(), endsWith()). If it can be null, check it with {% if $a !== null %}.']];
        yield 'null の判定: nullable でない' => ['{% if $a !== null %}x{% endif %}', ['a' => $int], ['Template type error on line 1: $a (int) is never null here, so the null check always gives the same result.']];
        yield '条件: nullable の bool' => ['{% if $a %}x{% endif %}', ['a' => $nullableBool], ['Template type error on line 1: $a (?bool) must be bool to be used as a condition.']];
        yield 'プロパティ: 絞り込み' => ['{% if $f->name !== null %}{{ contains($f->name) }}{% endif %}', ['f' => $filter], []];
        yield 'プロパティ: nullable の値' => ['{{ $f->id }}', ['f' => new DeclaredType([Filter::class], true)], ['Template type error on line 1: $f (?' . Filter::class . ') can be null, so its property "id" cannot be read. Check it with {% if $f !== null %}.']];
        yield 'プロパティ: ない' => ['{{ $f->missing }}', ['f' => $filter], ['Template type error on line 1: $f (' . Filter::class . ') has no property "missing". Declare the property in ' . Filter::class . '.']];
        yield 'プロパティ: private' => ['{{ $f->hidden }}', ['f' => $filter], ['Template type error on line 1: $f: property ' . Filter::class . '::$hidden must be public and non-static to be used in a template.']];
        yield 'プロパティ: 型の宣言がない' => ['{{ $f->untyped }}', ['f' => $filter], ['Template type error on line 1: $f: property ' . Filter::class . '::$untyped has no type declaration.']];
        yield 'プロパティ: スカラー' => ['{{ $a->x }}', ['a' => $int], ['Template type error on line 1: $a (int) has no property "x": only objects of a declared class have properties.']];
        yield 'プロパティ: 埋め込み' => ['{{ $f->embedded }}', ['f' => $filter], ['Template type error on line 1: $f->embedded (?' . Filter::class . ') is #[Embedded], so it cannot be bound as a whole. Refer to each of its properties instead.']];
        yield 'プロパティ: 変換のアトリビュート' => ['{{ $f->tags }}', ['f' => $filter], []];
        yield 'format: 日時' => ["{{ format(\$f->since, 'Y-m-d') }}", ['f' => $filter], []];
        yield 'format: 日時でない' => ["{{ format(\$a, 'Y-m-d') }}", ['a' => $int], ['Template type error on line 1: $a (int) must be a date-time type (DateTimeInterface or a brick/date-time type) for format().']];
        yield 'json: 配列' => ['{{ json($a) }}', ['a' => $array], []];
        yield 'json: 変換できない' => ['{{ json($a) }}', ['a' => new DeclaredType(['callable'], false)], ['Template type error on line 1: $a (callable) cannot be converted to JSON: callable is not an array, a scalar, a bindable class or a data class.']];
        yield 'cast: 照合しない' => ['{{ cast($a, \ExplicitSql\Tests\Internal\Types\Fixtures\UpperCaster::class) }}', ['a' => $object], []];
        yield '展開: 配列' => ['{{ ...$a }}', ['a' => $array], []];
        yield '展開: nullable の配列' => ['{{ ...$a }}', ['a' => new DeclaredType(['array'], true)], ['Template type error on line 1: $a (?array) must be array to be expanded.']];
        yield '要素: 配列' => ["{{ \$a['k']->x }}", ['a' => $array], []];
        yield '要素: 配列でない' => ["{{ \$a['k'] }}", ['a' => $int], ["Template type error on line 1: \$a (int) must be array to read element ['k']."]];
        yield 'match: 型が合わない' => ['{% match $a %}{% case 1 %}x{% endmatch %}', ['a' => $nullableString], ['Template type error on line 1: $a (?string) can be null, but the match has no {% default %}.']];
        yield 'match: 型が合わない(nullable でない)' => ["{% match \$a %}{% case 'x' %}x{% endmatch %}", ['a' => $int], ['Template type error on line 1: $a (int) must be string to match the case labels.']];
        yield 'match: default があれば nullable を許す' => ['{% match $a %}{% case 1 %}x{% default %}y{% endmatch %}', ['a' => $nullableInt], []];
        yield 'include: 部品の中の誤り' => ['{% include FLAGGED(flag: $a) %}', ['a' => $nullableBool], ['Template type error in fragment ExplicitSql\Tests\Internal\Template\Fixtures\FragmentDao::FLAGGED on line 3: $flag (?bool) must be bool to be used as a condition.']];
        yield 'include: 入れ子の部品' => ['{% include OUTER_FLAGGED(flag: $a) %}', ['a' => $bool], []];
        yield 'include: 部品の外の絞り込みは引き継ぐ' => ["{% if \$a !== null %}{% include FLAGGED(flag: \$a) %}{% endif %}", ['a' => $nullableBool], []];
    }
}
