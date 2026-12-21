<?php

declare(strict_types=1);

namespace ExplicitSql\Tests\Internal\Generation;

use ExplicitSql\Internal\Generation\ClassScanner;

/**
 * 走査するディレクトリから DAO を探す処理(design.md 5.1 の①②)。
 */
final class ClassScannerTest extends \PHPUnit\Framework\TestCase
{
    /** 走査に使うディレクトリ */
    private const string SCAN = __DIR__ . '/../../Fixtures/Scan';

    /**
     * トークンの解析で、宣言したクラスの名前を得る。
     *
     * @param string $source PHP のコード
     * @param list<string> $expected クラスの名前
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('sources')]
    public function testDeclaredClasses(string $source, array $expected): void
    {
        self::assertSame($expected, ClassScanner::declaredClasses($source));
    }

    /**
     * PHP のコードと、宣言したクラスの名前。
     *
     * @return iterable<string, array{string, list<string>}> コードとクラスの名前
     */
    public static function sources(): iterable
    {
        yield '名前空間' => ["<?php\nnamespace App\\Dao;\nabstract class A {}\ninterface B {}\ntrait C {}\nenum D {}\n", ['App\Dao\A', 'App\Dao\B', 'App\Dao\C', 'App\Dao\D']];
        yield '名前空間なし' => ["<?php\nfinal class A {}\n", ['A']];
        yield '波括弧の名前空間' => ["<?php\nnamespace App { class A {} }\nnamespace { class B {} }\n", ['App\A', 'B']];
        yield 'class 定数と無名クラス' => ["<?php\nnamespace App;\n\$a = A::class;\n\$b = new class {};\n\$c = new readonly class {};\n", []];
        yield 'アトリビュートとコメント' => ["<?php\nnamespace App;\n#[AutoImplement]\n/** doc */\nabstract class /* c */ A {}\n", ['App\A']];
    }

    /**
     * ディレクトリの下の PHP ファイルを、サブディレクトリも含めて列挙する。存在しないディレクトリは読み飛ばす。
     */
    public function testFiles(): void
    {
        $directory = (string) realpath(self::SCAN . '/Valid');
        $files = ClassScanner::files([$directory, $directory . '/missing']);

        self::assertSame(
            [$directory . '/HandwrittenDao.php', $directory . '/Nested/StockFinder.php', $directory . '/StockDao.php'],
            array_keys($files),
        );
        self::assertSame(filemtime($directory . '/StockDao.php'), $files[$directory . '/StockDao.php']);
    }

    /**
     * `#[AutoImplement]` を付けたクラスとインターフェースだけを、DAO とする。
     */
    public function testDaos(): void
    {
        self::assertSame([\ExplicitSql\Tests\Fixtures\Scan\Valid\StockDao::class], ClassScanner::daos(self::SCAN . '/Valid/StockDao.php'));
        self::assertSame([\ExplicitSql\Tests\Fixtures\Scan\Valid\Nested\StockFinder::class], ClassScanner::daos(self::SCAN . '/Valid/Nested/StockFinder.php'));
        self::assertSame([], ClassScanner::daos(self::SCAN . '/Valid/HandwrittenDao.php'));
    }

    /**
     * `ExplicitSql` を含まないファイルと、オートローダーで読み込めないクラスは読み飛ばす(ファイルは実行しない)。
     */
    public function testSkipsUnloadable(): void
    {
        $directory = sys_get_temp_dir() . '/explicit-sql-scan-' . bin2hex(random_bytes(8));
        mkdir($directory);

        try {
            file_put_contents($directory . '/Plain.php', "<?php\nthrow new \\LogicException('executed');\n");
            file_put_contents($directory . '/Unloadable.php', "<?php\nnamespace NotAutoloaded;\n#[\\ExplicitSql\\Attributes\\AutoImplement]\nabstract class Dao extends \\ExplicitSql\\Dao {}\nthrow new \\LogicException('executed');\n");

            self::assertSame([], ClassScanner::daos($directory . '/Plain.php'));
            self::assertSame([], ClassScanner::daos($directory . '/Unloadable.php'));
        } finally {
            new \Illuminate\Filesystem\Filesystem()->deleteDirectory($directory);
        }
    }
}
