<?php

declare(strict_types=1);

namespace ExplicitSql\Tests;

use ExplicitSql\Exceptions\DaoDefinitionException;
use ExplicitSql\Exceptions\DaoGenerationException;
use ExplicitSql\Tests\Fixtures\Scan\Valid\StockDao;

/**
 * サービスプロバイダによる、自動実装の DAO の走査、生成、紐付けと、コマンド(requirements.md 3.3、design.md 5.4〜5.7、6章)。
 */
final class ExplicitSqlServiceProviderTest extends LaravelTestCase
{
    /** 誤りのない DAO を置いたディレクトリ */
    private const string VALID = __DIR__ . '/Fixtures/Scan/Valid';

    /** 誤りのある DAO を置いたディレクトリ */
    private const string BROKEN = __DIR__ . '/Fixtures/Scan/Broken';

    /**
     * 走査するディレクトリ(次にアプリケーションを作るときの設定)。
     *
     * @var list<string>
     */
    private array $scanDirectories = [self::VALID];

    /** 生成物を置く一時ディレクトリ */
    private string $temporary = '';

    /**
     * 生成物を置く一時ディレクトリを作ってから、アプリケーションを作る。
     */
    #[\Override]
    protected function setUp(): void
    {
        $this->temporary = sys_get_temp_dir() . '/explicit-sql-test-' . bin2hex(random_bytes(8));
        mkdir($this->temporary);
        parent::setUp();
    }

    /**
     * 一時ディレクトリを削除する。
     */
    #[\Override]
    protected function tearDown(): void
    {
        parent::tearDown();
        new \Illuminate\Filesystem\Filesystem()->deleteDirectory($this->temporary);
    }

    /**
     * 開発環境(走査結果のファイルがない)では、起動時に生成し、元の型に紐付ける。サブディレクトリのインターフェースも対象にする。
     */
    public function testDevelopmentGeneratesAndBinds(): void
    {
        $this->createItems();

        $dao = $this->make(StockDao::class);
        self::assertSame('ExplicitSql\Generated\\' . StockDao::class, $dao::class);
        self::assertSame(2, $dao->countAll());
        self::assertSame('b', $this->make(Fixtures\Scan\Valid\Nested\StockFinder::class)->find(2)?->name);

        self::assertFileExists($this->temporary . '/development/manifest.php');
        self::assertFileExists($this->temporary . '/development/classes/ExplicitSql/Tests/Fixtures/Scan/Valid/StockDao.php');
        self::assertFileDoesNotExist($this->temporary . '/manifest.php');
    }

    /**
     * 開発環境では、依存するファイルが変わっていなければ生成し直さず、変われば生成し直す。
     */
    public function testDevelopmentRegeneratesOnlyChanged(): void
    {
        $generated = $this->temporary . '/development/classes/ExplicitSql/Tests/Fixtures/Scan/Valid/StockDao.php';
        file_put_contents($generated, "// marker\n", FILE_APPEND);

        $this->reloadApplication();
        self::assertStringEndsWith("// marker\n", (string) file_get_contents($generated));

        // 依存するファイル(結果のデータクラスではなく、DAO 自身)の更新日時を変える
        $source = self::VALID . '/StockDao.php';
        $mtime = (int) filemtime($source);
        touch($source, $mtime + 10);

        try {
            $this->reloadApplication();
        } finally {
            touch($source, $mtime);
        }

        self::assertStringEndsNotWith("// marker\n", (string) file_get_contents($generated));
    }

    /**
     * 開発環境では、走査を始めた時刻と同じ秒か、それより後に更新されたファイルは、更新日時が同じでも、次の起動で生成し直す。
     * 生成した後の同じ秒の中で変更したファイルを、見逃さないようにするため(design.md 5.5)。
     */
    public function testDevelopmentRegeneratesWithinSameSecond(): void
    {
        $generated = $this->temporary . '/development/classes/ExplicitSql/Tests/Fixtures/Scan/Valid/StockDao.php';
        $source = self::VALID . '/StockDao.php';
        $mtime = (int) filemtime($source);

        try {
            // 走査を始めた時刻より後の更新日時にして、生成させる(同じ秒の中で変更した場合と同じく、記録した更新日時が走査を始めた時刻以上になる)
            touch($source, time() + 100);
            $this->reloadApplication();

            // 更新日時を変えずに、生成物に目印を付ける。同じ秒の中でもう一度変更された場合に当たる
            file_put_contents($generated, "// marker\n", FILE_APPEND);
            $this->reloadApplication();
        } finally {
            touch($source, $mtime);
        }

        self::assertStringEndsNotWith("// marker\n", (string) file_get_contents($generated));
    }

