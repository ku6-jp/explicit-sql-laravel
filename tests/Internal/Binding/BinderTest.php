<?php

declare(strict_types=1);

namespace ExplicitSql\Tests\Internal\Binding;

use ExplicitSql\Exceptions\SqlTemplateParameterException;
use ExplicitSql\Internal\Binding\Binder;
use ExplicitSql\Internal\Template\BoundValue;
use ExplicitSql\Internal\Template\Node;
use ExplicitSql\Internal\Types\Context;
use ExplicitSql\Tests\Internal\Binding\Fixtures\BindingTarget;
use ExplicitSql\Tests\Internal\Types\Fixtures\EmailAddress;
use ExplicitSql\Tests\Internal\Types\Fixtures\UpperCaster;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * バインド値への変換(design.md 4.5、requirements.md 4.2「逆方向の変換」)。
 *
 * @phpstan-import-type Option from Node
 */
final class BinderTest extends \PHPUnit\Framework\TestCase
{
    /**
     * 値の実際の型で変換する値と、バインドする値。
     *
     * @return iterable<string, array{mixed, int|string|bool|null}> 値と、バインドする値
     */
    public static function valueProvider(): iterable
    {
        yield 'int' => [1, 1];
        yield 'string' => ['a', 'a'];
        yield 'bool' => [true, true];
        yield 'null' => [null, null];
        yield 'float' => [0.1 + 0.2, '0.30000000000000004'];
        yield 'DateTimeImmutable' => [new \DateTimeImmutable('2026-12-10 01:00:00.5', new \DateTimeZone('UTC')), '2026-12-10 10:00:00'];
        yield 'DateTime' => [new \DateTime('2026-12-10 10:00:00', new \DateTimeZone('Asia/Tokyo')), '2026-12-10 10:00:00'];
        yield 'Carbon' => [\Carbon\CarbonImmutable::parse('2026-12-10 10:00:00', 'Asia/Tokyo'), '2026-12-10 10:00:00'];
        yield 'BackedEnum' => [\ExplicitSql\Tests\Internal\Types\Fixtures\IntStatus::Active, 1];
        yield 'DatabaseValue' => [new EmailAddress('a@example.com'), 'a@example.com'];
        yield 'BcMath\Number' => [new \BcMath\Number('1.50'), '1.50'];
        yield 'LocalDate' => [\Brick\DateTime\LocalDate::of(2026, 12, 10), '2026-12-10'];
        yield 'LocalTime' => [\Brick\DateTime\LocalTime::of(10, 0, 5), '10:00:05'];
        yield 'LocalDateTime' => [\Brick\DateTime\LocalDateTime::of(2026, 12, 10, 10, 0), '2026-12-10 10:00:00'];
        yield 'YearMonth' => [\Brick\DateTime\YearMonth::of(2026, 12), 202_612];
    }

    /**
     * オプションもプロパティもない値は、値の実際の型で変換する。
     *
     * @param mixed $value 値
     * @param int|string|bool|null $expected バインドする値
     */
    #[DataProvider('valueProvider')]
    public function testValue(mixed $value, int|string|bool|null $expected): void
    {
        self::assertSame($expected, self::bindOne($value));
    }

    /**
     * バインドできない値と、メッセージに含まれる文字列。
     *
     * @return iterable<string, array{mixed, string}> 値と、メッセージに含まれる文字列
     */
    public static function unsupportedValueProvider(): iterable
    {
        yield 'object' => [new \stdClass(), 'stdClass cannot be bound. Implement ExplicitSql\DatabaseValue in the class, or use #[Cast] or cast() to convert it.'];
        yield 'Stringable' => [new \Exception('a'), 'Exception cannot be bound.'];
        yield 'pure enum' => [\ExplicitSql\Tests\Internal\Binding\Fixtures\PureStatus::Active, 'is an enum without values. Only backed enums can be bound.'];
        yield 'array' => [[1], 'array cannot be bound.'];
        yield 'infinite float' => [INF, 'INF'];
    }

