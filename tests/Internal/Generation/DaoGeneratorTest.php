<?php

declare(strict_types=1);

namespace ExplicitSql\Tests\Internal\Generation;

use ExplicitSql\Exceptions\DaoDefinitionException;
use ExplicitSql\Internal\Generation\DaoGenerator;
use ExplicitSql\SqlExecutor;
use ExplicitSql\Tests\Internal\Generation\Fixtures\BrokenQueries;
use ExplicitSql\Tests\Internal\Generation\Fixtures\ItemQueries;
use ExplicitSql\Tests\Internal\Generation\Fixtures\Size;

/**
 * DAO の検査と、実装クラスの生成(requirements.md 3.3、design.md 5章)。生成したコードを読み込み、SQLite で実行して確かめる。
 */
final class DaoGeneratorTest extends \PHPUnit\Framework\TestCase
{
    /**
     * 読み込んだ生成したクラス(元のクラス => 生成したコード)。生成したクラスは、プロセスで1回しか読み込めないため。
     *
     * @var array<class-string, string>
     */
    private static array $loaded = [];

    /** 既定の接続の SqlExecutor */
    private SqlExecutor $sql;

    /**
     * 接続とデータを用意する。
     */
    #[\Override]
    protected function setUp(): void
    {
        $databases = \ExplicitSql\Tests\TestDatabase::create();
        $this->sql = new SqlExecutor($databases->connection(), $databases, new \DateTimeZone('UTC'));
    }

    /**
     * 生成したクラスの名前と、コードの形。
     */
    public function testGeneratedCode(): void
    {
        $code = self::load(ItemQueries::class);

        self::assertSame('ExplicitSql\Generated\\' . ItemQueries::class, DaoGenerator::className(ItemQueries::class));
        self::assertStringContainsString("declare(strict_types=1);\n\n// 生成: explicit-sql 1.0.0@test / 元: " . ItemQueries::class . "。編集しないこと\n", $code);
        self::assertStringContainsString("namespace ExplicitSql\\Generated\\ExplicitSql\\Tests\\Internal\\Generation\\Fixtures;\n", $code);
        self::assertStringContainsString('final class ItemQueries extends \\' . ItemQueries::class . "\n", $code);
        // 既定値は、定数のまま書き写す。名前空間の中で書いたグローバルな定数は、グローバルな名前にする
        self::assertStringContainsString('public function search(?string $name = null, int $limit = \\' . ItemQueries::class . '::LIMIT): array', $code);
        self::assertStringContainsString('public function sizeValue(\\' . Size::class . ' $size = \\' . Size::class . '::Large): string', $code);
        self::assertStringContainsString('public function countOf(array $ids = [1, 2]): float', $code);
        self::assertStringContainsString('public function maxValue(int $max = \PHP_INT_MAX): int', $code);
        self::assertStringContainsString('protected function names(): array', $code);
        // void の Execute は、値を返さない
        self::assertStringContainsString("    {\n        \$this->sql->internal()->execute(self::EXPLICIT_SQL['delete']['resolution']", $code);
        // テンプレートに現れる記号は、Nowdoc の終端の記号にしない
        self::assertStringContainsString("<<<'SQL_1'\n                SELECT 1 AS\n                SQL\n                SQL_1,", $code);
    }

    /**
     * FetchOne と FetchOneForWrite。
     */
    public function testFetchOne(): void
    {
        $dao = $this->create(ItemQueries::class);

        self::assertSame('read-a', $dao->find(1)?->name);
        self::assertNull($dao->find(9));
        self::assertSame('write-a', $dao->findForWrite(1)?->name);
    }

    /**
     * FetchAll と、部品、null の判定、引数の既定値。
     */
    public function testFetchAll(): void
    {
        $dao = $this->create(ItemQueries::class);

        self::assertSame(['read-a', 'read-b'], array_column($dao->search(), 'name'));
        self::assertSame(['read-b'], array_column($dao->search('read-b'), 'name'));
        self::assertSame(['read-a'], array_column($dao->search(null, 1), 'name'));
    }

