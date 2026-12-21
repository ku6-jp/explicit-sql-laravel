<?php

declare(strict_types=1);

namespace ExplicitSql\Tests\Internal\Hydration;

use ExplicitSql\Internal\Hydration\ColumnName;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * カラム名とプロパティ名の変換(requirements.md 4.2「カラム名とプロパティ名の対応」)。
 */
final class ColumnNameTest extends \PHPUnit\Framework\TestCase
{
    /**
     * カラム名と、変換したプロパティ名。
     *
     * @return iterable<string, array{string, string}> カラム名と、プロパティ名
     */
    public static function columnProvider(): iterable
    {
        yield 'snake case' => ['created_at', 'createdAt'];
        yield 'digit after a letter' => ['address_line1', 'addressLine1'];
        yield 'digit after _' => ['line_1', 'line1'];
        yield 'no _' => ['id', 'id'];
        yield 'pascal case is kept' => ['UserId', 'UserId'];
        yield 'upper case after _ is kept' => ['user_ID', 'userID'];
        yield 'consecutive _' => ['a__b', 'aB'];
        yield 'leading _' => ['_id', 'Id'];
        yield 'trailing _' => ['id_', 'id'];
    }

    /**
     * カラム名を `_` で区切り、2つ目以降の区切りの先頭の文字を大文字にして連結する。それ以外の文字は変えない。
     *
     * @param string $column カラム名
     * @param string $property プロパティ名
     */
    #[DataProvider('columnProvider')]
    public function testToProperty(string $column, string $property): void
    {
        self::assertSame($property, ColumnName::toProperty($column));
    }

    /**
     * エラーのメッセージに使うカラム名の例は、大文字の前に `_` を入れて小文字にする。
     */
    public function testFromProperty(): void
    {
        self::assertSame('created_at', ColumnName::fromProperty('createdAt'));
        self::assertSame('address_line1', ColumnName::fromProperty('addressLine1'));
        self::assertSame('id', ColumnName::fromProperty('id'));
    }
}
