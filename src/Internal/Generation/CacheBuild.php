<?php

declare(strict_types=1);

namespace ExplicitSql\Internal\Generation;

/**
 * デプロイ時の走査と生成(`explicit-sql:cache`。design.md 6.3)。
 *
 * すべての DAO を生成してから書き出す。誤りがあれば、何も書かない(既存の生成物には触れない)。
 * 書き出すときは、生成したクラスを書き終えてから、最後に走査結果を書く。
 *
 * @phpstan-type CachedManifest array{version: string, daos: array<class-string, string>}
 *
 * @internal
 */
final readonly class CacheBuild
{
    /**
     * 作る。
     *
     * @param BuildSettings $settings 走査と生成の設定
     */
    public function __construct(
        private BuildSettings $settings,
    ) {}

    /**
     * 走査と生成を行い、生成物を書き出す。
     *
     * @return list<string> 誤り(1行ずつ)。誤りがなければ空(生成物を書き出した)
     */
    public function run(): array
    {
        $errors = [];
        foreach ($this->settings->scanDirectories as $directory) {
            if (is_dir($directory)) {
                continue;
            }

            $errors[] = sprintf('The scan directory %s does not exist. Check "scan_directories" in config/explicit-sql.php.', $directory);
        }

        $generator = new DaoGenerator($this->settings->drivers, $this->settings->version);
        $codes = [];
        foreach (array_keys(ClassScanner::files($this->settings->scanDirectories)) as $path) {
            foreach (ClassScanner::daos($path) as $dao) {
                try {
                    $codes[$dao] = $generator->generate($dao);
                } catch (\ExplicitSql\Exceptions\DaoDefinitionException $e) {
                    $errors = [...$errors, ...explode("\n", $e->getMessage())];
                }
            }
        }

        if ($errors !== []) {
            return $errors;
        }

        return $this->write($codes);
    }

    /**
     * 生成したクラスを書き、古いファイルを削除し、最後に走査結果を書く。
     *
     * @param array<class-string, string> $codes DAO => 生成したコード
     *
     * @return list<string> 書き込めなかった誤り。なければ空
     */
    private function write(array $codes): array
    {
        $daos = [];
        $written = [];
        foreach ($codes as $dao => $code) {
            $file = FileWriter::classFile($dao);
            $path = $this->settings->classes . DIRECTORY_SEPARATOR . $file;
            if (!FileWriter::write($path, $code)) {
                return [sprintf('Could not write the generated class of the DAO %s to %s.', $dao, $path)];
            }

            $daos[$dao] = $file;
            $written[$path] = true;
        }

        foreach (array_keys(ClassScanner::files([$this->settings->classes])) as $path) {
            if (array_key_exists($path, $written)) {
                continue;
            }

            FileWriter::delete($path);
        }

        $manifest = ['version' => $this->settings->version, 'daos' => $daos];
        if (!FileWriter::write($this->settings->manifest, FileWriter::php($manifest))) {
            return [sprintf('Could not write the manifest to %s.', $this->settings->manifest)];
        }

        return [];
    }
}
