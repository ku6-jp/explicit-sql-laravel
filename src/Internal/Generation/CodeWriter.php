<?php

declare(strict_types=1);

namespace ExplicitSql\Internal\Generation;

/**
 * 生成するクラスのコードを組み立てる(design.md 5.2)。検査は DaoGenerator が済ませてから呼ぶ。
 *
 * @internal
 */
final class CodeWriter
{
    /** 生成するクラスの名前空間の接頭辞 */
    public const string NAMESPACE_PREFIX = 'ExplicitSql\\Generated\\';

    /** 生成したコードのメソッドの本体の字下げ */
    private const string INDENT = '        ';

    /**
     * 生成するクラスのコードを組み立てる。
     *
     * @param \ReflectionClass<object> $dao `#[AutoImplement]` を付けたクラスかインターフェース
     * @param list<MethodSpec> $methods 自動実装するメソッド
     * @param string $version ライブラリのバージョン
     *
     * @return string PHP のコード
     */
    public static function write(\ReflectionClass $dao, array $methods, string $version): string
    {
        $generated = self::NAMESPACE_PREFIX . $dao->getName();
        $separator = strrpos($generated, '\\');
        $namespace = substr($generated, 0, (int) $separator);
        $shortName = substr($generated, (int) $separator + 1);
        $extends = $dao->isInterface()
            ? sprintf('extends \\%s implements \\%s', \ExplicitSql\Dao::class, $dao->getName())
            : sprintf('extends \\%s', $dao->getName());

        $code = "<?php\n\ndeclare(strict_types=1);\n\n";
        $code .= sprintf("// 生成: explicit-sql %s / 元: %s。編集しないこと\n", $version, $dao->getName());
        $code .= sprintf("namespace %s;\n\n", $namespace);
        $code .= "/** @internal */\n";
        $code .= sprintf("final class %s %s\n{\n", $shortName, $extends);

        foreach ($methods as $method) {
            $code .= self::method($method) . "\n";
        }

        $code .= "    private const array EXPLICIT_SQL = [\n";
        foreach ($methods as $method) {
            $code .= self::constantEntry($method);
        }

        $code .= "    ];\n}\n";

        return $code;
    }

    /**
     * 型の宣言を、生成するコードの書き方にする(クラスは先頭に `\` を付け、`self` / `parent` を宣言したクラスの名前にする)。
     *
     * @param \ReflectionType $type リフレクションの型
     * @param \ReflectionClass<object> $declaringClass 型を宣言したクラス
     *
     * @return string 型の宣言
     */
    public static function type(\ReflectionType $type, \ReflectionClass $declaringClass): string
    {
        if ($type instanceof \ReflectionUnionType) {
            return implode('|', array_map(
                static fn(\ReflectionType $member): string => $member instanceof \ReflectionIntersectionType
                    ? '(' . self::type($member, $declaringClass) . ')'
                    : self::type($member, $declaringClass),
                $type->getTypes(),
            ));
        }

        if ($type instanceof \ReflectionIntersectionType) {
            return implode('&', array_map(static fn(\ReflectionType $member): string => self::type($member, $declaringClass), $type->getTypes()));
        }

        if (!$type instanceof \ReflectionNamedType) {
            throw new \ExplicitSql\Exceptions\InternalErrorException('Unknown reflection type.');
        }

        $name = $type->getName();
        $text = match (strtolower($name)) {
            'self' => '\\' . $declaringClass->getName(),
            'parent' => '\\' . DeclaredType::parentName($declaringClass),
            'static' => 'static',
            default => $type->isBuiltin() ? $name : '\\' . $name,
        };
        $nullable = $type->allowsNull() && !in_array(strtolower($name), ['mixed', 'null'], true);

        return $nullable ? '?' . $text : $text;
    }

    /**
     * 引数の既定値を、生成するコードの書き方にする(定数式だけ。requirements.md 3.3)。
     *
     * @param \ReflectionParameter $parameter 引数(既定値があるもの)
     *
     * @return ?string 既定値のコード。書き写せない既定値(`new Foo()` や private の定数など)なら null
     */
    public static function defaultValue(\ReflectionParameter $parameter): ?string
    {
        if (!$parameter->isDefaultValueConstant()) {
            return self::value($parameter->getDefaultValue(), 0);
        }

        $name = (string) $parameter->getDefaultValueConstantName();
        $declaringClass = $parameter->getDeclaringClass() ?? throw new \ExplicitSql\Exceptions\InternalErrorException('A method parameter has no declaring class.');

        if (str_contains($name, '::')) {
            [$class, $constant] = explode('::', $name, 2);
            $class = match (strtolower($class)) {
                'self', 'static' => $declaringClass->getName(),
                'parent' => DeclaredType::parentName($declaringClass),
                default => $class,
            };

            if (!class_exists($class) && !interface_exists($class)) {
                return null;
            }

            // 生成するクラスから参照できない定数は書き写せない(enum の case は public の定数として扱われる)
            $reflection = new \ReflectionClassConstant($class, $constant);

            return $reflection->isPrivate() ? null : '\\' . $class . '::' . $constant;
        }

        // 名前空間の中で書いたグローバルな定数は、名前空間付きの名前で返る(PHP_INT_MAX が App\PHP_INT_MAX になる)
        if (defined($name)) {
            return '\\' . $name;
        }

        $global = substr($name, (int) strrpos($name, '\\') + 1);

        return defined($global) ? '\\' . $global : null;
    }