    /**
     * バインドできない値は、例外とする。同じクラスの2回目も例外になる(バインドできないことも保存する)。
     *
     * @param mixed $value 値
     * @param string $message メッセージに含まれる文字列
     */
    #[DataProvider('unsupportedValueProvider')]
    public function testUnsupportedValue(mixed $value, string $message): void
    {
        $binder = new Binder();
        for ($i = 0; $i < 2; $i++) {
            self::assertBindFails(new BoundValue($value, null, null, null, 1, null), 'Cannot bind the value: ', $binder);
            self::assertBindFails(new BoundValue($value, null, null, null, 1, null), $message, $binder);
        }
    }

    /**
     * 一覧のすべての値を、順に変換する。
     */
    public function testBindList(): void
    {
        $values = [
            new BoundValue(1, null, null, null, 1, null),
            new BoundValue('a', Node::OPTION_CONTAINS, null, null, 1, null),
            new BoundValue(null, null, null, null, 2, null),
        ];

        self::assertSame([1, '%a%', null], new Binder()->bind($values, self::context()));
    }

    /**
     * LIKE のオプションと、ドライバと、値と、バインドする値。
     *
     * @return iterable<string, array{Option, string, mixed, string}> オプション、ドライバ、値、バインドする値
     */
    public static function likeProvider(): iterable
    {
        yield 'contains' => [Node::OPTION_CONTAINS, 'pgsql', 'a', '%a%'];
        yield 'startsWith' => [Node::OPTION_STARTS_WITH, 'pgsql', 'a', 'a%'];
        yield 'endsWith' => [Node::OPTION_ENDS_WITH, 'pgsql', 'a', '%a'];
        yield 'escape' => [Node::OPTION_CONTAINS, 'pgsql', '100%_!x[y]', '%100!%!_!!x[y]%'];
        yield 'escape mysql' => [Node::OPTION_CONTAINS, 'mysql', '%_![\\', '%!%!_!![\\%'];
        yield 'escape sqlsrv' => [Node::OPTION_CONTAINS, 'sqlsrv', '%_![]', '%!%!_!!![]%'];
        yield 'DatabaseValue' => [Node::OPTION_STARTS_WITH, 'pgsql', new EmailAddress('a_b@'), 'a!_b@%'];
    }

    /**
     * LIKE のオプションでは、ワイルドカードの文字とエスケープ文字の前に `!` を付ける。SQL Server では `[` にも付ける。
     *
     * 値には、まず通常の変換を適用する。
     *
     * @param Option $option オプション
     * @param string $driver ドライバ名
     * @param mixed $value 値
     * @param string $expected バインドする値
     */
    #[DataProvider('likeProvider')]
    public function testLike(int $option, string $driver, mixed $value, string $expected): void
    {
        $context = new Context($driver, new \DateTimeZone('Asia/Tokyo'));

        self::assertSame([$expected], new Binder()->bind([new BoundValue($value, $option, null, null, 1, null)], $context));
    }

    /**
     * LIKE のオプションで、変換した結果が文字列でない値は、例外とする。
     */
    public function testLikeRequiresString(): void
    {
        self::assertBindFails(
            new BoundValue(1, Node::OPTION_CONTAINS, null, null, 1, null),
            'LIKE options (contains(), startsWith(), endsWith()) require a string, but 1 is converted to int.',
        );
    }

    /**
     * LIKE のオプションでも、プロパティのアトリビュートで変換する。
     */
    public function testLikeUsesPropertyAttribute(): void
    {
        self::assertSame('%a!_b%', self::bindOne('A_B', Node::OPTION_CONTAINS, null, 'code'));
    }

    /**
     * format() のオプションは、日時をその書式で変換する。null は NULL のままとする。
     */
    public function testFormatOption(): void
    {
        self::assertSame('2026/12/10', self::bindOne(new \DateTimeImmutable('2026-12-10 10:00:00', new \DateTimeZone('Asia/Tokyo')), Node::OPTION_FORMAT, 'Y/m/d'));
        self::assertSame('20261210', self::bindOne(\Brick\DateTime\LocalDate::of(2026, 12, 10), Node::OPTION_FORMAT, 'Ymd'));
        self::assertSame('10.00', self::bindOne(\Brick\DateTime\LocalTime::of(10, 0), Node::OPTION_FORMAT, 'H.i'));
        self::assertNull(self::bindOne(null, Node::OPTION_FORMAT, 'Y/m/d'));
    }

