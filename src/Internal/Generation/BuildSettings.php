<?php

declare(strict_types=1);

namespace ExplicitSql\Internal\Generation;

/**
 * 走査と生成の設定(requirements.md 3.3、design.md 6.1)。設定ファイル `config/explicit-sql.php` と、ライブラリのバージョンから作る。
 *
 * @internal
 */
final readonly class BuildSettings
{
    /** 設定ファイルのキー */
    public const string CONFIG_KEY = 'explicit-sql';

    /** 開発環境の走査結果のファイル名(`generated.development` の下) */
    private const string DEVELOPMENT_MANIFEST = 'manifest.php';

    /** 開発環境の生成したクラスのディレクトリ名(`generated.development` の下) */
    private const string DEVELOPMENT_CLASSES = 'classes';

    /**
     * 作る。
     *
     * @param list<string> $scanDirectories 走査するディレクトリ
     * @param string $manifest 走査結果のファイル(本番環境の目印)
     * @param string $classes 生成したクラスのディレクトリ(本番環境)
     * @param string $development 開発環境の生成物のディレクトリ
     * @param string $version ライブラリのバージョン(design.md 5.6)
     * @param \Closure(?string): string $drivers 接続名(null なら既定の接続)から、DB のドライバ名を返す処理
     */
    public function __construct(
        public array $scanDirectories,
        public string $manifest,
        public string $classes,
        public string $development,
        public string $version,
        public \Closure $drivers,
    ) {}

    /**
     * Laravel の設定から作る。
     *
     * @param \Illuminate\Contracts\Config\Repository $config 設定
     *
     * @return self 設定
     */
    public static function fromConfig(\Illuminate\Contracts\Config\Repository $config): self
    {
        /** @var mixed $configured */
        $configured = $config->get(self::CONFIG_KEY . '.scan_directories', []);
        $directories = [];
        /** @var mixed $directory */
        foreach (is_array($configured) ? $configured : [] as $directory) {
            if (!is_string($directory)) {
                throw new \ExplicitSql\Exceptions\DaoGenerationException('"scan_directories" in config/explicit-sql.php must be a list of directory paths.');
            }

            $directories[] = rtrim($directory, '/\\');
        }

        $drivers = static function (?string $connection) use ($config): string {
            /** @var mixed $name */
            $name = $connection ?? $config->get('database.default');
            /** @var mixed $driver */
            $driver = is_string($name) ? $config->get('database.connections.' . $name . '.driver') : null;
            if (!is_string($driver)) {
                throw new \ExplicitSql\Exceptions\DaoDefinitionException(sprintf('The database connection "%s" is not configured in config/database.php.', is_string($name) ? $name : ''));
            }

            return $driver;
        };

        return new self(
            $directories,
            self::path($config, 'manifest'),
            self::path($config, 'classes'),
            self::path($config, 'development'),
            self::libraryVersion(),
            $drivers,
        );
    }

    /**
     * ライブラリのバージョンを返す(design.md 5.6)。
     *
     * @return string Composer の pretty version とコミットの参照を `@` でつないだもの
     */
    public static function libraryVersion(): string
    {
        $package = 'explicit-sql/laravel';

        return sprintf(
            '%s@%s',
            \Composer\InstalledVersions::getPrettyVersion($package) ?? 'unknown',
            \Composer\InstalledVersions::getReference($package) ?? 'unknown',
        );
    }

    /**
     * 開発環境の走査結果のファイルを返す。
     *
     * @return string ファイルのパス
     */
    public function developmentManifest(): string
    {
        return $this->development . DIRECTORY_SEPARATOR . self::DEVELOPMENT_MANIFEST;
    }

    /**
     * 開発環境の生成したクラスのディレクトリを返す。
     *
     * @return string ディレクトリのパス
     */
    public function developmentClasses(): string
    {
        return $this->development . DIRECTORY_SEPARATOR . self::DEVELOPMENT_CLASSES;
    }

    /**
     * 生成物の置き場所の設定を読む。
     *
     * @param \Illuminate\Contracts\Config\Repository $config 設定
     * @param string $key `generated` の中のキー
     *
     * @return string パス
     */
    private static function path(\Illuminate\Contracts\Config\Repository $config, string $key): string
    {
        /** @var mixed $path */
        $path = $config->get(self::CONFIG_KEY . '.generated.' . $key);
        if (!is_string($path) || $path === '') {
            throw new \ExplicitSql\Exceptions\DaoGenerationException(sprintf('Set "generated.%s" in config/explicit-sql.php.', $key));
        }

        return rtrim($path, '/\\');
    }
}
