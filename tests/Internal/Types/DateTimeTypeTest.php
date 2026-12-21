<?php

declare(strict_types=1);

namespace ExplicitSql\Tests\Internal\Types;

use ExplicitSql\Internal\Types\Context;
use ExplicitSql\Internal\Types\DateTimeType;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * 日時のクラスの変換(requirements.md 4.2「日時」「逆方向の変換」)。
 *
 * 読み込みの値は、各 DB が実際に返した文字列である(2026-12-18 に確認。requirements.md 4.2「前提: DB から返る値の型」)。
 */
final class DateTimeTypeTest extends TypeTestCase
{
    /**
     * ドライバごとに受け入れる値。
     *
     * @return iterable<string, array{string, string, string}> ドライバ、DB の値、変換した日時(`Y-m-d H:i:s.u P`。アプリケーションのタイムゾーンは Asia/Tokyo)
     */
    public static function acceptedProvider(): iterable
    {
        yield 'pgsql timestamp' => ['pgsql', '2026-12-10 10:00:00', '2026-12-10 10:00:00.000000 +09:00'];
        yield 'pgsql trimmed fraction' => ['pgsql', '2026-12-10 10:00:00.5', '2026-12-10 10:00:00.500000 +09:00'];
        yield 'pgsql 6 digits' => ['pgsql', '2026-12-10 10:00:00.123456', '2026-12-10 10:00:00.123456 +09:00'];
        yield 'pgsql timestamptz' => ['pgsql', '2026-12-10 10:00:00.12+09', '2026-12-10 10:00:00.120000 +09:00'];
        yield 'pgsql timestamptz utc' => ['pgsql', '2026-12-10 01:00:00+00', '2026-12-10 10:00:00.000000 +09:00'];
        yield 'pgsql timestamptz minutes' => ['pgsql', '2026-12-10 10:00:00+05:30', '2026-12-10 13:30:00.000000 +09:00'];
        yield 'mysql datetime' => ['mysql', '2026-12-10 10:00:00', '2026-12-10 10:00:00.000000 +09:00'];
        yield 'mysql datetime(3)' => ['mysql', '2026-12-10 10:00:00.500', '2026-12-10 10:00:00.500000 +09:00'];
        yield 'mariadb datetime(6)' => ['mariadb', '2026-12-10 10:00:00.120000', '2026-12-10 10:00:00.120000 +09:00'];
        yield 'sqlsrv datetime' => ['sqlsrv', '2026-12-10 10:00:00.500', '2026-12-10 10:00:00.500000 +09:00'];
        yield 'sqlsrv datetime2 truncates 7th digit' => ['sqlsrv', '2026-12-10 10:00:00.1234567', '2026-12-10 10:00:00.123456 +09:00'];
        yield 'sqlsrv datetimeoffset' => ['sqlsrv', '2026-12-10 01:00:00.5000000 +00:00', '2026-12-10 10:00:00.500000 +09:00'];
        yield 'sqlsrv datetimeoffset(0)' => ['sqlsrv', '2026-12-10 10:00:00 -05:30', '2026-12-11 00:30:00.000000 +09:00'];
        yield 'sqlite' => ['sqlite', '2026-12-10 10:00:00.123', '2026-12-10 10:00:00.123000 +09:00'];
    }

    /**
     * ドライバごとの書式の値を、アプリケーションのタイムゾーンの日時に変換する。
     *
     * @param string $driver ドライバ名
     * @param string $value DB の値
     * @param string $expected 変換した日時
     */
    #[DataProvider('acceptedProvider')]
    public function testAccepted(string $driver, string $value, string $expected): void
    {
        $dateTime = new DateTimeType(\DateTimeImmutable::class)->fromDatabase($value, self::contextFor($driver));

        self::assertSame($expected, $dateTime->format('Y-m-d H:i:s.u P'));
        self::assertSame('Asia/Tokyo', $dateTime->getTimezone()->getName());
    }

    /**
     * ドライバごとに受け入れない値。
     *
     * @return iterable<string, array{string, mixed, string}> ドライバ、DB の値、メッセージに含まれる文字列
     */
    public static function rejectedProvider(): iterable
    {
        $invalid = 'is not a valid date and time in the format returned by the database.';
        yield 'pgsql trailing zero' => ['pgsql', '2026-12-10 10:00:00.50', $invalid];
        yield 'pgsql 7 digits' => ['pgsql', '2026-12-10 10:00:00.1234567', $invalid];
        yield 'pgsql offset with space' => ['pgsql', '2026-12-10 10:00:00 +09:00', $invalid];
        yield 'pgsql offset seconds' => ['pgsql', '2026-12-10 10:00:00+09:18:59', $invalid];
        yield 'pgsql DateStyle SQL' => ['pgsql', '12/10/2026 10:00:00', $invalid];
        yield 'pgsql BC' => ['pgsql', '2026-12-10 10:00:00 BC', $invalid];
        yield 'mysql offset' => ['mysql', '2026-12-10 10:00:00+09', $invalid];
        yield 'mysql 7 digits' => ['mysql', '2026-12-10 10:00:00.1234567', $invalid];
        yield 'mysql zero date' => ['mysql', '0000-00-00 00:00:00', $invalid];
        yield 'sqlsrv offset without space' => ['sqlsrv', '2026-12-10 10:00:00+09:00', $invalid];
        yield 'sqlsrv 8 digits' => ['sqlsrv', '2026-12-10 10:00:00.12345678', $invalid];
        yield 'sqlite offset' => ['sqlite', '2026-12-10 10:00:00+09:00', $invalid];
        yield 'sqlite iso T' => ['sqlite', '2026-12-10T10:00:00', $invalid];
        yield 'invalid date' => ['pgsql', '2026-02-30 10:00:00', $invalid];
        yield 'invalid time' => ['pgsql', '2026-12-10 25:00:00', $invalid];
        yield 'single digit month' => ['pgsql', '2026-1-10 10:00:00', $invalid];
        yield 'empty fraction' => ['pgsql', '2026-12-10 10:00:00.', $invalid];
        yield 'relative' => ['pgsql', 'tomorrow', $invalid];
        yield 'date only' => ['pgsql', '2026-12-10', "is a date without a time. Use Brick\\DateTime\\LocalDate for a date column, or specify #[Format('Y-m-d')]."];
        yield 'not a string' => ['pgsql', 1_765_328_400, 'cannot be converted to a date and time: it is not a string.'];
        yield 'unknown driver' => ['oracle', '2026-12-10 10:00:00.5', 'Reading date and time values is not supported for the database driver "oracle".'];
    }

