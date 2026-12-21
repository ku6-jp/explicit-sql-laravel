<?php

declare(strict_types=1);

namespace ExplicitSql\Tests\Internal\Types;

use ExplicitSql\Internal\Types\CastType;
use ExplicitSql\Internal\Types\DatabaseValueType;
use ExplicitSql\Internal\Types\ScalarResult;
use ExplicitSql\Tests\Internal\Types\Fixtures\EmailAddress;
use ExplicitSql\Tests\Internal\Types\Fixtures\ReturningCaster;
use ExplicitSql\Tests\Internal\Types\Fixtures\UpperCaster;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * 利用者が定義した変換(requirements.md 4.2「ユーザー定義型」)。
 */
final class UserDefinedTypesTest extends TypeTestCase
{
    /**
     * DatabaseValue を実装した型は、型自身のメソッドで変換する。
     */
    public function testDatabaseValue(): void
    {
        $type = new DatabaseValueType(EmailAddress::class);

        $email = $type->fromDatabase('a@example.com', self::context());
        self::assertInstanceOf(EmailAddress::class, $email);
        self::assertSame('a@example.com', $email->address);
        self::assertSame('b@example.com', $type->toDatabase(new EmailAddress('b@example.com'), self::context()));
    }

    /**
     * 型自身のメソッドが投げた例外は、そのまま伝わる。
     */
    public function testDatabaseValueException(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new DatabaseValueType(EmailAddress::class)->fromDatabase(1, self::context());
    }

    /**
     * 変換クラスで変換する。
     */
    public function testCast(): void
    {
        $type = new CastType(new UpperCaster());

        self::assertSame('ABC', $type->fromDatabase('abc', self::context()));
        self::assertSame('abc', $type->toDatabase('ABC', self::context()));
    }

    /**
     * 利用者の変換が返せる値と、バインドする値。
     *
     * @return iterable<string, array{mixed, int|string|bool|null}> 利用者の変換が返した値と、バインドする値
     */
    public static function returnedValueProvider(): iterable
    {
        yield 'int' => [1, 1];
        yield 'string' => ['a', 'a'];
        yield 'bool' => [true, true];
        yield 'null' => [null, null];
        yield 'float' => [0.1 + 0.2, '0.30000000000000004'];
    }

    /**
     * 利用者の変換が返した値には、その型の書き込みの規則を適用する。
     *
     * @param mixed $returned 利用者の変換が返した値
     * @param int|string|bool|null $expected バインドする値
     */
    #[DataProvider('returnedValueProvider')]
    public function testReturnedValue(mixed $returned, int|string|bool|null $expected): void
    {
        self::assertSame($expected, new CastType(new ReturningCaster())->toDatabase($returned, self::context()));
    }

    /**
     * 利用者の変換が対象外の型を返したら ConversionFailure にする。
     *
     * @param mixed $returned 利用者の変換が返した値
     * @param string $message メッセージに含まれる文字列
     */
    #[DataProvider('returnedValueErrorProvider')]
    public function testReturnedValueErrors(mixed $returned, string $message): void
    {
        try {
            ScalarResult::toDatabase($returned, 'App\Money::toDatabase()');
            self::fail('ConversionFailure was not thrown.');
        } catch (\ExplicitSql\Internal\Types\ConversionFailure $e) {
            self::assertStringContainsString($message, $e->getMessage());
        }
    }

    /**
     * 利用者の変換が返せない値。
     *
     * @return iterable<string, array{mixed, string}> 利用者の変換が返した値と、メッセージに含まれる文字列
     */
    public static function returnedValueErrorProvider(): iterable
    {
        yield 'array' => [['a'], 'App\Money::toDatabase() returned array; it must return int, string, float, bool or null.'];
        yield 'object' => [new \stdClass(), 'returned stdClass'];
        yield 'infinity' => [INF, 'INF cannot be bound'];
    }
}
