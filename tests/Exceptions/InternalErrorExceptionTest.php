<?php

declare(strict_types=1);

namespace ExplicitSql\Tests\Exceptions;

use ExplicitSql\Exceptions\InternalErrorException;

final class InternalErrorExceptionTest extends \PHPUnit\Framework\TestCase
{
    /**
     * メッセージの末尾に、ライブラリの不具合であることを示す一文が付く。
     */
    public function testMessageIndicatesBug(): void
    {
        $e = new InternalErrorException('Something must not happen.');

        self::assertSame('Something must not happen. This is a bug in Explicit SQL.', $e->getMessage());
    }

    /**
     * ExplicitSqlException を実装し、LogicException を継承する。
     */
    public function testTypes(): void
    {
        $e = new InternalErrorException('x');

        self::assertInstanceOf(\ExplicitSql\Exceptions\ExplicitSqlException::class, $e);
        self::assertInstanceOf(\LogicException::class, $e);
    }
}
