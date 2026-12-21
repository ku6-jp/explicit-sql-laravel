<?php

declare(strict_types=1);

namespace ExplicitSql\Tests\Internal\Types;

use ExplicitSql\Internal\Types\BoolType;
use ExplicitSql\Internal\Types\FloatType;
use ExplicitSql\Internal\Types\IntType;
use ExplicitSql\Internal\Types\MixedType;
use ExplicitSql\Internal\Types\StringType;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * プリミティブ型と mixed の変換(requirements.md 4.2「プリミティブ型」)。
 */
final class PrimitiveTypesTest extends TypeTestCase
{
    /**
     * int が受け入れる値。
     *
     * @return iterable<string, array{mixed, int}> DB の値と、変換した値
     */
    public static function intProvider(): iterable
    {
        yield 'int' => [42, 42];
        yield 'integer string' => ['42', 42];
        yield 'negative' => ['-1', -1];
        yield 'zero' => ['0', 0];
        yield 'max' => [(string) PHP_INT_MAX, PHP_INT_MAX];
        yield 'min' => [(string) PHP_INT_MIN, PHP_INT_MIN];
    }

    /**
     * int は、int と整数の形式の文字列を受け入れる。
     *
     * @param mixed $value DB の値
     * @param int $expected 変換した値
     */
    #[DataProvider('intProvider')]
    public function testInt(mixed $value, int $expected): void
    {
        self::assertSame($expected, new IntType()->fromDatabase($value, self::context()));
    }

    /**
     * int が受け入れない値。
     *
     * @return iterable<string, array{mixed, string}> DB の値と、メッセージに含まれる文字列
     */
    public static function intErrorProvider(): iterable
    {
        yield 'trailing letters' => ['12abc', "'12abc' cannot be converted to int: it is not an integer."];
        yield 'decimal string' => ['1.5', 'not an integer'];
        yield 'float' => [1.5, '1.5 cannot be converted to int'];
        yield 'whole float' => [2.0, '2.0 cannot be converted to int'];
        yield 'bool' => [true, 'true cannot be converted to int'];
        yield 'leading zero' => ['007', 'not an integer'];
        yield 'plus sign' => ['+1', 'not an integer'];
        yield 'negative zero' => ['-0', 'not an integer'];
        yield 'whitespace' => [' 1', 'not an integer'];
        yield 'empty' => ['', 'not an integer'];
        yield 'over max' => ['9223372036854775808', 'out of the int range'];
        yield 'under min' => ['-9223372036854775809', 'out of the int range'];
    }

    /**
     * int に変換できない値は ConversionFailure にする。
     *
     * @param mixed $value DB の値
     * @param string $message メッセージに含まれる文字列
     */
    #[DataProvider('intErrorProvider')]
    public function testIntErrors(mixed $value, string $message): void
    {
        self::assertFromDatabaseFails(new IntType(), $value, $message);
    }

    /**
     * float は、float、int、数値の形式の文字列を受け入れる。
     */
    public function testFloat(): void
    {
        $type = new FloatType();

        self::assertSame(1.5, $type->fromDatabase(1.5, self::context()));
        self::assertSame(2.0, $type->fromDatabase(2, self::context()));
        self::assertSame(12.5, $type->fromDatabase('12.50', self::context()));
        self::assertSame(100_000.0, $type->fromDatabase('1e5', self::context()));
    }

    /**
     * float に変換できない値は ConversionFailure にする。
     */
    public function testFloatErrors(): void
    {
        $type = new FloatType();

        self::assertFromDatabaseFails($type, 'abc', "'abc' cannot be converted to float: it is not a number.");
        self::assertFromDatabaseFails($type, true, 'true cannot be converted to float');
        self::assertFromDatabaseFails($type, ' 1', 'not a number');
        self::assertFromDatabaseFails($type, '1 ', 'not a number');
        self::assertFromDatabaseFails($type, '1e400', 'not a number');
    }

    /**
     * カラムの無限大と NaN(PostgreSQL の Infinity など)は受け付け、JSON の中の無限大(範囲を超えた数)は例外とする。
     */
    public function testFloatNonFinite(): void
    {
        $type = new FloatType();
        $json = new \ExplicitSql\Internal\Types\Context(\ExplicitSql\Internal\Types\Context::JSON_DRIVER, new \DateTimeZone('UTC'));

        self::assertSame(INF, $type->fromDatabase(INF, self::context()));
        self::assertNan($type->fromDatabase(NAN, self::context()));
        self::assertSame(1.5, $type->fromDatabase(1.5, $json));

        try {
            $type->fromDatabase(-INF, $json);
            self::fail('ConversionFailure was not thrown.');
        } catch (\ExplicitSql\Internal\Types\ConversionFailure $e) {
            self::assertSame('-INF cannot be converted to float: the number in JSON is out of the float range.', $e->getMessage());
        }
    }

