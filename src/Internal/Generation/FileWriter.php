<?php

declare(strict_types=1);

namespace ExplicitSql\Internal\Generation;

/**
 * 生成物のファイルを書く(design.md 5.5)。一時ファイルに書いてから `rename()` で置き換え、書きかけのファイルを読ませない。
 *
 * 書き込めない場所(読み取り専用のファイルシステムなど)では、PHP の警告を出さずに false を返す。
 * Laravel は警告を例外に変えるため、起動時に例外を投げない方針(requirements.md 3.3)を守るには、書く前に確かめる必要がある。
 *
 * @internal
 */
final class FileWriter
{
    /**
     * ファイルを書く。ディレクトリがなければ作る。
     *
     * @param string $path ファイルのパス
     * @param string $contents 内容
     *
     * @return bool 書けたら true
     */
    public static function write(string $path, string $contents): bool
    {
        $directory = dirname($path);
        if (!self::ensureDirectory($directory) || !is_writable($directory)) {
            return false;
        }

        $temporary = sprintf('%s.%s.tmp', $path, bin2hex(random_bytes(8)));
        if (file_put_contents($temporary, $contents) !== strlen($contents)) {
            return false;
        }

        if (!rename($temporary, $path)) {
            return false;
        }

        // 同じパスのファイルを置き換えた場合、opcache が更新日時で気づけるよう、PHP の stat のキャッシュも消す
        clearstatcache(true, $path);

        return true;
    }

    /**
     * 走査結果のファイルの内容(PHP の配列を返すコード)を作る。
     *
     * @param array<array-key, mixed> $data 走査結果
     *
     * @return string PHP のコード
     */
    public static function php(array $data): string
    {
        return "<?php\n\n// 生成: explicit-sql。編集しないこと\nreturn " . var_export($data, true) . ";\n";
    }

    /**
     * ファイルを読み込み、配列を返す(走査結果のファイル)。
     *
     * @param string $path ファイルのパス
     *
     * @return ?array<array-key, mixed> 配列。ファイルがない、または配列を返さない場合は null
     */
    public static function read(string $path): ?array
    {
        if (!is_file($path)) {
            return null;
        }

        /** @var mixed $data */
        $data = require $path;

        return is_array($data) ? $data : null;
    }

    /**
     * ファイルがあれば削除する。
     *
     * @param string $path ファイルのパス
     */
    public static function delete(string $path): void
    {
        if (is_file($path) && is_writable(dirname($path))) {
            unlink($path);
        }
    }

    /**
     * 生成したクラスのファイルの、生成物のディレクトリからの相対パスを返す。
     *
     * @param string $class 元の DAO のクラス
     *
     * @return string 相対パス(名前空間をディレクトリにしたもの)
     */
    public static function classFile(string $class): string
    {
        return str_replace('\\', DIRECTORY_SEPARATOR, $class) . '.php';
    }

    /**
     * ディレクトリがなければ作る。作れない場合は、警告を出さずに false を返す。
     *
     * @param string $directory ディレクトリ
     *
     * @return bool ディレクトリがある(作れた)なら true
     */
    private static function ensureDirectory(string $directory): bool
    {
        if (is_dir($directory)) {
            return true;
        }

        // 最も近い既存の祖先に書き込めなければ、作れない
        $ancestor = dirname($directory);
        while (!is_dir($ancestor) && dirname($ancestor) !== $ancestor) {
            $ancestor = dirname($ancestor);
        }

        if (!is_writable($ancestor)) {
            return false;
        }

        return mkdir($directory, 0o777, true) || is_dir($directory);
    }
}
