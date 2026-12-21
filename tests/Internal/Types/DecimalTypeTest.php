<?php

declare(strict_types=1);

namespace ExplicitSql\Tests\Internal\Types;

use ExplicitSql\Internal\Types\DecimalType;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * `BcMath\Number` の変換(requirements.md 4.2「DECIMAL」)。
 */
final class DecimalTypeTest extends TypeTestCase
{
    /**
     * `BcMath\Number` が受け入れる値。
     *
     * @return iterable<string, array{mixed, string}> DB の値と、変換した値を文字列にしたもの
     */
    public static function decimalProvider(): iterable
    {
        yield 'int' => [42, '42'];
        yield 'decimal' => ['12.50', '12.50'];
        yield 'negative' => ['-1', '-1'];
        yield 'leading dot' => ['.5', '0.5'];
        yield 'many digits' => ['12345678901234567890.123456789', '12345678901234567890.123456789'];
    }

    /**
     * int と10進数の表記の文字列を受け入れる。
     *
     * @param mixed $value DB の値
     * @param string $expected 変換した値を文字列にしたもの
     */
    #[DataProvider('decimalProvider')]
    public function testFromDatabase(mixed $value, string $expected): void
    {
        $number = new DecimalType()->fromDatabase($value, self::context());

        self::assertSame($expected, (string) $number);
    }

    /**
     * `BcMath\Number` が受け入れない値。
     *
     * @return iterable<string, array{mixed}> DB の値
     */
    public static function decimalErrorProvider(): iterable
    {
        yield 'empty' => [''];
        yield 'dot only' => ['.'];
        yield 'sign only' => ['-'];
        yield 'exponent' => ['1e5'];
        yield 'whitespace' => [' 1'];
        yield 'letters' => ['abc'];
        yield 'bool' => [true];
    }

    /**
     * float と、10進数の表記でない文字列は ConversionFailure にする。
     *
     * @param mixed $value DB の値
     */
    #[DataProvider('decimalErrorProvider')]
    public function testFromDatabaseErrors(mixed $value): void
    {
        self::assertFromDatabaseFails(new DecimalType(), $value, 'cannot be converted to BcMath\Number: it is not a decimal number.');
    }

    /**
     * float は、精度が失われている可能性があるため ConversionFailure にする(JSON の中の小数は float になる)。
     */
    public function testFromDatabaseFloat(): void
    {
        self::assertFromDatabaseFails(new DecimalType(), 1.5, '1.5 cannot be converted to BcMath\Number: it is a float, which may have lost precision. In JSON, output the number as a string (e.g. price::text).');
    }

    /**
     * 書き込みは文字列にする。
     */
    public function testToDatabase(): void
    {
        self::assertSame('12.50', new DecimalType()->toDatabase(new \BcMath\Number('12.50'), self::context()));
    }
}