    /**
     * float の書き込みは、値を正確に表す最短の数字の並びで、指数表記を使わない文字列にする。
     */
    public function testFloatToDatabase(): void
    {
        $type = new FloatType();

        self::assertSame('0.30000000000000004', $type->toDatabase(0.1 + 0.2, self::context()));
        self::assertSame('1.5', $type->toDatabase(1.5, self::context()));
        self::assertSame('100.0', $type->toDatabase(100.0, self::context()));
        self::assertSame('10000000000000000000000000', $type->toDatabase(1e25, self::context()));
        self::assertSame('0.0000001', $type->toDatabase(1e-7, self::context()));
        self::assertSame('-0.0000001', $type->toDatabase(-1e-7, self::context()));
        self::assertSame('123456789012345680', $type->toDatabase(123_456_789_012_345_680.0, self::context()));
        self::assertSame('0.000015', $type->toDatabase(1.5e-5, self::context()));
    }

    /**
     * float の書き込みは、php.ini の serialize_precision に左右されず、設定を元に戻す。
     */
    public function testFloatToDatabaseIgnoresSerializePrecision(): void
    {
        $original = ini_get('serialize_precision');
        // 精度が落ちる設定にしても、結果が変わらないことを確かめる
        // @mago-expect lint:no-ini-set
        ini_set('serialize_precision', '5');
        try {
            self::assertSame('0.30000000000000004', new FloatType()->toDatabase(0.1 + 0.2, self::context()));
            self::assertSame('5', ini_get('serialize_precision'));
        } finally {
            // テストで変えた設定を元に戻す
            // @mago-expect lint:no-ini-set
            ini_set('serialize_precision', (string) $original);
        }
    }

    /**
     * 無限大と NaN は書き込めない。
     */
    public function testFloatToDatabaseErrors(): void
    {
        self::assertToDatabaseFails(new FloatType(), INF, 'INF cannot be bound: infinity and NaN are not supported.');
        self::assertToDatabaseFails(new FloatType(), NAN, 'NAN cannot be bound');
    }

    /**
     * string は、string と int を受け入れる。
     */
    public function testString(): void
    {
        $type = new StringType();

        self::assertSame('abc', $type->fromDatabase('abc', self::context()));
        self::assertSame('42', $type->fromDatabase(42, self::context()));
    }

    /**
     * float と bool は string に変換しない。
     */
    public function testStringErrors(): void
    {
        self::assertFromDatabaseFails(new StringType(), 1.5, '1.5 cannot be converted to string.');
        self::assertFromDatabaseFails(new StringType(), false, 'false cannot be converted to string.');
    }

    /**
     * bool が受け入れる値。
     *
     * @return iterable<string, array{mixed, bool}> DB の値と、変換した値
     */
    public static function boolProvider(): iterable
    {
        yield 'true' => [true, true];
        yield 'false' => [false, false];
        yield 'int 1' => [1, true];
        yield 'int 0' => [0, false];
        yield "'1'" => ['1', true];
        yield "'0'" => ['0', false];
        yield "'t'" => ['t', true];
        yield "'f'" => ['f', false];
        yield "'true'" => ['true', true];
        yield "'false'" => ['false', false];
    }

    /**
     * bool は、決めた値だけを受け入れる。
     *
     * @param mixed $value DB の値
     * @param bool $expected 変換した値
     */
    #[DataProvider('boolProvider')]
    public function testBool(mixed $value, bool $expected): void
    {
        self::assertSame($expected, new BoolType()->fromDatabase($value, self::context()));
    }

    /**
     * 決めた値以外は bool に変換しない。
     */
    public function testBoolErrors(): void
    {
        $type = new BoolType();

        self::assertFromDatabaseFails($type, 2, "2 cannot be converted to bool: only 1, 0, '1', '0', 't', 'f', 'true' and 'false' are accepted.");
        self::assertFromDatabaseFails($type, 'yes', "'yes' cannot be converted to bool");
        self::assertFromDatabaseFails($type, 'TRUE', "'TRUE' cannot be converted to bool");
        self::assertFromDatabaseFails($type, 1.0, '1.0 cannot be converted to bool');
    }

    /**
     * int、string、bool の書き込みは、そのまま渡す。
     */
    public function testToDatabaseAsIs(): void
    {
        self::assertSame(42, new IntType()->toDatabase(42, self::context()));
        self::assertSame('abc', new StringType()->toDatabase('abc', self::context()));
        self::assertTrue(new BoolType()->toDatabase(true, self::context()));
    }

    /**
     * 書き込みで、対象でない型の値を渡されたら、ライブラリの不具合として扱う(値の実際の型で TypeHandler を選ぶため)。
     */
    public function testToDatabaseWithWrongType(): void
    {
        $this->expectException(\ExplicitSql\Exceptions\InternalErrorException::class);
        new IntType()->toDatabase('1', self::context());
    }

    /**
     * mixed は、読み込みで変換せずにそのまま返し、書き込みでは使わない。
     */
    public function testMixed(): void
    {
        $value = ['a' => 1];
        self::assertSame($value, new MixedType()->fromDatabase($value, self::context()));

        $this->expectException(\ExplicitSql\Exceptions\InternalErrorException::class);
        new MixedType()->toDatabase(1, self::context());
    }
}