    /**
     * format() のオプションの値は、日時に限る。
     */
    public function testFormatOptionRequiresDateTime(): void
    {
        self::assertBindFails(
            new BoundValue('2026-12-10', Node::OPTION_FORMAT, 'Y-m-d', null, 1, null),
            "format() requires a date-time value (DateTimeInterface or a brick/date-time type), but '2026-12-10' is given.",
        );
    }

    /**
     * json() のオプションは、値を JSON にする。null は NULL のままとする。
     */
    public function testJsonOption(): void
    {
        self::assertSame('{"name":"山田","url":"a/b","tags":[1,2]}', self::bindOne(['name' => '山田', 'url' => 'a/b', 'tags' => [1, 2]], Node::OPTION_JSON));
        self::assertSame('"a"', self::bindOne('a', Node::OPTION_JSON));
        self::assertNull(self::bindOne(null, Node::OPTION_JSON));
    }

    /**
     * JSON に変換する値と、メッセージに含まれる文字列。
     *
     * @return iterable<string, array{mixed, string}> 値と、メッセージに含まれる文字列
     */
    public static function jsonFailureProvider(): iterable
    {
        yield 'invalid UTF-8' => [["\xff"], 'cannot be encoded as JSON: Malformed UTF-8 characters'];
    }

    /**
     * JSON にできない値は例外とする(データクラスの書き込みは JsonEncoderTest で確かめる)。
     *
     * @param mixed $value 値
     * @param string $message メッセージに含まれる文字列
     */
    #[DataProvider('jsonFailureProvider')]
    public function testJsonOptionFailure(mixed $value, string $message): void
    {
        self::assertBindFails(new BoundValue($value, Node::OPTION_JSON, null, null, 1, null), $message);
    }

    /**
     * cast() のオプションは、変換クラスで変換する。null は NULL のままとする。
     */
    public function testCastOption(): void
    {
        self::assertSame('abc', self::bindOne('ABC', Node::OPTION_CAST, UpperCaster::class));
        self::assertNull(self::bindOne(null, Node::OPTION_CAST, UpperCaster::class));
    }

    /**
     * プロパティのアトリビュートで変換する。値が null なら NULL のままとする。
     */
    public function testPropertyAttribute(): void
    {
        self::assertSame('["a"]', self::bindOne(['a'], null, null, 'tags'));
        self::assertSame('abc', self::bindOne('ABC', null, null, 'code'));
        self::assertSame('2026-12-10', self::bindOne(new \DateTimeImmutable('2026-12-10 10:00:00', new \DateTimeZone('Asia/Tokyo')), null, null, 'day'));
        self::assertSame(1, self::bindOne(1, null, null, 'plain'));
        self::assertNull(self::bindOne(null, null, null, 'code'));
    }

    /**
     * 宣言されていないプロパティ(stdClass の動的なプロパティなど)は、アトリビュートなしとして扱う。
     */
    public function testUndeclaredProperty(): void
    {
        self::assertSame([1], new Binder()->bind([new BoundValue(1, null, null, [\stdClass::class, 'id'], 1, null)], self::context()));
    }

    /**
     * 変換のオプションがあれば、プロパティのアトリビュートは使わない。
     */
    public function testOptionOverridesPropertyAttribute(): void
    {
        $day = new \DateTimeImmutable('2026-12-10 10:00:00', new \DateTimeZone('Asia/Tokyo'));

        self::assertSame('2026/12/10', self::bindOne($day, Node::OPTION_FORMAT, 'Y/m/d', 'day'));
        self::assertSame('"ABC"', self::bindOne('ABC', Node::OPTION_JSON, null, 'code'));
        self::assertSame('abc', self::bindOne('ABC', Node::OPTION_CAST, UpperCaster::class, 'tags'));
        self::assertSame('2026-12-10 10:00:00', self::bindOne($day, Node::OPTION_FORMAT, 'Y-m-d H:i:s', 'address'));
    }

