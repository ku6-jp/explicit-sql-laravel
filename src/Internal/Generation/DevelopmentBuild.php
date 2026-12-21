<?php

declare(strict_types=1);

namespace ExplicitSql\Internal\Generation;

/**
 * 開発環境の、起動時の走査と差分の生成(design.md 5.5)。走査結果と生成したクラスは `generated.development` に置く。
 *
 * - 走査するファイルは、前回の走査結果と更新日時が同じなら、前回の DAO の一覧を使う(クラスを読み込まない)。
 * - DAO は、依存するファイルの更新日時が前回と同じなら、前回の生成物を使う。
 * - ライブラリのバージョンか走査するディレクトリが変われば、すべて生成し直す。
 *
 * @phpstan-type DevelopmentDao array{file: ?string, error: ?string, dependencies: array<string, int>}
 * @phpstan-type DevelopmentManifest array{version: string, directories: list<string>, files: array<string, array{mtime: int, daos: list<class-string>}>, daos: array<class-string, DevelopmentDao>}
 *
 * @internal
 */
final class DevelopmentBuild
{
    /** 依存するファイルの収集 */
    private readonly DependencyCollector $collector;

    /** DAO の生成(必要になったときに作る) */
    private ?DaoGenerator $generator = null;

    /**
     * 作る。
     *
     * @param BuildSettings $settings 走査と生成の設定
     */
    public function __construct(
        private readonly BuildSettings $settings,
    ) {
        $this->collector = new DependencyCollector();
    }

    /**
     * 走査し、変わった DAO を生成し直す。
     *
     * @return DaoEntries 走査と生成の結果
     */
    public function run(): DaoEntries
    {
        $previous = $this->previous();
        $directory = $this->settings->developmentClasses();

        $files = [];
        foreach (ClassScanner::files($this->settings->scanDirectories) as $path => $mtime) {
            $old = $previous['files'][$path] ?? null;
            $files[$path] = [
                'mtime' => $mtime,
                'daos' => $old !== null && $old['mtime'] === $mtime ? $old['daos'] : ClassScanner::daos($path),
            ];
        }

        $daos = [];
        $writeErrors = [];
        foreach ($files as $file) {
            foreach ($file['daos'] as $dao) {
                $old = $previous['daos'][$dao] ?? null;
                if ($old !== null && self::reusable($old, $directory)) {
                    $daos[$dao] = $old;
                    continue;
                }

                $entry = $this->generate($dao, $directory);
                if (is_string($entry)) {
                    $writeErrors[$dao] = $entry;
                    continue;
                }

                $daos[$dao] = $entry;
            }
        }

        // 消えた DAO と、誤りになった DAO の生成物を削除する
        foreach ($previous['daos'] as $dao => $old) {
            if ($old['file'] === null || ($daos[$dao]['file'] ?? null) !== null || array_key_exists($dao, $writeErrors)) {
                continue;
            }

            FileWriter::delete($directory . DIRECTORY_SEPARATOR . $old['file']);
        }

        $manifest = [
            'version' => $this->settings->version,
            'directories' => $this->settings->scanDirectories,
            'files' => $files,
            'daos' => $daos,
        ];
        if ($manifest !== $previous) {
            // 書けなくても、次の起動で走査し直すだけなので、誤りにしない
            FileWriter::write($this->settings->developmentManifest(), FileWriter::php($manifest));
        }

        return self::entries($daos, $writeErrors, $directory);
    }

    /**
     * DAO を生成し、ファイルに書く。
     *
     * @param class-string $dao DAO のクラス
     * @param string $directory 生成したクラスのディレクトリ
     *
     * @return DevelopmentDao|string 走査結果に記録する内容。書き込めなければ、その誤り(走査結果には記録せず、次の起動で生成し直す)
     */
    private function generate(string $dao, string $directory): array|string
    {
        $this->generator ??= new DaoGenerator($this->settings->drivers, $this->settings->version);
        $dependencies = $this->collector->files($dao);

        try {
            $code = $this->generator->generate($dao);
        } catch (\ExplicitSql\Exceptions\DaoDefinitionException $e) {
            return ['file' => null, 'error' => $e->getMessage(), 'dependencies' => $dependencies];
        }

        $file = FileWriter::classFile($dao);
        $path = $directory . DIRECTORY_SEPARATOR . $file;
        if (!FileWriter::write($path, $code)) {
            return sprintf(
                'Could not write the generated class of the DAO %s to %s. If the file system is read-only, run "php artisan explicit-sql:cache" at deployment.',
                $dao,
                $path,
            );
        }

        return ['file' => $file, 'error' => null, 'dependencies' => $dependencies];
    }

    /**
     * 前回の走査結果を読む。ライブラリのバージョンか走査するディレクトリが変わっていれば、使わない。
     *
     * @return DevelopmentManifest 前回の走査結果(使えなければ空のもの)
     */
    private function previous(): array
    {
        $empty = ['version' => $this->settings->version, 'directories' => $this->settings->scanDirectories, 'files' => [], 'daos' => []];

        /** @var ?DevelopmentManifest $manifest */
        $manifest = FileWriter::read($this->settings->developmentManifest());
        if ($manifest === null || $manifest['version'] !== $this->settings->version || $manifest['directories'] !== $this->settings->scanDirectories) {
            return $empty;
        }

        return $manifest;
    }

    /**
     * 前回の生成の結果を、そのまま使えるかを返す。
     *
     * @param DevelopmentDao $entry 前回の生成の結果
     * @param string $directory 生成したクラスのディレクトリ
     *
     * @return bool 依存するファイルが変わっておらず、生成物があれば(誤りなら、誤りの記録があれば) true
     */
    private static function reusable(array $entry, string $directory): bool
    {
        if ($entry['dependencies'] === [] || !DependencyCollector::unchanged($entry['dependencies'])) {
            return false;
        }

        return $entry['file'] === null ? $entry['error'] !== null : is_file($directory . DIRECTORY_SEPARATOR . $entry['file']);
    }

    /**
     * 走査結果を、紐付けに使う形にする。
     *
     * @param array<class-string, DevelopmentDao> $daos DAO ごとの生成の結果
     * @param array<class-string, string> $writeErrors DAO ごとの、書き込めなかった誤り
     * @param string $directory 生成したクラスのディレクトリ
     *
     * @return DaoEntries 走査と生成の結果
     */
    private static function entries(array $daos, array $writeErrors, string $directory): DaoEntries
    {
        $files = [];
        $errors = [];
        foreach ($daos as $dao => $entry) {
            if ($entry['file'] !== null) {
                $files[$dao] = $directory . DIRECTORY_SEPARATOR . $entry['file'];
            } elseif ($entry['error'] !== null) {
                $errors[$dao] = $entry['error'];
            }
        }

        return new DaoEntries(false, $files, $errors, $writeErrors);
    }
}
