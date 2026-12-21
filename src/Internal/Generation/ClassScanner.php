<?php

declare(strict_types=1);

namespace ExplicitSql\Internal\Generation;

/**
 * 走査するディレクトリから、DAO のクラスを探す(design.md 5.1 の①②)。
 *
 * ファイルは実行しない。トークンの解析でクラス名を得て、オートローダーで読み込めたものだけを、リフレクションで確かめる。
 *
 * @internal
 */
final class ClassScanner
{
    /** 前段の絞り込みに使う文字列。DAO は必ず `ExplicitSql\` の名前を書く */
    private const string MARKER = 'ExplicitSql';

    /**
     * ディレクトリの下の PHP ファイルと、その更新日時を返す(サブディレクトリも含む)。存在しないディレクトリは読み飛ばす。
     *
     * @param list<string> $directories ディレクトリ
     *
     * @return array<string, int> ファイルのパス => 更新日時(パスの順)
     */
    public static function files(array $directories): array
    {
        $files = [];
        foreach ($directories as $directory) {
            if (!is_dir($directory)) {
                continue;
            }

            $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS));
            foreach ($iterator as $file) {
                if (!$file instanceof \SplFileInfo || !$file->isFile() || $file->getExtension() !== 'php') {
                    continue;
                }

                $files[$file->getPathname()] = (int) $file->getMTime();
            }
        }

        ksort($files);

        return $files;
    }

    /**
     * ファイルで宣言したクラス(インターフェース、トレイト、enum を含む)のうち、DAO の自動実装の対象(`#[AutoImplement]` を付けたもの)を返す。
     *
     * @param string $file ファイルのパス
     *
     * @return list<class-string> 自動実装の対象のクラス
     */
    public static function daos(string $file): array
    {
        $code = file_get_contents($file);
        if ($code === false || !str_contains($code, self::MARKER)) {
            return [];
        }

        $daos = [];
        foreach (self::declaredClasses($code) as $class) {
            // オートローダーで読み込めないクラスは、DAO でないものとして読み飛ばす(requirements.md 3.3)
            if (!class_exists($class) && !interface_exists($class) && !trait_exists($class)) {
                continue;
            }

            if (new \ReflectionClass($class)->getAttributes(\ExplicitSql\Attributes\AutoImplement::class) === []) {
                continue;
            }

            $daos[] = $class;
        }

        return $daos;
    }

    /**
     * PHP のコードで宣言したクラスの名前を、トークンの解析で得る。
     *
     * @param string $source PHP のコード
     *
     * @return list<string> 完全修飾名(先頭の `\` なし)
     */
    public static function declaredClasses(string $source): array
    {
        $tokens = array_values(array_filter(
            \PhpToken::tokenize($source),
            static fn(\PhpToken $item): bool => !$item->isIgnorable(),
        ));

        $classes = [];
        $namespace = '';
        foreach ($tokens as $index => $token) {
            $next = $tokens[$index + 1] ?? null;
            if ($token->is(T_NAMESPACE)) {
                // `namespace App\Dao;` と `namespace App\Dao { ... }`。グローバルの `namespace { ... }` は名前を持たない
                $namespace = $next !== null && $next->is([T_STRING, T_NAME_QUALIFIED]) ? $next->text . '\\' : '';
                continue;
            }

            // 名前が続くものだけが宣言である(`Foo::class` や無名クラスの `new class` を除く)
            if ($token->is([T_CLASS, T_INTERFACE, T_TRAIT, T_ENUM]) && $next !== null && $next->is(T_STRING)) {
                $classes[] = $namespace . $next->text;
            }
        }

        return $classes;
    }
}
