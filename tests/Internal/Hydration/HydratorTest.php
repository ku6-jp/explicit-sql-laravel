<?php

declare(strict_types=1);

namespace ExplicitSql\Tests\Internal\Hydration;

use ExplicitSql\Exceptions\DataClassDefinitionException;
use ExplicitSql\Exceptions\ResultMappingException;
use ExplicitSql\Internal\Hydration\Hydrator;
use ExplicitSql\Internal\Types\Context;
use ExplicitSql\Tests\Internal\Hydration\Fixtures\OrderRow;
use ExplicitSql\Tests\Internal\Hydration\Fixtures\UserRow;
use ExplicitSql\Tests\Internal\Types\Fixtures\IntStatus;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * 結果の行の、データクラスと指定した型の値への変換(design.md 4.3、requirements.md 4章)。
 */
final class HydratorTest extends \PHPUnit\Framework\TestCase
{
    /**
     * 行のカラムを、カラム名から変換したプロパティに、型に合わせて変換して設定する。
     */
    public function testAll(): void
    {
        $rows = new Hydrator()->all(UserRow::class, [self::userRow(), [...self::userRow(), 'id' => '2', 'created_at' => null]], self::context());

        self::assertCount(2, $rows);
        $user = $rows[0];
        self::assertSame(1, $user->id);
        self::assertSame('Alice', $user->name);
        self::assertSame('2026-12-10 10:00:00', $user->createdAt?->format('Y-m-d H:i:s'));
        self::assertSame('U001', $user->code);
        self::assertSame(['a', 'b'], $user->tags);
        self::assertSame('ABC', $user->upper);
        self::assertSame('2026-12-10', $user->day->format('Y-m-d'));

        self::assertSame([], $user->memo);
        self::assertSame('Alice#1', $user->label);

        self::assertSame(2, $rows[1]->id);
        self::assertNull($rows[1]->createdAt);
    }

    /**
     * BackedEnum、DatabaseValue、mixed、bool、float のプロパティも、型に合わせて変換する。
     */
    public function testValueTypes(): void
    {
        $row = ['status' => 1, 'email' => 'a@example.com', 'raw' => 'r', 'active' => 't', 'score' => 1.5];
        $value = new Hydrator()->all(Fixtures\ValueTypesRow::class, [$row, [...$row, 'email' => null]], self::context());

        self::assertSame(IntStatus::Active, $value[0]->status);
        self::assertSame('a@example.com', $value[0]->email?->address);
        self::assertSame('r', $value[0]->raw);
        self::assertTrue($value[0]->active);
        self::assertSame(1.5, $value[0]->score);
        self::assertNull($value[1]->email);
    }

    /**
     * 0行なら空の配列を返す。0行でも、データクラスの定義の誤りは例外とする。
     */
    public function testNoRows(): void
    {
        self::assertSame([], new Hydrator()->all(UserRow::class, [], self::context()));

        $this->expectException(DataClassDefinitionException::class);
        new Hydrator()->all(Fixtures\Invalid\NoTypeRow::class, [], self::context());
    }

    /**
     * 余分なカラムは無視する。
     */
    public function testExtraColumns(): void
    {
        $user = new Hydrator()->all(UserRow::class, [[...self::userRow(), 'extra' => 1, 'label' => 'x']], self::context())[0];

        self::assertSame('Alice#1', $user->label);
    }

    /**
     * 1行ずつ変換する処理は、最初の行で作り、残りの行にも使える。
     */
    public function testMapper(): void
    {
        $mapper = new Hydrator()->mapper(UserRow::class, self::userRow());

        $user = $mapper->map([...self::userRow(), 'id' => 5], self::context());
        self::assertInstanceOf(UserRow::class, $user);
        self::assertSame(5, $user->id);
    }