    /**
     * 定義に誤りのある DAO は、起動時には例外にせず、取得したときに DaoDefinitionException を投げる。
     */
    public function testDefinitionErrorOnResolve(): void
    {
        $this->scanDirectories = [self::BROKEN];
        $this->reloadApplication();

        $this->expectException(DaoDefinitionException::class);
        $this->expectExceptionMessageIs(Fixtures\Scan\Broken\BrokenStockDao::class . '::first: the return type ExplicitSql\Tests\Fixtures\ItemRow must be nullable for #[FetchOne], because it returns null when there is no row.');
        $this->make(Fixtures\Scan\Broken\BrokenStockDao::class);
    }

    /**
     * 開発環境で、走査の範囲外の抽象クラスの DAO を要求すると、走査の設定を案内する。
     */
    public function testOutOfScanGuide(): void
    {
        $this->expectException(DaoGenerationException::class);
        $this->expectExceptionMessageIs(sprintf(
            'The DAO %s has #[AutoImplement], but it was not found by the scan. Add its directory to "scan_directories" in config/explicit-sql.php (currently: %s).',
            Fixtures\Scan\Outside\OutsideStockDao::class,
            self::VALID,
        ));
        $this->make(Fixtures\Scan\Outside\OutsideStockDao::class);
    }

    /**
     * 開発環境で生成物を書き込めない場合は、取得したときに DaoGenerationException を投げる。
     */
    public function testDevelopmentWriteFailure(): void
    {
        new \Illuminate\Filesystem\Filesystem()->deleteDirectory($this->temporary . '/development');
        chmod($this->temporary, 0o555);

        try {
            $this->reloadApplication();
        } finally {
            chmod($this->temporary, 0o755);
        }

        $this->expectException(DaoGenerationException::class);
        $this->expectExceptionMessageIsOrContains('If the file system is read-only, run "php artisan explicit-sql:cache" at deployment.');
        $this->make(StockDao::class);
    }

    /**
     * `explicit-sql:cache` で生成物を書き出すと、以降の起動では走査結果のファイルを使う(本番環境)。
     */
    public function testCacheCommand(): void
    {
        $this
            ->command('explicit-sql:cache', [])
            ->expectsOutputToContain('Explicit SQL DAO classes cached successfully.')
            ->assertExitCode(0)
            ->run();

        self::assertFileExists($this->temporary . '/manifest.php');
        self::assertFileExists($this->temporary . '/classes/ExplicitSql/Tests/Fixtures/Scan/Valid/StockDao.php');

        // 本番環境では、走査の範囲外の案内をしない(Laravel のエラーになる)
        $this->reloadApplication();
        $this->createItems();
        self::assertSame(2, $this->make(StockDao::class)->countAll());
        $this->expectException(\Illuminate\Contracts\Container\BindingResolutionException::class);
        $this->make(Fixtures\Scan\Outside\OutsideStockDao::class);
    }

    /**
     * `explicit-sql:cache` は、誤りがあれば一覧をメッセージにした DaoGenerationException を投げ、何も書き出さない。存在しない走査するディレクトリも誤りとする。
     */
    public function testCacheCommandErrors(): void
    {
        $missing = $this->temporary . '/missing';
        $this->scanDirectories = [self::BROKEN, $missing];
        $this->reloadApplication();

        try {
            $this->command('explicit-sql:cache', [])->run();
            self::fail('DaoGenerationException was not thrown.');
        } catch (DaoGenerationException $e) {
            self::assertStringStartsWith("Explicit SQL could not generate the DAO classes. Fix the following errors:\n", $e->getMessage());
            self::assertStringContainsString(sprintf('The scan directory %s does not exist.', $missing), $e->getMessage());
            self::assertStringContainsString(Fixtures\Scan\Broken\BrokenStockDao::class . '::first: the return type', $e->getMessage());
        }

        self::assertFileDoesNotExist($this->temporary . '/manifest.php');
        self::assertDirectoryDoesNotExist($this->temporary . '/classes');
    }