    /**
     * 1つのメソッドのコードを組み立てる。
     *
     * @param MethodSpec $spec 自動実装するメソッド
     *
     * @return string メソッドのコード
     */
    private static function method(MethodSpec $spec): string
    {
        $method = $spec->method;
        $declaringClass = $method->getDeclaringClass();

        $parameters = [];
        $values = [];
        foreach ($method->getParameters() as $parameter) {
            $text = sprintf('%s $%s', self::type($parameter->getType() ?? throw new \ExplicitSql\Exceptions\InternalErrorException('A parameter has no type.'), $declaringClass), $parameter->getName());
            if ($parameter->isDefaultValueAvailable()) {
                $text .= ' = ' . (self::defaultValue($parameter) ?? throw new \ExplicitSql\Exceptions\InternalErrorException('An unsupported default value was not reported.'));
            }

            $parameters[] = $text;
            $values[] = sprintf('%s => $%s', var_export($parameter->getName(), true), $parameter->getName());
        }

        $returnType = $method->getReturnType() ?? throw new \ExplicitSql\Exceptions\InternalErrorException('A method has no return type.');
        $entry = sprintf('self::EXPLICIT_SQL[%s]', var_export($method->getName(), true));
        $arguments = [
            ...($spec->target === null ? [] : [$spec->kind === MethodSpec::VALUE || $spec->kind === MethodSpec::COLUMN ? var_export($spec->target, true) : '\\' . $spec->target . '::class']),
            $entry . "['resolution']",
            '[' . implode(', ', $values) . ']',
            ...($spec->kind === MethodSpec::EXECUTE ? [] : [$spec->forWrite ? 'true' : 'false']),
            $entry . "['method']",
        ];
        $call = sprintf('$this->sql->internal()->%s(%s);', $spec->kind, implode(', ', $arguments));
        $isVoid = $returnType instanceof \ReflectionNamedType && $returnType->getName() === 'void';

        return sprintf(
            "    #[\\Override]\n    %s function %s(%s): %s\n    {\n%s%s%s\n    }\n",
            $method->isProtected() ? 'protected' : 'public',
            $method->getName(),
            implode(', ', $parameters),
            self::type($returnType, $declaringClass),
            self::INDENT,
            $isVoid ? '' : 'return ',
            $call,
        );
    }

    /**
     * 定数 EXPLICIT_SQL の、1つのメソッドの要素を組み立てる。
     *
     * @param MethodSpec $spec 自動実装するメソッド
     *
     * @return string 要素のコード
     */
    private static function constantEntry(MethodSpec $spec): string
    {
        return sprintf(
            "        %s => [\n            'method' => %s,\n            'source' => %s,\n            'resolution' => %s,\n        ],\n",
            var_export($spec->method->getName(), true),
            var_export($spec->name(), true),
            self::nowdoc($spec->sql),
            self::value($spec->resolution, 3) ?? throw new \ExplicitSql\Exceptions\InternalErrorException('The resolution contains an object.'),
        );
    }

    /**
     * 文字列を、Nowdoc で書く。終端の記号は、文字列に現れないものを選ぶ(design.md 5.2)。
     *
     * @param string $text 文字列
     *
     * @return string Nowdoc のコード
     */
    private static function nowdoc(string $text): string
    {
        $indent = '                ';
        $marker = 'SQL';
        for ($i = 1; preg_match('/^\s*' . $marker . '\b/m', $text) === 1; $i++) {
            $marker = 'SQL_' . $i;
        }

        $lines = array_map(static fn(string $line): string => $line === '' ? '' : $indent . $line, explode("\n", $text));

        return "<<<'" . $marker . "'\n" . implode("\n", $lines) . "\n" . $indent . $marker;
    }

    /**
     * 値を、短い配列の構文のコードにする(引数の既定値と、解析結果のデータに使う)。配列を含まない配列は1行で書き、配列を含む配列は字下げして書く。
     *
     * @param mixed $value 値(配列、スカラー、null、enum の case)
     * @param non-negative-int $depth 字下げの深さ(4個の空白の数)
     *
     * @return ?string コード。書き写せない値(enum 以外のオブジェクト)を含めば null
     */
    private static function value(mixed $value, int $depth): ?string
    {
        if ($value instanceof \UnitEnum) {
            return '\\' . $value::class . '::' . $value->name;
        }

        if (!is_array($value)) {
            return match (true) {
                $value === null => 'null',
                is_bool($value) => $value ? 'true' : 'false',
                is_int($value), is_float($value), is_string($value) => var_export($value, true),
                default => null,
            };
        }

        if ($value === []) {
            return '[]';
        }

        $isList = array_is_list($value);
        $items = [];
        $nested = false;
        foreach (array_keys($value) as $key) {
            $code = self::value($value[$key], $depth + 1);
            if ($code === null) {
                return null;
            }

            $nested = $nested || is_array($value[$key]) && $value[$key] !== [];
            $items[] = ($isList ? '' : var_export($key, true) . ' => ') . $code;
        }

        if (!$nested) {
            return '[' . implode(', ', $items) . ']';
        }

        $indent = str_repeat('    ', $depth + 1);

        return "[\n" . $indent . implode(",\n" . $indent, $items) . ",\n" . str_repeat('    ', $depth) . ']';
    }
}