    /**
     * FetchValue と、enum とグローバルな定数の既定値。
     */
    public function testFetchValue(): void
    {
        $dao = $this->create(ItemQueries::class);

        self::assertSame('read-b', $dao->nameOf(2));
        self::assertNull($dao->nameOf(9));
        self::assertSame(2.0, $dao->countOf([1, 2]));
        self::assertSame(2.0, $dao->countOf());
        self::assertSame('large', $dao->sizeValue());
        self::assertSame('small', $dao->sizeValue(Size::Small));
        self::assertSame(PHP_INT_MAX, $dao->maxValue());
        self::assertSame(1, $dao->markerInTemplate());
    }

    /**
     * FetchIterator と、手書きのメソッドから呼ぶ protected の FetchColumn。
     */
    public function testFetchIteratorAndColumn(): void
    {
        $dao = $this->create(ItemQueries::class);

        $names = [];
        foreach ($dao->each() as $row) {
            $names[] = $row->name;
        }

        self::assertSame(['read-a', 'read-b'], $names);
        self::assertSame(['read-a', 'read-b'], $dao->allNames());
    }

    /**
     * Execute(行数を返すものと、void のもの)。
     */
    public function testExecute(): void
    {
        $dao = $this->create(ItemQueries::class);

        self::assertSame(1, $dao->rename(1, 'renamed'));
        self::assertSame('renamed', $dao->findForWrite(1)?->name);
        $dao->delete(1);
        self::assertNull($dao->findForWrite(1));
    }

    /**
     * インターフェースで宣言した DAO は、Dao を継承し、インターフェースを実装したクラスになる。親のインターフェースの部品も使える。
     */
    public function testInterface(): void
    {
        $dao = $this->create(Fixtures\ItemFinder::class);

        self::assertInstanceOf(\ExplicitSql\Dao::class, $dao);
        self::assertSame('read-a', $dao->find(1)?->name);
        self::assertSame('read-a', $dao->findByFragment(1)?->name);
    }

    /**
     * 実行時のパラメータの誤りには、メソッド名が付く。
     */
    public function testRuntimeErrorHasMethodName(): void
    {
        $dao = $this->create(ItemQueries::class);

        $this->expectException(\ExplicitSql\Exceptions\SqlTemplateParameterException::class);
        $this->expectExceptionMessageIsOrContains('in ' . ItemQueries::class . '::countOf');
        // 実行時の誤りを起こすため、宣言と異なる型の値を渡す
        // @mago-expect analysis:invalid-argument
        $dao->countOf([new \stdClass()]);
    }

    /**
     * メソッドの宣言の誤りを、すべて1行ずつ並べる。
     */
    public function testMethodErrors(): void
    {
        $prefix = BrokenQueries::class . '::';
        $expected = [
            'noAttribute: the abstract method has no execution attribute (such as #[FetchOne]). Add one, or implement the method.',
            'twoAttributes: the method has more than one execution attribute. Specify exactly one.',
            'withBody: the method has an execution attribute, but it also has a body. Declare it abstract, or remove the attribute.',
            'staticMethod: a static method cannot be auto-implemented.',
            'byReferenceReturn: a method that returns by reference cannot be auto-implemented.',
            'byReference: parameter $id is passed by reference. Pass it by value.',
            'variadic: parameter $ids is variadic. Use an array parameter (array $ids) instead.',
            'untyped: parameter $id has no type declaration.',
            'noReturnType: the method has no return type declaration.',
            'objectDefault: the default value of parameter $at is not supported. Use a constant expression (a scalar, null, an array, an enum case or a constant), not an object.',
            'privateDefault: the default value of parameter $id refers to self::HIDDEN, which cannot be referred to from the generated class (it is private, or not defined).',
            'variableMismatch: Template error on line 1: $missing is not a parameter of the method.',
            'variableMismatch: parameter $id is not used in the template.',
            'typeMismatch: Template type error on line 1: $ids (array) cannot be bound: array is not a bindable type.',
            'syntaxError: Template syntax error on line 1: Unclosed {% if %} opened on line 1. Expected {% else %} or {% endif %}.',
            'oneNotNullable: the return type ExplicitSql\Tests\Fixtures\ItemRow must be nullable for #[FetchOne], because it returns null when there is no row.',
            'oneWrongClass: the result class ExplicitSql\Tests\Fixtures\ItemRow cannot be returned as ?stdClass.',
            'allNotArray: the return type iterable must be array.',
            "valueNullable: the result type '?int' cannot be returned as int.",
            "valueInvalid: Invalid result type 'int|string': specify exactly one type besides null. Union types are not supported.",
            'iteratorArray: the return type array must accept a Generator (iterable, Traversable, Iterator or Generator).',
            'executeString: the return type string must be int (the number of affected rows) or void for #[Execute].',
        ];

        self::assertSame(array_map(static fn(string $line): string => $prefix . $line, $expected), self::errors(BrokenQueries::class));
    }