    /**
     * 結果の誤りと、メッセージに含まれる文字列。
     *
     * @return iterable<string, array{array<array-key, mixed>, string}> 行と、メッセージに含まれる文字列
     */
    public static function resultErrorProvider(): iterable
    {
        $row = self::userRow();

        $missing = $row;
        unset($missing['created_at'], $missing['UserCode']);
        yield 'missing columns' => [$missing, 'the result has no column for ' . UserRow::class . '::$createdAt (a column whose name converts to "createdAt" (e.g. "created_at")); ' . UserRow::class . '::$code ("UserCode").'];

        yield 'duplicate column names' => [[...$row, 'id' => [1, 2]], 'the result has 2 columns named "id". Give them different names with AS.'];
        yield 'two columns for a property' => [[...$row, 'createdAt' => null], 'both the columns "created_at" and "createdAt" correspond to ' . UserRow::class . '::$createdAt.'];
        yield 'NULL to a non-nullable property' => [[...$row, 'name' => null], 'Cannot map the column "name" to ' . UserRow::class . '::$name: the value is NULL, but the property is not nullable.'];
        yield 'conversion failure' => [[...$row, 'id' => '12abc'], 'Cannot map the column "id" to ' . UserRow::class . "::\$id: '12abc' cannot be converted to int"];
        yield 'case-sensitive column name' => [[...$row, 'usercode' => 'x', 'UserCode' => null], 'Cannot map the column "UserCode" to ' . UserRow::class . '::$code: the value is NULL'];
    }

    /**
     * 結果がデータクラスに合わない場合は、ResultMappingException とする。
     *
     * @param array<array-key, mixed> $row 行
     * @param string $message メッセージに含まれる文字列
     */
    #[DataProvider('resultErrorProvider')]
    public function testResultError(array $row, string $message): void
    {
        try {
            new Hydrator()->all(UserRow::class, [$row], self::context());
            self::fail('ResultMappingException was not thrown.');
        } catch (ResultMappingException $e) {
            self::assertStringContainsString($message, $e->getMessage());
        }
    }

    /**
     * 変換の失敗は、元の ConversionFailure を previous に持つ。
     */
    public function testConversionFailurePrevious(): void
    {
        try {
            new Hydrator()->all(UserRow::class, [[...self::userRow(), 'day' => '2026-12-10']], self::context());
            self::fail('ResultMappingException was not thrown.');
        } catch (ResultMappingException $e) {
            self::assertInstanceOf(\ExplicitSql\Internal\Types\ConversionFailure::class, $e->getPrevious());
        }
    }

    /**
     * 変換クラスがプロパティの型に合わない値を返した場合は、PHP の TypeError のまま伝える。
     */
    public function testTypeErrorIsNotWrapped(): void
    {
        self::assertThrows(\TypeError::class, 'Cannot assign string to property ' . Fixtures\CastTypeMismatchRow::class . '::$value of type int', static fn() => new Hydrator()->all(Fixtures\CastTypeMismatchRow::class, [['value' => 'a']], self::context()));
    }

    /**
     * 埋め込みは、接頭辞を付けたカラムから設定する。#[Column] の名前にも接頭辞を付ける。
     */
    public function testEmbedded(): void
    {
        $row = ['id' => 1, 'postal_code' => '100-0001', 'pref' => 'Tokyo', 'shipping_postal_code' => '530-0001', 'shipping_pref' => null];
        $order = new Hydrator()->all(OrderRow::class, [$row], self::context())[0];

        self::assertSame('100-0001', $order->address->postalCode);
        self::assertSame('Tokyo', $order->address->prefecture);
        self::assertSame('530-0001', $order->shippingAddress?->postalCode);
        self::assertNull($order->shippingAddress?->prefecture);
    }

    /**
     * nullable の埋め込みは、対応するカラムがすべて NULL なら null にする。一部だけが NULL なら、通常の規則で変換する。
     */
    public function testNullableEmbedded(): void
    {
        $row = ['id' => 1, 'postal_code' => '100-0001', 'pref' => null, 'shipping_postal_code' => null, 'shipping_pref' => null];
        self::assertNull(new Hydrator()->all(OrderRow::class, [$row], self::context())[0]->shippingAddress);

        self::assertThrows(ResultMappingException::class, 'Cannot map the column "shipping_postal_code" to ' . Fixtures\Address::class . '::$postalCode: the value is NULL', static fn() => new Hydrator()->all(OrderRow::class, [[...$row, 'shipping_pref' => 'Osaka']], self::context()));
    }

