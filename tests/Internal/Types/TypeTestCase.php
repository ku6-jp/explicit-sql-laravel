<?php

declare(strict_types=1);

namespace ExplicitSql\Tests\Internal\Types;

use ExplicitSql\Internal\Types\Context;
use ExplicitSql\Internal\Types\ConversionFailure;
use ExplicitSql\Internal\Types\TypeHandler;

/**
 * TypeHandler のテストの共通の処理。
 */
abstract class TypeTestCase extends \PHPUnit\Framework\TestCase
{
    /**
     * テストに使う接続ごとの情報を作る。
     *
     * @return Context 接続ごとの情報(PostgreSQL、Asia/Tokyo)
     */
    protected static function context(): Context
    {
        return new Context('pgsql', new \DateTimeZone('Asia/Tokyo'));
    }

    /**
     * 読み込みの変換が ConversionFailure になり、メッセージに指定の文字列を含むことを確かめる。
     *
     * @param TypeHandler $handler 変換に使う TypeHandler
     * @param mixed $value 変換する値
     * @param string $message メッセージに含まれる文字列
     */
    protected static function assertFromDatabaseFails(TypeHandler $handler, mixed $value, string $message): void
    {
        try {
            $handler->fromDatabase($value, self::context());
            self::fail('ConversionFailure was not thrown.');
        } catch (ConversionFailure $e) {
            self::assertStringContainsString($message, $e->getMessage());
        }
    }

    /**
     * 書き込みの変換が ConversionFailure になり、メッセージに指定の文字列を含むことを確かめる。
     *
     * @param TypeHandler $handler 変換に使う TypeHandler
     * @param mixed $value 変換する値
     * @param string $message メッセージに含まれる文字列
     */
    protected static function assertToDatabaseFails(TypeHandler $handler, mixed $value, string $message): void
    {
        try {
            $handler->toDatabase($value, self::context());
            self::fail('ConversionFailure was not thrown.');
        } catch (ConversionFailure $e) {
            self::assertStringContainsString($message, $e->getMessage());
        }
    }
}
