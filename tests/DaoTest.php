<?php

declare(strict_types=1);

namespace ExplicitSql\Tests;

use ExplicitSql\Exceptions\DaoDefinitionException;
use ExplicitSql\SqlExecutor;
use ExplicitSql\Tests\Fixtures\Dao\ConflictingDao;
use ExplicitSql\Tests\Fixtures\Dao\DefaultDao;
use ExplicitSql\Tests\Fixtures\Dao\InheritedOtherDao;
use ExplicitSql\Tests\Fixtures\Dao\InterfaceOtherDao;
use ExplicitSql\Tests\Fixtures\Dao\ItemDao;
use ExplicitSql\Tests\Fixtures\Dao\OtherDao;
use ExplicitSql\Tests\Fixtures\Dao\OverridingItemDao;

/**
 * DAO の基底クラスによる、部品のクラスと接続への結び付け(requirements.md 3.3、design.md 4.6)。
 */
final class DaoTest extends \PHPUnit\Framework\TestCase
{
    /** 接続を持つ DatabaseManager */
    private \Illuminate\Database\DatabaseManager $databases;

    /** 既定の接続の SqlExecutor(DAO に注入するもの) */
    private SqlExecutor $sql;

    /**
     * 接続とデータを用意する。
     */
    #[\Override]
    protected function setUp(): void
    {
        $this->databases = TestDatabase::create();
        $this->sql = new SqlExecutor($this->databases->connection(), $this->databases, new \DateTimeZone('UTC'));
    }

    /**
     * テンプレートの include は、DAO のクラスの部品を使う。子クラスが部品を上書きすれば、親の手書きのメソッドも子の部品を使う。
     */
    public function testFragmentsOfDaoClass(): void
    {
        self::assertSame(['read-a'], new ItemDao($this->sql)->targetNames());
        self::assertSame(['read-a', 'read-b'], new OverridingItemDao($this->sql)->targetNames());
        // 注入した SqlExecutor は変わらない(結び付けていないため、部品を探せない)
        $this->expectException(\ExplicitSql\Exceptions\SqlTemplateSyntaxException::class);
        $this->sql->render("SELECT 1 WHERE {% include TARGET(alias: 'i') %}");
    }

    /**
     * `#[Connection]` を、クラス自身、親クラス、インターフェースから読み、その接続を使う。
     *
     * @param \Closure(SqlExecutor): ItemDao $create DAO を作る処理
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('otherDaos')]
    public function testConnection(\Closure $create): void
    {
        self::assertSame(['other-a'], $create($this->sql)->targetNames());
    }

    /**
     * 別の接続を指定した DAO。
     *
     * @return iterable<string, array{\Closure(SqlExecutor): ItemDao}> DAO を作る処理
     */
    public static function otherDaos(): iterable
    {
        yield 'クラス自身' => [static fn(SqlExecutor $sql): ItemDao => new OtherDao($sql)];
        yield '親クラスとインターフェース' => [static fn(SqlExecutor $sql): ItemDao => new InheritedOtherDao($sql)];
        yield 'インターフェース' => [static fn(SqlExecutor $sql): ItemDao => new InterfaceOtherDao($sql)];
    }

    /**
     * 今の接続と同じ接続名を指定した場合は、今の接続を使う。
     */
    public function testSameConnection(): void
    {
        $connection = $this->databases->connection();
        $connection->enableQueryLog();

        self::assertSame(['read-a'], new DefaultDao($this->sql)->targetNames());
        self::assertCount(1, $connection->getQueryLog());
    }

    /**
     * 異なる接続名が2つ以上あれば、DAO の定義の誤りとする。
     */
    public function testConflictingConnections(): void
    {
        $this->expectException(DaoDefinitionException::class);
        $this->expectExceptionMessageIs(sprintf(
            'The DAO %s has different connections in #[Connection]: "default" on %s, "other" on %s. Specify one connection name.',
            ConflictingDao::class,
            ConflictingDao::class,
            OtherDao::class,
        ));

        new ConflictingDao($this->sql);
    }
}