    /**
     * ドライバの書式に合わない値と、存在しない日時は ConversionFailure にする。
     *
     * @param string $driver ドライバ名
     * @param mixed $value DB の値
     * @param string $message メッセージに含まれる文字列
     */
    #[DataProvider('rejectedProvider')]
    public function testRejected(string $driver, mixed $value, string $message): void
    {
        try {
            new DateTimeType(\DateTimeImmutable::class)->fromDatabase($value, self::contextFor($driver));
            self::fail('ConversionFailure was not thrown.');
        } catch (\ExplicitSql\Internal\Types\ConversionFailure $e) {
            self::assertStringContainsString($message, $e->getMessage());
        }
    }

    /**
     * 変換先のクラスごとに、そのクラスのインスタンスを返す。値ごとに新しいインスタンスを作る。
     */
    public function testClasses(): void
    {
        foreach (DateTimeType::CLASSES as $class) {
            $type = new DateTimeType($class);
            $first = $type->fromDatabase('2026-12-10 10:00:00', self::context());
            $second = $type->fromDatabase('2026-12-10 10:00:00', self::context());

            self::assertInstanceOf($class, $first);
            self::assertNotSame($first, $second);
            self::assertSame('2026-12-10 10:00:00 +09:00', $first->format('Y-m-d H:i:s P'));
        }

        self::assertSame(\DateTimeImmutable::class, new DateTimeType(\DateTimeInterface::class)->fromDatabase('2026-12-10 10:00:00', self::context())::class);
    }

    /**
     * 書式を指定した場合は、その書式だけを受け入れる。オフセットを読む書式なら、アプリケーションのタイムゾーンに変換する。
     */
    public function testFormat(): void
    {
        self::assertSame(
            '2026-12-10 00:00:00',
            new DateTimeType(\DateTimeImmutable::class, 'Y-m-d')
                ->fromDatabase('2026-12-10', self::context())
                ->format('Y-m-d H:i:s'),
        );
        self::assertSame(
            '2026-12-10 00:00:00',
            new DateTimeType(\DateTimeImmutable::class, 'Ymd')
                ->fromDatabase('20261210', self::context())
                ->format('Y-m-d H:i:s'),
        );
        self::assertSame(
            '2026-12-10 10:00:00 +09:00',
            new DateTimeType(\DateTimeImmutable::class, 'Y-m-d\TH:i:sP')
                ->fromDatabase('2026-12-10T01:00:00+00:00', self::context())
                ->format('Y-m-d H:i:s P'),
        );

        self::assertFromDatabaseFails(new DateTimeType(\DateTimeImmutable::class, 'Y-m-d'), '2026-12-10 10:00:00', "'2026-12-10 10:00:00' does not match the format 'Y-m-d' or is not a valid date and time.");
        self::assertFromDatabaseFails(new DateTimeType(\DateTimeImmutable::class, 'Y-m-d'), '2026-02-30', 'does not match the format');
    }

    /**
     * 書き込みは、アプリケーションのタイムゾーンに変換し、オフセットなしの `Y-m-d H:i:s`(小数秒なし)にする。
     */
    public function testToDatabase(): void
    {
        $type = new DateTimeType(\DateTimeImmutable::class);

        self::assertSame('2026-12-10 10:00:00', $type->toDatabase(new \DateTimeImmutable('2026-12-10 01:00:00.5', new \DateTimeZone('UTC')), self::context()));
        self::assertSame('2026-12-10 10:00:00', $type->toDatabase(new \Carbon\CarbonImmutable('2026-12-10 10:00:00', 'Asia/Tokyo'), self::context()));
        self::assertSame('2026-12-10 10:00:00.500000', new DateTimeType(\DateTimeImmutable::class, 'Y-m-d H:i:s.u')->toDatabase(new \DateTimeImmutable('2026-12-10 10:00:00.5', new \DateTimeZone('Asia/Tokyo')), self::context()));
    }

    /**
     * 可変の日時を書き込んでも、元のオブジェクトのタイムゾーンは変わらない。
     */
    public function testToDatabaseKeepsMutableValue(): void
    {
        $value = new \DateTime('2026-12-10 01:00:00', new \DateTimeZone('UTC'));

        self::assertSame('2026-12-10 10:00:00', new DateTimeType(\DateTime::class)->toDatabase($value, self::context()));
        self::assertSame('UTC', $value->getTimezone()->getName());
    }

    /**
     * ドライバを指定して、接続ごとの情報を作る。
     *
     * @param string $driver ドライバ名
     *
     * @return Context 接続ごとの情報(アプリケーションのタイムゾーンは Asia/Tokyo)
     */
    private static function contextFor(string $driver): Context
    {
        return new Context($driver, new \DateTimeZone('Asia/Tokyo'));
    }
}
