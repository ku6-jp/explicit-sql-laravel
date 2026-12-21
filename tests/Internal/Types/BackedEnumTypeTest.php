<?php

declare(strict_types=1);

namespace ExplicitSql\Tests\Internal\Types;

use ExplicitSql\Internal\Types\BackedEnumType;
use ExplicitSql\Tests\Internal\Types\Fixtures\IntStatus;
use ExplicitSql\Tests\Internal\Types\Fixtures\StringStatus;

/**
 * BackedEnum の変換(requirements.md 4.2「BackedEnum」)。
 */
final class BackedEnumTypeTest extends TypeTestCase
{
    /**
     * int を背後の値に持つ enum は、int の規則で変換してから case を探す。
     */
    public function testIntBacked(): void
    {
        $type = new BackedEnumType(IntStatus::class);

        self::assertSame(IntStatus::Active, $type->fromDatabase(1, self::context()));
        self::assertSame(IntStatus::Inactive, $type->fromDatabase('0', self::context()));
    }

    /**
     * string を背後の値に持つ enum は、string の規則で変換してから case を探す。配列のキーで int になる値も探せる。
     */
    public function testStringBacked(): void
    {
        $type = new BackedEnumType(StringStatus::class);

        self::assertSame(StringStatus::Active, $type->fromDatabase('active', self::context()));
        self::assertSame(StringStatus::One, $type->fromDatabase('1', self::context()));
        self::assertSame(StringStatus::One, $type->fromDatabase(1, self::context()));
    }

    /**
     * 該当する case がない値と、背後の値の型の規則で変換できない値は ConversionFailure にする。
     */
    public function testErrors(): void
    {
        self::assertFromDatabaseFails(new BackedEnumType(IntStatus::class), 2, '2 is not a valid value of ' . IntStatus::class . '.');
        self::assertFromDatabaseFails(new BackedEnumType(IntStatus::class), 'active', 'cannot be converted to int');
        self::assertFromDatabaseFails(new BackedEnumType(StringStatus::class), 'Active', "'Active' is not a valid value of");
        self::assertFromDatabaseFails(new BackedEnumType(StringStatus::class), '01', "'01' is not a valid value of");
        self::assertFromDatabaseFails(new BackedEnumType(StringStatus::class), 1.0, 'cannot be converted to string');
    }

    /**
     * 書き込みは ->value をバインドする。
     */
    public function testToDatabase(): void
    {
        self::assertSame(1, new BackedEnumType(IntStatus::class)->toDatabase(IntStatus::Active, self::context()));
        self::assertSame('1', new BackedEnumType(StringStatus::class)->toDatabase(StringStatus::One, self::context()));
    }

    /**
     * 書き込みで、別の enum を渡されたら、ライブラリの不具合として扱う。
     */
    public function testToDatabaseWithWrongEnum(): void
    {
        $this->expectException(\ExplicitSql\Exceptions\InternalErrorException::class);
        new BackedEnumType(IntStatus::class)->toDatabase(StringStatus::Active, self::context());
    }
}
