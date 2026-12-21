<?php

declare(strict_types=1);

namespace ExplicitSql\Tests\Internal\Types;

use ExplicitSql\Internal\Types\JsonType;

/**
 * JSON の変換(requirements.md 4.2「JSON」「逆方向の変換」)。
 */
final class JsonTypeTest extends TypeTestCase
{
    /**
     * JSON の配列とオブジェクトを、配列に変換する。
     */
    public function testFromDatabase(): void
    {
        $type = new JsonType();

        self::assertSame(['a', 'b'], $type->fromDatabase('["a", "b"]', self::context()));
        self::assertSame(['a' => 1, 'b' => ['c' => null]], $type->fromDatabase('{"a": 1, "b": {"c": null}}', self::context()));
    }

    /**
     * int の範囲を超える整数は、精度を失わないように数字の文字列にする。範囲内の整数は int のままとする。
     */
    public function testFromDatabaseBigInt(): void
    {
        self::assertSame(['92233720368547758070', PHP_INT_MAX, 1.5], new JsonType()->fromDatabase('[92233720368547758070, 9223372036854775807, 1.5]', self::context()));
    }

    /**
     * 文字列でない値、JSON として解析できない文字列、配列にならない JSON は ConversionFailure にする。
     */
    public function testFromDatabaseErrors(): void
    {
        $type = new JsonType();

        self::assertFromDatabaseFails($type, 1, '1 cannot be decoded as JSON: it is not a string.');
        self::assertFromDatabaseFails($type, '{a: 1}', "'{a: 1}' is not valid JSON: Syntax error");
        self::assertFromDatabaseFails($type, '"abc"', 'cannot be converted to array: the JSON value is not an array or an object.');
        self::assertFromDatabaseFails($type, '1', 'cannot be converted to array');
    }

    /**
     * JSON の null は null にする(nullable かどうかは呼び出し側が判定する)。
     */
    public function testFromDatabaseNull(): void
    {
        self::assertNull(new JsonType()->fromDatabase('null', self::context()));
        self::assertNull(new JsonType()->fromDatabase(' null ', self::context()));
    }

    /**
     * 書き込みでは、日本語と `/` をエスケープせずに JSON にする。
     */
    public function testToDatabase(): void
    {
        $type = new JsonType();

        self::assertSame('{"name":"山田","url":"https://example.com/a"}', $type->toDatabase(['name' => '山田', 'url' => 'https://example.com/a'], self::context()));
        self::assertSame('[1,2]', $type->toDatabase([1, 2], self::context()));
        self::assertSame('"abc"', $type->toDatabase('abc', self::context()));
    }

    /**
     * JSON にできない値は ConversionFailure にする。
     */
    public function testToDatabaseErrors(): void
    {
        self::assertToDatabaseFails(new JsonType(), ["\xB1\x31"], 'array cannot be encoded as JSON: Malformed UTF-8 characters');
        self::assertToDatabaseFails(new JsonType(), INF, 'INF cannot be encoded as JSON');
    }
}
