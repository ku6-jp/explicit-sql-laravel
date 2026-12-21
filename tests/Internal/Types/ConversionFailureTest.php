<?php

declare(strict_types=1);

namespace ExplicitSql\Tests\Internal\Types;

use ExplicitSql\Internal\Types\ConversionFailure;

/**
 * 変換の失敗を伝える例外。
 */
final class ConversionFailureTest extends \PHPUnit\Framework\TestCase
{
    /**
     * エラーのメッセージ用に値を短く表す。長い文字列は切り詰める。
     */
    public function testDescribe(): void
    {
        self::assertSame("'abc'", ConversionFailure::describe('abc'));
        self::assertSame("'" . str_repeat('あ', 40) . "'...", ConversionFailure::describe(str_repeat('あ', 41)));
        self::assertSame("'" . str_repeat('あ', 40) . "'", ConversionFailure::describe(str_repeat('あ', 40)));
        self::assertSame('1', ConversionFailure::describe(1));
        self::assertSame('1.5', ConversionFailure::describe(1.5));
        self::assertSame('true', ConversionFailure::describe(true));
        self::assertSame('array', ConversionFailure::describe([1]));
        self::assertSame('stdClass', ConversionFailure::describe(new \stdClass()));
    }

    /**
     * このライブラリの例外であることを示す目印を持つ。
     */
    public function testIsExplicitSqlException(): void
    {
        self::assertInstanceOf(\ExplicitSql\Exceptions\ExplicitSqlException::class, new ConversionFailure('x'));
    }
}