    /**
     * nullable でない埋め込みは、カラムがすべて NULL でも、通常の規則で変換する。
     */
    public function testNonNullableEmbeddedWithNulls(): void
    {
        self::assertThrows(ResultMappingException::class, 'the value is NULL, but the property is not nullable.', static fn() => new Hydrator()->all(OrderRow::class, [['id' => 1, 'postal_code' => null, 'pref' => null, 'shipping_postal_code' => null, 'shipping_pref' => null]], self::context()));
    }

    /**
     * 埋め込みのカラムが足りない場合は、接頭辞を含めた例をメッセージに示す。
     */
    public function testEmbeddedMissingColumn(): void
    {
        self::assertThrows(ResultMappingException::class, Fixtures\Address::class . '::$postalCode (a column that starts with "shipping_" and whose rest converts to "postalCode" (e.g. "shipping_postal_code"))', static fn() => new Hydrator()->all(OrderRow::class, [['id' => 1, 'postal_code' => 'a', 'pref' => null, 'shipping_pref' => null]], self::context()));
    }

    /**
     * 構造だけでは判定できない重なり(1つのカラムが2つのプロパティに対応する)は、結果のカラムを見たときに例外とする。
     */
    public function testAmbiguousColumn(): void
    {
        self::assertThrows(ResultMappingException::class, 'the column "shipping_postal_code" corresponds to more than one property', static fn() => new Hydrator()->all(Fixtures\Invalid\AmbiguousRow::class, [['shipping_postal_code' => 'a', 'shipping_pref' => null]], self::context()));
    }

    /**
     * 親クラスの private プロパティと、トレイトのプロパティも設定する。
     */
    public function testInheritance(): void
    {
        $child = new Hydrator()->all(Fixtures\ChildRow::class, [['id' => 1, 'note' => 's', 'created_by' => 'admin']], self::context())[0];

        self::assertSame(1, $child->id);
        self::assertSame('s', $child->note());
        self::assertSame('admin', $child->createdBy);
    }

    /**
     * 値の設定は set フックを通す。set フックを持つ仮想プロパティも対象とする。
     */
    public function testHooks(): void
    {
        $row = new Hydrator()->all(Fixtures\HookedRow::class, [['email' => 'A@X.COM', 'full_name' => 'Yamada Taro']], self::context())[0];

        self::assertSame('a@x.com', $row->email);
        self::assertSame('Yamada', $row->familyName);
    }

