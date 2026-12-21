<?php

declare(strict_types=1);

namespace ExplicitSql\Internal\Generation;

use ExplicitSql\Attributes;
use ExplicitSql\Exceptions\DataClassDefinitionException;
use ExplicitSql\Exceptions\SqlTemplateSyntaxException;

/**
 * 1つの DAO を検査し、実装クラスのコードを生成する(design.md 5.1 の③④、5.3.1)。
 *
 * 誤りは、見つけたものをすべて集めて、1つの DaoDefinitionException として投げる(requirements.md 3.3)。
 *
 * @internal
 */
final readonly class DaoGenerator
{
    /** 実行のアトリビュート => 実行の種類と、書き込み用の接続を使うか */
    private const array EXECUTION_ATTRIBUTES = [
        Attributes\FetchOne::class => [MethodSpec::ONE, false],
        Attributes\FetchOneForWrite::class => [MethodSpec::ONE, true],
        Attributes\FetchAll::class => [MethodSpec::ALL, false],
        Attributes\FetchAllForWrite::class => [MethodSpec::ALL, true],
        Attributes\FetchValue::class => [MethodSpec::VALUE, false],
        Attributes\FetchValueForWrite::class => [MethodSpec::VALUE, true],
        Attributes\FetchColumn::class => [MethodSpec::COLUMN, false],
        Attributes\FetchColumnForWrite::class => [MethodSpec::COLUMN, true],
        Attributes\FetchIterator::class => [MethodSpec::ITERATOR, false],
        Attributes\FetchIteratorForWrite::class => [MethodSpec::ITERATOR, true],
        Attributes\Execute::class => [MethodSpec::EXECUTE, false],
    ];

    /** FetchIterator の戻り値に書ける型(Generator を受け付ける型) */
    private const array ITERATOR_RETURN_TYPES = ['iterable', \Traversable::class, \Iterator::class, \Generator::class];

    /** テンプレートの解析(①〜③) */
    private \ExplicitSql\Internal\Template\TemplateParser $parser;

    /** 部品の解決(④) */
    private \ExplicitSql\Internal\Template\FragmentResolver $resolver;

    /** データクラスの計画(結果のデータクラスと、型の文字列の検査に使う) */
    private \ExplicitSql\Internal\Hydration\PlanBuilder $plans;

    /** DAO の接続名の読み取り */
    private \ExplicitSql\Internal\Execution\DaoConnections $connections;

    /**
     * 作る。
     *
     * @param \Closure(?string): string $drivers 接続名(null なら既定の接続)から、DB のドライバ名を返す処理(design.md 5.2)
     * @param string $version ライブラリのバージョン(生成するコードの先頭のコメントに書く。design.md 5.6)
     */
    public function __construct(
        private \Closure $drivers,
        private string $version,
    ) {
        $this->parser = new \ExplicitSql\Internal\Template\TemplateParser();
        $this->resolver = new \ExplicitSql\Internal\Template\FragmentResolver($this->parser);
        $this->plans = new \ExplicitSql\Internal\Hydration\PlanBuilder();
        $this->connections = new \ExplicitSql\Internal\Execution\DaoConnections();
    }

    /**
     * 生成するクラスの名前を返す(design.md 5.2)。
     *
     * @param class-string $class `#[AutoImplement]` を付けたクラスかインターフェース
     *
     * @return string 生成するクラスの完全修飾名(`ExplicitSql\Generated\` に元の名前を続けたもの)
     */
    public static function className(string $class): string
    {
        return CodeWriter::NAMESPACE_PREFIX . $class;
    }

    /**
     * DAO を検査し、実装クラスのコードを返す。
     *
     * @param class-string $class `#[AutoImplement]` を付けたクラスかインターフェース
     *
     * @return string 実装クラスのコード
     *
     * @throws \ExplicitSql\Exceptions\DaoDefinitionException 誤りがある場合(見つけた誤りを1行ずつ並べたもの)
     */
    public function generate(string $class): string
    {
        $dao = new \ReflectionClass($class);
        $errors = self::checkClass($dao);
        $methods = [];

        if ($errors === []) {
            try {
                $driver = ($this->drivers)($this->connections->name($class));
            } catch (\ExplicitSql\Exceptions\DaoDefinitionException $e) {
                $errors[] = $e->getMessage();
                $driver = null;
            }

            foreach ($dao->getMethods() as $method) {
                [$spec, $methodErrors] = $this->method($dao, $method, $driver);
                foreach ($methodErrors as $error) {
                    $errors[] = sprintf('%s::%s: %s', $method->getDeclaringClass()->getName(), $method->getName(), $error);
                }

                if ($spec !== null) {
                    $methods[] = $spec;
                }
            }
        }

        if ($errors !== []) {
            throw new \ExplicitSql\Exceptions\DaoDefinitionException(implode("\n", $errors));
        }

        return CodeWriter::write($dao, $methods, $this->version);
    }

    /**
     * クラスの宣言を検査する。
     *
     * @param \ReflectionClass<object> $dao DAO のクラスかインターフェース
     *
     * @return list<string> 見つけた誤り(`クラス名: ...` の形)
     */
    private static function checkClass(\ReflectionClass $dao): array
    {
        $name = $dao->getName();
        if ($dao->isTrait() || $dao->isEnum()) {
            return [sprintf('%s: #[AutoImplement] can only be used on an abstract class or an interface.', $name)];
        }

        if (!$dao->isInterface()) {
            if (!$dao->isAbstract()) {
                return [sprintf('%s: #[AutoImplement] is on a concrete class. Declare it abstract, or remove #[AutoImplement].', $name)];
            }

            if (!$dao->isSubclassOf(\ExplicitSql\Dao::class)) {
                return [sprintf('%s: a class with #[AutoImplement] must extend %s.', $name, \ExplicitSql\Dao::class)];
            }
        }

        if ($dao->hasConstant('EXPLICIT_SQL')) {
            return [sprintf('%s: the constant EXPLICIT_SQL is reserved for the generated class. Rename it.', $name)];
        }

        return [];
    }

    /**
     * メソッドを検査し、自動実装するメソッドなら、その情報を返す。
     *
     * @param \ReflectionClass<object> $dao DAO のクラスかインターフェース
     * @param \ReflectionMethod $method メソッド
     * @param ?string $driver DB のドライバ名。接続名を読み取れなかった場合は null(配列の展開を照らし合わせない)
     *
     * @return array{?MethodSpec, list<string>} 自動実装するメソッドの情報(対象でない場合や、誤りがある場合は null)と、見つけた誤り
     */
    private function method(\ReflectionClass $dao, \ReflectionMethod $method, ?string $driver): array
    {
        $found = [];
        foreach (self::EXECUTION_ATTRIBUTES as $attributeClass => $kind) {
            foreach ($method->getAttributes($attributeClass) as $attribute) {
                $found[] = [$attribute->newInstance(), $kind];
            }
        }

        if ($found === []) {
            return [null, $method->isAbstract() ? ['the abstract method has no execution attribute (such as #[FetchOne]). Add one, or implement the method.'] : []];
        }

        if (count($found) > 1) {
            return [null, ['the method has more than one execution attribute. Specify exactly one.']];
        }

        if (!$method->isAbstract()) {
            return [null, ['the method has an execution attribute, but it also has a body. Declare it abstract, or remove the attribute.']];
        }

        [[$attribute, [$kind, $forWrite]]] = $found;
        $target = match (true) {
            $attribute instanceof Attributes\FetchValue, $attribute instanceof Attributes\FetchValueForWrite, $attribute instanceof Attributes\FetchColumn, $attribute instanceof Attributes\FetchColumnForWrite => $attribute->type,
            $attribute instanceof Attributes\Execute => null,
            default => $attribute->class,
        };

        $errors = self::checkSignature($method);
        $parameters = self::parameterTypes($method);
        $resolution = null;

        try {
            $resolution = $this->resolver->resolve($this->parser->parse($attribute->sql), $dao->getName());
            if ($driver !== null) {
                \ExplicitSql\Internal\Execution\SpreadTyping::check($resolution, $driver);
            }
        } catch (SqlTemplateSyntaxException $e) {
            $errors[] = $e->getMessage();
        }

        if ($resolution !== null) {
            $errors = [...$errors, ...self::checkVariables($method, $resolution['analysis']['variables'])];
            $errors = [...$errors, ...new TypeChecker($this->plans)->check($resolution, $parameters)];
        }

        $errors = [...$errors, ...$this->checkReturnType($method, $kind, $target)];

        if ($errors !== [] || $resolution === null) {
            return [null, $errors];
        }

        return [new MethodSpec($method, $kind, $forWrite, $target, $attribute->sql, $resolution), []];
    }

    /**
     * メソッドの宣言(static、参照、引数の型、既定値)を検査する。
     *
     * @param \ReflectionMethod $method メソッド
     *
     * @return list<string> 見つけた誤り
     */
    private static function checkSignature(\ReflectionMethod $method): array
    {
        $errors = [];
        if ($method->isStatic()) {
            $errors[] = 'a static method cannot be auto-implemented.';
        }

        if ($method->returnsReference()) {
            $errors[] = 'a method that returns by reference cannot be auto-implemented.';
        }

        foreach ($method->getParameters() as $parameter) {
            $name = '$' . $parameter->getName();
            if ($parameter->isPassedByReference()) {
                $errors[] = sprintf('parameter %s is passed by reference. Pass it by value.', $name);
            }

            if ($parameter->isVariadic()) {
                $errors[] = sprintf('parameter %s is variadic. Use an array parameter (array %s) instead.', $name, $name);
            }

            if (!$parameter->hasType()) {
                $errors[] = sprintf('parameter %s has no type declaration.', $name);
            }

            if ($parameter->isDefaultValueAvailable()) {
                $error = self::defaultValueError($parameter);
                if ($error !== null) {
                    $errors[] = sprintf('the default value of parameter %s %s', $name, $error);
                }
            }
        }

        if (!$method->hasReturnType()) {
            $errors[] = 'the method has no return type declaration.';
        }

        return $errors;
    }

    /**
     * 引数の既定値を書き写せない理由を返す(requirements.md 3.3)。
     *
     * @param \ReflectionParameter $parameter 既定値のある引数
     *
     * @return ?string 書き写せない理由(英文の後半)。書き写せれば null
     */
    private static function defaultValueError(\ReflectionParameter $parameter): ?string
    {
        try {
            if (CodeWriter::defaultValue($parameter) !== null) {
                return null;
            }
        } catch (\ReflectionException $e) {
            return sprintf('cannot be evaluated: %s', $e->getMessage());
        }

        return $parameter->isDefaultValueConstant()
            ? sprintf('refers to %s, which cannot be referred to from the generated class (it is private, or not defined).', (string) $parameter->getDefaultValueConstantName())
            : 'is not supported. Use a constant expression (a scalar, null, an array, an enum case or a constant), not an object.';
    }

    /**
     * 引数の型を、型の照合(T2)の入力にする。
     *
     * @param \ReflectionMethod $method メソッド
     *
     * @return array<string, DeclaredType> 引数の型(変数名 => 型)。型の宣言がない引数は含めない(別に誤りとする)
     */
    private static function parameterTypes(\ReflectionMethod $method): array
    {
        $types = [];
        foreach ($method->getParameters() as $parameter) {
            $type = DeclaredType::fromReflection($parameter->getType(), $method->getDeclaringClass());
            if ($type !== null) {
                $types[$parameter->getName()] = $type;
            }
        }

        return $types;
    }

    /**
     * テンプレートの変数とメソッドの引数を照らし合わせる(requirements.md 3.3)。
     *
     * @param \ReflectionMethod $method メソッド
     * @param array<string, int> $variables テンプレートの変数(変数名 => 最初に現れた行番号)
     *
     * @return list<string> 見つけた誤り
     */
    private static function checkVariables(\ReflectionMethod $method, array $variables): array
    {
        $errors = [];
        $parameters = [];
        foreach ($method->getParameters() as $parameter) {
            $parameters[$parameter->getName()] = true;
        }

        foreach ($variables as $name => $line) {
            if (array_key_exists($name, $parameters)) {
                continue;
            }

            $errors[] = sprintf('Template error on line %d: $%s is not a parameter of the method.', $line, $name);
        }

        foreach (array_keys($parameters) as $name) {
            if (array_key_exists($name, $variables)) {
                continue;
            }

            $errors[] = sprintf('parameter $%s is not used in the template.', $name);
        }

        return $errors;
    }

    /**
     * 戻り値の型を、実行の種類と照らし合わせる(requirements.md 3.3、design.md 5.3)。
     *
     * @param \ReflectionMethod $method メソッド
     * @param string $kind 実行の種類(MethodSpec の定数)
     * @param ?string $target 結果のデータクラスか型の文字列。execute では null
     *
     * @return list<string> 見つけた誤り
     */
    private function checkReturnType(\ReflectionMethod $method, string $kind, ?string $target): array
    {
        $errors = [];
        $returnType = DeclaredType::fromReflection($method->getReturnType(), $method->getDeclaringClass());

        // 結果の型そのものの誤りは、戻り値の型の宣言がなくても報告する
        $resultError = $this->resultTypeError($kind, $target);
        if ($resultError !== null) {
            $errors[] = $resultError;
        }

        if ($returnType === null || $resultError !== null) {
            return $errors;
        }

        $declared = $returnType->describe();
        switch ($kind) {
            case MethodSpec::ONE:
                /** @var class-string $target */
                if (!$returnType->nullable) {
                    $errors[] = sprintf('the return type %s must be nullable for #[FetchOne], because it returns null when there is no row.', $declared);
                } elseif (!self::accepts($returnType, $target)) {
                    $errors[] = sprintf('the result class %s cannot be returned as %s.', $target, $declared);
                }

                break;

            case MethodSpec::ALL:
            case MethodSpec::COLUMN:
                if ($returnType->nullable || !$returnType->isOnly(['array'])) {
                    $errors[] = sprintf('the return type %s must be array.', $declared);
                }

                break;

            case MethodSpec::ITERATOR:
                if ($returnType->nullable || !$returnType->isOnly(self::ITERATOR_RETURN_TYPES)) {
                    $errors[] = sprintf('the return type %s must accept a Generator (iterable, Traversable, Iterator or Generator).', $declared);
                }

                break;

            case MethodSpec::VALUE:
                /** @var string $target */
                [$name, $nullable] = $this->plans->valueTypeName($target);
                if ($nullable && !$returnType->nullable || !self::accepts($returnType, $name)) {
                    $errors[] = sprintf("the result type '%s' cannot be returned as %s.", $target, $declared);
                }

                break;

            case MethodSpec::EXECUTE:
                if (!in_array($returnType->names, [['int'], ['void']], true) || $returnType->nullable) {
                    $errors[] = sprintf('the return type %s must be int (the number of affected rows) or void for #[Execute].', $declared);
                }

                break;

            default:
                throw new \ExplicitSql\Exceptions\InternalErrorException('Unknown execution kind.');
        }

        return $errors;
    }

    /**
     * 結果のデータクラスや型の文字列の誤りを返す。
     *
     * @param string $kind 実行の種類(MethodSpec の定数)
     * @param ?string $target 結果のデータクラスか型の文字列。execute では null
     *
     * @return ?string 誤り。なければ null
     */
    private function resultTypeError(string $kind, ?string $target): ?string
    {
        if ($target === null) {
            return null;
        }

        try {
            if ($kind === MethodSpec::VALUE || $kind === MethodSpec::COLUMN) {
                $this->plans->valueType($target);
            } else {
                $this->plans->plan($target);
            }
        } catch (DataClassDefinitionException $e) {
            return $e->getMessage();
        }

        return null;
    }

    /**
     * 宣言した型が、指定した型の値を受け付けるかを返す(PHP の代入の規則。null は見ない)。
     *
     * @param DeclaredType $declared 宣言した型
     * @param string $name 値の型の名前(組み込みの型は小文字)
     *
     * @return bool 受け付ければ true
     */
    private static function accepts(DeclaredType $declared, string $name): bool
    {
        foreach ($declared->names as $accepted) {
            $matches = match (true) {
                $accepted === 'mixed', $accepted === $name => true,
                $accepted === 'float' => $name === 'int',
                $accepted === 'object' => class_exists($name) || interface_exists($name),
                default => (class_exists($accepted) || interface_exists($accepted)) && is_a($name, $accepted, true),
            };
            if ($matches) {
                return true;
            }
        }

        return false;
    }
}