    /**
     * クラスの宣言の誤り。
     *
     * @param class-string $class DAO のクラス
     * @param string $expected 誤り(クラス名の後ろ)
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('classErrors')]
    public function testClassErrors(string $class, string $expected): void
    {
        self::assertSame([$class . ': ' . $expected], self::errors($class));
    }

    /**
     * クラスの宣言の誤り。
     *
     * @return iterable<string, array{class-string, string}> DAO のクラスと、誤り
     */
    public static function classErrors(): iterable
    {
        yield '具象クラス' => [Fixtures\ConcreteQueries::class, '#[AutoImplement] is on a concrete class. Declare it abstract, or remove #[AutoImplement].'];
        yield 'Dao を継承していない' => [Fixtures\NotDaoQueries::class, 'a class with #[AutoImplement] must extend ExplicitSql\Dao.'];
        yield '予約した定数' => [Fixtures\ReservedQueries::class, 'the constant EXPLICIT_SQL is reserved for the generated class. Rename it.'];
        yield 'トレイト' => [Fixtures\TraitQueries::class, '#[AutoImplement] can only be used on an abstract class or an interface.'];
    }

    /**
     * 配列の展開の型の指定を、DAO の接続のドライバと照らし合わせる。
     */
    public function testSpreadTypingUsesDriverOfConnection(): void
    {
        $connections = [];
        $generator = new DaoGenerator(static function (?string $connection) use (&$connections): string {
            $connections[] = $connection;

            return 'pgsql';
        }, '1.0.0@test');

        try {
            $generator->generate(ItemQueries::class);
            self::fail('DaoDefinitionException was not thrown.');
        } catch (DaoDefinitionException $e) {
            self::assertStringContainsString(ItemQueries::class . '::countOf: Template syntax error on line 1: The array spread requires a type for the driver "pgsql"', $e->getMessage());
        }

        // #[Connection] がなければ、既定の接続(null)を渡す
        self::assertSame([null], $connections);
    }

    /**
     * DAO を生成し、誤りの一覧を返す。
     *
     * @param class-string $class DAO のクラス
     *
     * @return list<string> 誤り(1行ずつ)
     */
    private static function errors(string $class): array
    {
        try {
            self::generator()->generate($class);
        } catch (DaoDefinitionException $e) {
            return explode("\n", $e->getMessage());
        }

        self::fail('DaoDefinitionException was not thrown.');
    }

    /**
     * SQLite のドライバを返す生成器を作る。
     *
     * @return DaoGenerator 生成器
     */
    private static function generator(): DaoGenerator
    {
        return new DaoGenerator(static fn(?string $connection): string => 'sqlite', '1.0.0@test');
    }

    /**
     * DAO の実装クラスを生成して読み込み(初回だけ)、そのコードを返す。
     *
     * @param class-string $class DAO のクラス
     *
     * @return string 生成したコード
     */
    private static function load(string $class): string
    {
        if (array_key_exists($class, self::$loaded)) {
            return self::$loaded[$class];
        }

        $code = self::generator()->generate($class);
        $file = tempnam(sys_get_temp_dir(), 'explicit-sql-');
        self::assertIsString($file);
        file_put_contents($file, $code);

        try {
            require $file;
        } finally {
            unlink($file);
        }

        return self::$loaded[$class] = $code;
    }

    /**
     * DAO の実装クラスを生成し、インスタンスを作る。
     *
     * @template T of object
     *
     * @param class-string<T> $class DAO のクラス
     *
     * @return T 生成したクラスのインスタンス
     */
    private function create(string $class): object
    {
        self::load($class);
        $generated = DaoGenerator::className($class);
        self::assertTrue(class_exists($generated));
        $dao = new \ReflectionClass($generated)->newInstance($this->sql);
        self::assertInstanceOf($class, $dao);

        return $dao;
    }
}