    /**
     * データクラスの定義の誤りと、メッセージに含まれる文字列。
     *
     * @return iterable<string, array{class-string, string}> データクラスと、メッセージに含まれる文字列
     */
    public static function definitionErrorProvider(): iterable
    {
        $invalid = 'ExplicitSql\Tests\Internal\Hydration\Fixtures\Invalid\\';
        $address = Fixtures\Address::class;

        yield 'no type' => [$invalid . 'NoTypeRow', '::$value has no type declaration. Declare a type (use mixed to accept any value).'];
        yield 'union type' => [$invalid . 'UnionRow', '::$value has the type string|int. Union and intersection types are not supported.'];
        yield 'array without #[Json]' => [$invalid . 'ArrayRow', '::$values: array requires #[Json].'];
        yield '#[Ignore] with #[Column]' => [$invalid . 'IgnoreWithColumnRow', '#[Ignore] cannot be combined with other attributes (#[ExplicitSql\Attributes\Ignore], #[ExplicitSql\Attributes\Column]).'];
        yield '#[Embedded] with #[Column]' => [$invalid . 'EmbeddedWithColumnRow', '#[Embedded] cannot be combined with #[Column]. Use the prefix of #[Embedded] instead.'];
        yield 'two conversions' => [$invalid . 'TwoConversionsRow', 'only one of #[Json], #[JsonListOf], #[Cast], #[Format] and #[Embedded] can be specified'];
        yield 'embedded cycle' => [$invalid . 'CycleRow', '#[Embedded] classes embed each other in a cycle: ' . $invalid . 'CycleRow -> ' . $invalid . 'CycleInner -> ' . $invalid . 'CycleRow.'];
        yield 'duplicate #[Column]' => [$invalid . 'DuplicateColumnRow', '::$first and ' . $invalid . 'DuplicateColumnRow::$second are both mapped to the column "x".'];
        yield 'duplicate embedded' => [$invalid . 'DuplicateEmbeddedRow', $address . '::$postalCode and ' . $address . '::$postalCode are both mapped to a column whose name converts to "postalCode"'];
        yield '#[Json] with int' => [$invalid . 'JsonIntRow', '#[Json] requires an array type or a data class, but the type is int.'];
        yield '#[JsonListOf] with a class type' => [$invalid . 'JsonListOnClassRow', '#[JsonListOf] requires an array type, but the type is ' . $address . '.'];
        yield '#[Json] with an argument' => [$invalid . 'JsonWithArgumentRow', '::$addresses: #[Json] takes no arguments. For a list of data classes, use #[JsonListOf(PostRow::class)].'];
        yield '#[Format] with int' => [$invalid . 'FormatIntRow', '#[Format] requires a date-time type, but the type is int.'];
        yield 'pure enum' => [$invalid . 'PureEnumRow', 'is an enum without values. Only backed enums are supported.'];
        yield 'unsupported class' => [$invalid . 'ObjectRow', 'the type stdClass is not supported. Implement ExplicitSql\DatabaseValue in the class, or use #[Cast] to convert it.'];
        yield '#[Embedded] with int' => [$invalid . 'EmbeddedScalarRow', '#[Embedded] requires a class type, but the type is int.'];
        yield 'private property name' => [Fixtures\CollidingChildRow::class, 'the private property ' . Fixtures\ParentRow::class . '::$note has the same name as ' . Fixtures\CollidingChildRow::class . '::$note.'];
        yield 'abstract class' => [Fixtures\ParentRow::class, 'cannot be instantiated.'];
        yield 'enum' => [IntStatus::class, 'cannot be instantiated.'];
        yield 'missing class' => ['App\Missing', 'Invalid data class App\Missing: the class App\Missing does not exist.'];
    }

    /**
     * データクラスの定義の誤りは、DataClassDefinitionException とする。
     *
     * @param class-string $class データクラス
     * @param string $message メッセージに含まれる文字列
     */
    #[DataProvider('definitionErrorProvider')]
    public function testDefinitionError(string $class, string $message): void
    {
        try {
            new Hydrator()->all($class, [], self::context());
            self::fail('DataClassDefinitionException was not thrown.');
        } catch (DataClassDefinitionException $e) {
            self::assertStringContainsString($message, $e->getMessage());
            self::assertStringStartsWith('Invalid data class ' . $class . ': ', $e->getMessage());
        }
    }

    /**
     * 型の文字列と、値と、変換した値。
     *
     * @return iterable<string, array{string, mixed, mixed}> 型の文字列、値、変換した値
     */
    public static function valueProvider(): iterable
    {
        yield 'int' => ['int', '42', 42];
        yield '?int' => ['?int', null, null];
        yield 'int|null' => ['int|null', null, null];
        yield 'null|int' => ['null|int', '1', 1];
        yield 'spaces' => [' int | null ', '1', 1];
        yield 'upper case' => ['INT', '1', 1];
        yield 'mixed' => ['mixed', null, null];
        yield 'string' => ['string', 5, '5'];
        yield 'class' => [IntStatus::class, 1, IntStatus::Active];
        yield 'leading backslash' => ['?\\' . IntStatus::class, 0, IntStatus::Inactive];
        yield 'class name case' => ['datetimeimmutable', '2026-12-10 10:00:00', new \DateTimeImmutable('2026-12-10 10:00:00', new \DateTimeZone('Asia/Tokyo'))];
    }