    /**
     * 走査結果のファイルが、別のバージョンのライブラリで作られていれば、取得したときに DaoGenerationException を投げる。
     */
    public function testVersionMismatch(): void
    {
        file_put_contents($this->temporary . '/manifest.php', '<?php return ' . var_export(['version' => 'v0.0.1@old', 'daos' => [StockDao::class => 'StockDao.php']], true) . ';');
        $this->reloadApplication();

        $this->expectException(DaoGenerationException::class);
        $this->expectExceptionMessageIsOrContains('were created by version v0.0.1@old, but version');
        $this->make(StockDao::class);
    }

    /**
     * `explicit-sql:clear` は、走査結果、生成したクラス、開発環境の生成物を削除する。
     */
    public function testClearCommand(): void
    {
        $this->command('explicit-sql:cache', [])->assertExitCode(0)->run();
        $this
            ->command('explicit-sql:clear', [])
            ->expectsOutputToContain('Explicit SQL generated DAO classes cleared successfully.')
            ->assertExitCode(0)
            ->run();

        self::assertFileDoesNotExist($this->temporary . '/manifest.php');
        self::assertDirectoryDoesNotExist($this->temporary . '/classes');
        self::assertDirectoryDoesNotExist($this->temporary . '/development');
    }

    /**
     * `about` に、走査結果のファイルの有無を表示する。
     */
    public function testAbout(): void
    {
        $this
            ->command('about', ['--only' => 'cache'])
            ->expectsOutputToContain('Explicit SQL')
            ->expectsOutputToContain('NOT CACHED')
            ->assertExitCode(0)
            ->run();
    }

    /**
     * `php artisan optimize` / `optimize:clear` に組み込む。
     */
    public function testOptimizes(): void
    {
        self::assertContains('explicit-sql:cache', \Illuminate\Support\ServiceProvider::$optimizeCommands);
        self::assertContains('explicit-sql:clear', \Illuminate\Support\ServiceProvider::$optimizeClearCommands);
    }

    /**
     * SqlExecutor をコンテナから取得できる。
     */
    public function testSqlExecutor(): void
    {
        $this->createItems();

        self::assertSame(2, $this->make(\ExplicitSql\SqlExecutor::class)->fetchValue('int', 'SELECT count(*) FROM items'));
    }

    /**
     * パッケージのサービスプロバイダを登録する。
     *
     * @param \Illuminate\Foundation\Application $app アプリケーション
     *
     * @return list<class-string> サービスプロバイダ
     */
    #[\Override]
    protected function getPackageProviders($app): array
    {
        return [\ExplicitSql\ExplicitSqlServiceProvider::class];
    }

    /**
     * 走査するディレクトリと、生成物の置き場所を設定する。
     *
     * testbench は、サービスプロバイダを登録した後で defineEnvironment() を呼ぶため、その前に呼ばれるここで設定する
     * (実際の Laravel では、設定はサービスプロバイダより先に読み込まれる。testbench-core v11.8.0 で確認)。
     *
     * @param \Illuminate\Foundation\Application $app アプリケーション
     */
    #[\Override]
    protected function resolveApplicationConfiguration($app): void
    {
        parent::resolveApplicationConfiguration($app);

        /** @var \Illuminate\Config\Repository $config */
        $config = $app->make('config');
        $config->set('explicit-sql.scan_directories', $this->scanDirectories);
        $config->set('explicit-sql.generated', [
            'manifest' => $this->temporary . '/manifest.php',
            'classes' => $this->temporary . '/classes',
            'development' => $this->temporary . '/development',
        ]);
    }

    /**
     * items テーブルを作り、2行入れる。
     */
    private function createItems(): void
    {
        $connection = $this->connection();
        $connection->statement('CREATE TABLE items (id INTEGER PRIMARY KEY, name TEXT NOT NULL)');
        $connection->insert("INSERT INTO items (id, name) VALUES (1, 'a'), (2, 'b')");
    }

    /**
     * コンテナから取得する。
     *
     * @template T of object
     *
     * @param class-string<T> $class クラス
     *
     * @return T インスタンス
     */
    private function make(string $class): object
    {
        $instance = $this->app?->make($class);
        self::assertInstanceOf($class, $instance);

        return $instance;
    }
}