    /**
     * プロパティのアトリビュートの誤りと、値と、オプションと、メッセージに含まれる文字列。
     *
     * @return iterable<string, array{string, mixed, ?Option, string}> プロパティ名、値、オプション、メッセージに含まれる文字列
     */
    public static function propertyFailureProvider(): iterable
    {
        yield 'Format with a string' => ['notDate', '2026-12-10', null, "#[Format] requires a date-time value (DateTimeInterface or a brick/date-time type), but '2026-12-10' is given."];
        yield 'Embedded' => ['address', new \stdClass(), null, 'the property is #[Embedded], so it cannot be bound as a whole.'];
        yield 'Embedded with null' => ['address', null, null, 'the property is #[Embedded]'];
        yield 'two attributes' => ['both', 'a', null, 'the property has #[ExplicitSql\Attributes\Json], #[ExplicitSql\Attributes\Cast]. Only one of #[Json], #[JsonListOf], #[Cast], #[Format] and #[Embedded] can be specified.'];
        yield 'two attributes with an option' => ['both', 'a', Node::OPTION_JSON, 'Only one of #[Json], #[JsonListOf], #[Cast], #[Format] and #[Embedded] can be specified.'];
        yield 'invalid Cast class' => ['badCast', 'a', null, 'the class \stdClass given to #[Cast] must implement ExplicitSql\Caster.'];
    }

    /**
     * プロパティのアトリビュートの誤りは、例外とする。メッセージの主語はプロパティとする。
     *
     * @param string $property プロパティ名
     * @param mixed $value 値
     * @param ?Option $option オプション
     * @param string $message メッセージに含まれる文字列
     */
    #[DataProvider('propertyFailureProvider')]
    public function testPropertyFailure(string $property, mixed $value, ?int $option, string $message): void
    {
        $bound = new BoundValue($value, $option, null, [BindingTarget::class, $property], 1, null);

        self::assertBindFails($bound, sprintf('Cannot bind %s::$%s: ', BindingTarget::class, $property));
        self::assertBindFails($bound, $message);
    }

    /**
     * 変換の誤りの例外には、行番号と部品の名前を付ける。
     */
    public function testErrorLocation(): void
    {
        try {
            new Binder()->bind([new BoundValue(new \stdClass(), null, null, null, 3, 'App\Dao\UserDao::VISIBLE')], self::context());
            self::fail('SqlTemplateParameterException was not thrown.');
        } catch (SqlTemplateParameterException $e) {
            self::assertSame(3, $e->templateLine);
            self::assertSame('App\Dao\UserDao::VISIBLE', $e->fragment);
            self::assertStringStartsWith('Template parameter error in fragment App\Dao\UserDao::VISIBLE on line 3: Cannot bind the value: stdClass cannot be bound.', $e->getMessage());
            self::assertInstanceOf(\ExplicitSql\Internal\Types\ConversionFailure::class, $e->getPrevious());
        }
    }

    /**
     * テストに使う接続ごとの情報を作る。
     *
     * @return Context 接続ごとの情報(PostgreSQL、Asia/Tokyo)
     */
    private static function context(): Context
    {
        return new Context('pgsql', new \DateTimeZone('Asia/Tokyo'));
    }

    /**
     * 1つの値を変換する。
     *
     * @param mixed $value 値
     * @param ?Option $option オプション
     * @param ?string $argument オプションの引数
     * @param ?string $property 値を取り出した BindingTarget のプロパティ名。プロパティから取り出していなければ null
     *
     * @return int|string|bool|null バインドする値
     */
    private static function bindOne(mixed $value, ?int $option = null, ?string $argument = null, ?string $property = null): int|string|bool|null
    {
        $bound = new BoundValue($value, $option, $argument, $property === null ? null : [BindingTarget::class, $property], 1, null);

        return new Binder()->bind([$bound], self::context())[0];
    }

    /**
     * 変換すると SqlTemplateParameterException になり、メッセージに指定の文字列を含むことを確かめる。
     *
     * @param BoundValue $bound 変換する値
     * @param string $message メッセージに含まれる文字列
     * @param ?Binder $binder 使う Binder(保存した結果を確かめる場合)。null なら新しく作る
     */
    private static function assertBindFails(BoundValue $bound, string $message, ?Binder $binder = null): void
    {
        try {
            ($binder ?? new Binder())->bind([$bound], self::context());
            self::fail('SqlTemplateParameterException was not thrown.');
        } catch (SqlTemplateParameterException $e) {
            self::assertStringContainsString($message, $e->getMessage());
        }
    }
}