    /**
     * fetchValue / fetchColumn の値は、型の文字列で指定した型に変換する。
     *
     * @param string $type 型の文字列
     * @param mixed $value 値
     * @param mixed $expected 変換した値
     */
    #[DataProvider('valueProvider')]
    public function testValue(string $type, mixed $value, mixed $expected): void
    {
        /** @var mixed $actual 変換した値 */
        $actual = new Hydrator()->value($type, $value, self::context());

        if ($expected instanceof \DateTimeImmutable) {
            self::assertEquals($expected, $actual);
        } else {
            self::assertSame($expected, $actual);
        }
    }

    /**
     * 誤った型の文字列と、メッセージに含まれる文字列。
     *
     * @return iterable<string, array{string, string}> 型の文字列と、メッセージに含まれる文字列
     */
    public static function invalidTypeProvider(): iterable
    {
        yield 'union' => ['int|string', "Invalid result type 'int|string': specify exactly one type besides null."];
        yield '? with |' => ['?int|null', '? cannot be combined with |.'];
        yield 'only null' => ['null', 'specify exactly one type besides null.'];
        yield '?mixed' => ['?mixed', 'mixed cannot be nullable'];
        yield 'empty' => ['', "'' is not a type name."];
        yield 'array syntax' => ['int[]', "'int[]' is not a type name."];
        yield 'array' => ['array', 'array requires #[Json].'];
        yield 'missing class' => ['App\Missing', 'the type App\Missing does not exist.'];
        yield 'unsupported builtin' => ['object', 'the type object is not supported.'];
    }

    /**
     * 誤った型の文字列は、DataClassDefinitionException とする。
     *
     * @param string $type 型の文字列
     * @param string $message メッセージに含まれる文字列
     */
    #[DataProvider('invalidTypeProvider')]
    public function testInvalidType(string $type, string $message): void
    {
        try {
            new Hydrator()->value($type, 1, self::context());
            self::fail('DataClassDefinitionException was not thrown.');
        } catch (DataClassDefinitionException $e) {
            self::assertStringContainsString($message, $e->getMessage());
        }
    }

    /**
     * 値の誤りと、メッセージに含まれる文字列。
     *
     * @return iterable<string, array{string, mixed, string}> 型の文字列、値、メッセージに含まれる文字列
     */
    public static function valueErrorProvider(): iterable
    {
        yield 'NULL' => ['int', null, "Cannot convert the result to 'int': the value is NULL, but the type is not nullable. Use '?int' to allow NULL."];
        yield 'duplicate columns' => ['int', [1, 2], 'the result has 2 columns with the same name.'];
        yield 'conversion failure' => ['int', '1.5', "Cannot convert the result to 'int': '1.5' cannot be converted to int"];
    }

    /**
     * 値を変換できない場合は、ResultMappingException とする。
     *
     * @param string $type 型の文字列
     * @param mixed $value 値
     * @param string $message メッセージに含まれる文字列
     */
    #[DataProvider('valueErrorProvider')]
    public function testValueError(string $type, mixed $value, string $message): void
    {
        try {
            new Hydrator()->value($type, $value, self::context());
            self::fail('ResultMappingException was not thrown.');
        } catch (ResultMappingException $e) {
            self::assertStringContainsString($message, $e->getMessage());
        }
    }

    /**
     * 処理が指定の例外を投げ、メッセージに指定の文字列を含むことを確かめる。
     *
     * @param class-string<\Throwable> $class 例外のクラス
     * @param string $message メッセージに含まれる文字列
     * @param \Closure(): mixed $callback 処理
     */
    private static function assertThrows(string $class, string $message, \Closure $callback): void
    {
        try {
            $callback();
            self::fail($class . ' was not thrown.');
        } catch (\Throwable $e) {
            self::assertInstanceOf($class, $e);
            self::assertStringContainsString($message, $e->getMessage());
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
     * UserRow に変換できる行を作る。
     *
     * @return array<string, mixed> 行
     */
    private static function userRow(): array
    {
        return [
            'id' => 1,
            'name' => 'Alice',
            'created_at' => '2026-12-10 10:00:00',
            'UserCode' => 'U001',
            'tags' => '["a","b"]',
            'upper' => 'abc',
            'day' => '20261210',
        ];
    }
}
