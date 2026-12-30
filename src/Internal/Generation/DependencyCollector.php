<?php

declare(strict_types=1);

namespace ExplicitSql\Internal\Generation;

/**
 * DAO が依存するクラスのファイルを、リフレクションでたどって集める(requirements.md 3.3、design.md 5.5)。開発環境の再生成の判定に使う。
 *
 * たどるもの: 親クラス、トレイト、インターフェース、メソッドの引数と戻り値の型、プロパティの型、
 * アトリビュートのクラスとその引数に書いたクラス名、アトリビュートを付けた定数(部品)とアトリビュートの引数の文字列に書いた `クラス名::class`(`cast()` の変換クラス)。
 * PHP の組み込みのクラス、`vendor/` の下のクラス、このライブラリ自身のクラスは、たどらない。
 *
 * @internal
 */
final readonly class DependencyCollector
{
    /** クラス名の形 */
    private const string CLASS_NAME = '[A-Za-z_\x80-\xff][A-Za-z0-9_\x80-\xff]*(?:\\\\[A-Za-z_\x80-\xff][A-Za-z0-9_\x80-\xff]*)*';

    /**
     * たどらないディレクトリ(この下のファイルのクラスは、依存に含めない)。
     *
     * @var list<string>
     */
    private array $excluded;

    /**
     * 作る。`vendor/` は、Composer のオートローダーのクラスのファイルの場所から求める。
     */
    public function __construct()
    {
        $loader = new \ReflectionClass(\Composer\Autoload\ClassLoader::class)->getFileName();
        $excluded = [dirname(__DIR__, 2) . DIRECTORY_SEPARATOR];
        if ($loader !== false) {
            $excluded[] = dirname($loader, 2) . DIRECTORY_SEPARATOR;
        }

        $this->excluded = $excluded;
    }

    /**
     * クラスが依存するファイルと、その更新日時を返す(クラス自身のファイルを含む)。
     *
     * @param class-string $class DAO のクラス
     *
     * @return array<string, int> ファイルのパス => 更新日時(パスの順)
     */
    public function files(string $class): array
    {
        $files = [];
        $visited = [];
        $queue = [$class];
        while ($queue !== []) {
            $name = ltrim(array_shift($queue), '\\');
            $key = strtolower($name);
            if (array_key_exists($key, $visited)) {
                continue;
            }

            $visited[$key] = true;
            if (!class_exists($name) && !interface_exists($name) && !trait_exists($name)) {
                continue;
            }

            $reflection = new \ReflectionClass($name);
            $file = $reflection->getFileName();
            if ($file === false || $this->isExcluded($file)) {
                continue;
            }

            $mtime = filemtime($file);
            $files[$file] = $mtime === false ? 0 : $mtime;
            $queue = [...$queue, ...self::references($reflection)];
        }

        ksort($files);

        return $files;
    }

    /**
     * 記録してから、どのファイルも変更されていないかを返す(design.md 5.5)。
     *
     * 記録した更新日時が、記録したときの走査を始めた時刻と同じ秒か、それより後の場合は、
     * 更新日時が同じでも、同じ秒の中で変更された可能性があるため、変更されたものとみなす。
     *
     * @param array<string, int> $files ファイルのパス => 記録した更新日時
     * @param int $since 記録したときの、走査を始めた時刻(Unix 時刻)
     *
     * @return bool すべて変更されていなければ true(ファイルが消えていれば false)
     */
    public static function unchanged(array $files, int $since): bool
    {
        foreach ($files as $file => $mtime) {
            if (!self::settled($mtime, $since) || !is_file($file) || filemtime($file) !== $mtime) {
                return false;
            }
        }

        return true;
    }

    /**
     * 記録した更新日時が、走査を始めた時刻より前の秒か(同じ秒の中で変更されていても見分けられない値でないか)を返す。
     *
     * @param int $mtime 記録した更新日時
     * @param int $since 記録したときの、走査を始めた時刻(Unix 時刻)
     *
     * @return bool 前の秒なら true
     */
    public static function settled(int $mtime, int $since): bool
    {
        return $mtime < $since;
    }

    /**
     * クラスが参照するクラスの名前を集める。
     *
     * @param \ReflectionClass<object> $class クラス
     *
     * @return list<string> クラスの名前(存在しないものも含む)
     */
    private static function references(\ReflectionClass $class): array
    {
        $names = [...$class->getInterfaceNames(), ...$class->getTraitNames()];
        $parent = $class->getParentClass();
        if ($parent !== false) {
            $names[] = $parent->getName();
        }

        $names = [...$names, ...self::attributeReferences($class->getAttributes())];

        foreach ($class->getMethods() as $method) {
            $names = [...$names, ...self::typeNames($method->getReturnType()), ...self::attributeReferences($method->getAttributes())];
            foreach ($method->getParameters() as $parameter) {
                $names = [...$names, ...self::typeNames($parameter->getType()), ...self::attributeReferences($parameter->getAttributes())];
            }
        }

        foreach ($class->getProperties() as $property) {
            $names = [...$names, ...self::typeNames($property->getType()), ...self::attributeReferences($property->getAttributes())];
        }

        foreach ($class->getReflectionConstants() as $constant) {
            $attributes = $constant->getAttributes();
            if ($attributes === []) {
                continue;
            }

            // 部品(#[Fragment])のテンプレートに書いた cast() の変換クラス
            $names = [...$names, ...self::attributeReferences($attributes), ...self::valueReferences($constant->getValue())];
        }

        return $names;
    }

    /**
     * アトリビュートのクラスと、その引数に書いたクラス名を集める。
     *
     * @param list<\ReflectionAttribute<object>> $attributes アトリビュート
     *
     * @return list<string> クラスの名前
     */
    private static function attributeReferences(array $attributes): array
    {
        $names = [];
        foreach ($attributes as $attribute) {
            $names = [...$names, $attribute->getName(), ...self::valueReferences($attribute->getArguments())];
        }

        return $names;
    }

    /**
     * 値(文字列か配列)に書いたクラス名を集める。文字列全体がクラス名であるもの(`UserRow::class` の値)と、
     * 文字列の中の `クラス名::class`(テンプレートの `cast()`)を対象とする。
     *
     * @param mixed $value 値
     *
     * @return list<string> クラスの名前
     */
    private static function valueReferences(mixed $value): array
    {
        if (is_array($value)) {
            $names = [];
            foreach (array_keys($value) as $key) {
                $names = [...$names, ...self::valueReferences($value[$key])];
            }

            return $names;
        }

        if (!is_string($value)) {
            return [];
        }

        if (preg_match('/\A\\\\?' . self::CLASS_NAME . '\z/', $value) === 1) {
            return [$value];
        }

        $matches = [];
        preg_match_all('/(?<![A-Za-z0-9_\x80-\xff\\\\])\\\\?(' . self::CLASS_NAME . ')::class\b/', $value, $matches);

        return $matches[1];
    }

    /**
     * 型の宣言に書いたクラスの名前を集める。
     *
     * @param ?\ReflectionType $type 型
     *
     * @return list<string> クラスの名前(組み込みの型、`self`、`static`、`parent` は除く)
     */
    private static function typeNames(?\ReflectionType $type): array
    {
        if ($type instanceof \ReflectionNamedType) {
            return $type->isBuiltin() || in_array(strtolower($type->getName()), ['self', 'static', 'parent'], true) ? [] : [$type->getName()];
        }

        if ($type instanceof \ReflectionUnionType || $type instanceof \ReflectionIntersectionType) {
            $names = [];
            foreach ($type->getTypes() as $member) {
                $names = [...$names, ...self::typeNames($member)];
            }

            return $names;
        }

        return [];
    }

    /**
     * ファイルが、たどらないディレクトリの下にあるかを返す。
     *
     * @param string $file ファイルのパス
     *
     * @return bool たどらないなら true
     */
    private function isExcluded(string $file): bool
    {
        foreach ($this->excluded as $directory) {
            if (str_starts_with($file, $directory)) {
                return true;
            }
        }

        return false;
    }
}
