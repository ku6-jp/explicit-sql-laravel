<?php

declare(strict_types=1);

namespace ExplicitSql\Internal\Generation;

use ExplicitSql\Internal\Template\Node;

/**
 * 型の照合(T2。requirements.md 3.3、design.md 5.3)。部品の解決の結果を、メソッドの引数の型を持ってたどり、使い方に合わない型を見つける。
 *
 * 値の参照ごとに「その位置での型」を持つ。型が「不明」(配列の要素から先)のものは照合しない。
 *
 * @phpstan-import-type Resolution from Node
 * @phpstan-import-type ResolvedFragment from Node
 * @phpstan-import-type AnyNode from Node
 * @phpstan-import-type Value from Node
 * @phpstan-import-type Condition from Node
 * @phpstan-type Entry array{?DeclaredType, ?\ReflectionProperty}
 *
 * @internal
 */
final class TypeChecker
{
    /** 日時の型(`format()` と、バインドできるクラス。Binder と同じ) */
    private const array DATE_TIME_TYPES = [
        \DateTimeInterface::class,
        \Brick\DateTime\LocalDate::class,
        \Brick\DateTime\LocalTime::class,
        \Brick\DateTime\LocalDateTime::class,
        \Brick\DateTime\YearMonth::class,
    ];

    /** そのままバインドできる組み込みの型 */
    private const array SCALAR_TYPES = ['int', 'float', 'string', 'bool', 'true', 'false'];

    /** プロパティの変換を指定するアトリビュート(Binder がバインドに使うもの) */
    private const array PROPERTY_ATTRIBUTES = [
        \ExplicitSql\Attributes\Json::class,
        \ExplicitSql\Attributes\JsonListOf::class,
        \ExplicitSql\Attributes\Cast::class,
        \ExplicitSql\Attributes\Format::class,
    ];

    /**
     * 見つけた誤り(メッセージ)。
     *
     * @var list<string>
     */
    private array $errors = [];

    /**
     * たどっている範囲の include の対応(部品名 => 部品の ID)。
     *
     * @var array<string, string>
     */
    private array $includes = [];

    /**
     * 解決した部品(部品の ID => 部品)。
     *
     * @var array<string, ResolvedFragment>
     */
    private array $fragments = [];

    /** たどっている部品の ID。部品の外なら null */
    private ?string $fragment = null;

    /**
     * 作る。
     *
     * @param \ExplicitSql\Internal\Hydration\PlanBuilder $plans データクラスの計画(json() のデータクラスの検査に使う)
     */
    public function __construct(
        private readonly \ExplicitSql\Internal\Hydration\PlanBuilder $plans,
    ) {}

    /**
     * テンプレートの使い方と、引数の型を照合する。
     *
     * @param Resolution $resolution 部品の解決の結果
     * @param array<string, DeclaredType> $parameters 引数の型(変数名 => 型)
     *
     * @return list<string> 見つけた誤り(`Template type error on line 3: ...` の形)
     */
    public function check(array $resolution, array $parameters): array
    {
        $this->errors = [];
        $this->includes = $resolution['includes'];
        $this->fragments = $resolution['fragments'];
        $this->fragment = null;

        $env = [];
        foreach ($parameters as $name => $type) {
            $env[$name] = [$type, null];
        }

        $this->visitNodes($resolution['analysis']['tree'], $env, []);

        return $this->errors;
    }

    /**
     * ノードのリストを照合する。
     *
     * @param list<AnyNode> $nodes ノード
     * @param array<string, Entry> $env 変数の型(変数名 => 型と、値を取り出したプロパティ)
     * @param array<string, true> $nonNull null でないことがわかっている値の参照(`$x->prop` の形)
     */
    private function visitNodes(array $nodes, array $env, array $nonNull): void
    {
        foreach ($nodes as $node) {
            $this->visitNode($node, $env, $nonNull);
        }
    }

    /**
     * ノードを1つ照合する。
     *
     * @param AnyNode $node ノード
     * @param array<string, Entry> $env 変数の型
     * @param array<string, true> $nonNull null でないことがわかっている値の参照
     */
    private function visitNode(array $node, array $env, array $nonNull): void
    {
        switch ($node['type']) {
            case Node::TEXT:
            case Node::IDENTIFIER:
                return;

            case Node::OUTPUT:
                [$type, $property] = $this->typeOf($node['value'], $env, $nonNull, $node['line']);
                $this->checkOutput($node['value'], $type, $property, $node['option'], $node['line']);
                return;

            case Node::SPREAD:
            case Node::ROWS:
                [$type] = $this->typeOf($node['value'], $env, $nonNull, $node['line']);
                if ($type !== null && ($type->nullable || !$type->isOnly(['array']))) {
                    $this->error($node['line'], sprintf('%s (%s) must be array to be expanded.', self::describe($node['value']), $type->describe()));
                }

                return;

            case Node::IF:
                [$truthy, $falsy] = $this->checkCondition($node['condition'], $env, $nonNull, $node['line']);
                /** @var list<AnyNode> $then */
                $then = $node['then'];
                $this->visitNodes($then, $env, $nonNull + $truthy);
                /** @var list<AnyNode> $else */
                $else = $node['else'] ?? [];
                $this->visitNodes($else, $env, $nonNull + $falsy);
                return;

            case Node::MATCH:
                $this->checkMatch($node, $env, $nonNull);
                return;

            case Node::INCLUDE:
                $this->checkInclude($node, $env, $nonNull);
                return;

            default:
                // 種類は型で限られており、すべての case を書いている。case を書き忘れると、この expect が満たされず Mago が警告する
                // @mago-expect analysis:unreachable-switch-default
                throw new \ExplicitSql\Exceptions\InternalErrorException('Unknown node type.');
        }
    }

    /**
     * 値の埋め込み(`{{ $v }}` とオプション付き)を照合する。
     *
     * @param Value $value 値の参照
     * @param ?DeclaredType $type 値の型。不明なら null
     * @param ?\ReflectionProperty $property 値を取り出したプロパティ。なければ null
     * @param ?int $option オプション
     * @param int $line 行番号
     */
    private function checkOutput(array $value, ?DeclaredType $type, ?\ReflectionProperty $property, ?int $option, int $line): void
    {
        if ($type === null) {
            return;
        }

        $subject = sprintf('%s (%s)', self::describe($value), $type->describe());

        switch ($option) {
            case null:
                if ($property !== null && $property->getAttributes(\ExplicitSql\Attributes\Embedded::class) !== []) {
                    $this->error($line, sprintf('%s is #[Embedded], so it cannot be bound as a whole. Refer to each of its properties instead.', $subject));
                    return;
                }

                // プロパティの変換のアトリビュートがあれば、その変換でバインドする(requirements.md 4.2)
                if ($property !== null && self::hasConversionAttribute($property)) {
                    return;
                }

                foreach ($type->names as $name) {
                    if (self::isBindable($name)) {
                        continue;
                    }

                    $this->error($line, sprintf('%s cannot be bound: %s is not a bindable type.', $subject, $name));
                    return;
                }

                return;

            case Node::OPTION_CONTAINS:
            case Node::OPTION_STARTS_WITH:
            case Node::OPTION_ENDS_WITH:
                if ($type->nullable || !$type->isOnly(['string'])) {
                    $this->error($line, sprintf('%s must be string for LIKE options (contains(), startsWith(), endsWith()). If it can be null, check it with {%% if %s !== null %%}.', $subject, self::describe($value)));
                }

                return;

            case Node::OPTION_FORMAT:
                foreach ($type->names as $name) {
                    if (self::isDateTime($name)) {
                        continue;
                    }

                    $this->error($line, sprintf('%s must be a date-time type (DateTimeInterface or a brick/date-time type) for format().', $subject));
                    return;
                }

                return;

            case Node::OPTION_JSON:
                foreach ($type->names as $name) {
                    $error = $this->jsonError($name);
                    if ($error !== null) {
                        $this->error($line, sprintf('%s cannot be converted to JSON: %s', $subject, $error));
                        return;
                    }
                }

                return;

            case Node::OPTION_CAST:
                // Caster::toDatabase() の引数は mixed のため、照合する相手の型がない(requirements.md 3.3)
                return;

            default:
                throw new \ExplicitSql\Exceptions\InternalErrorException('Unknown option.');
        }
    }

    /**
     * 条件式を照合し、真の側と偽の側で null でないとわかる値の参照を返す(design.md 5.3)。
     *
     * @param Condition $condition 条件式
     * @param array<string, Entry> $env 変数の型
     * @param array<string, true> $nonNull null でないことがわかっている値の参照
     * @param int $line 行番号
     *
     * @return array{array<string, true>, array<string, true>} 真の側と、偽の側で null でないとわかる値の参照
     */
    private function checkCondition(array $condition, array $env, array $nonNull, int $line): array
    {
        switch ($condition['type']) {
            case Node::COND_BOOL:
                [$type] = $this->typeOf($condition['value'], $env, $nonNull, $line);
                if ($type !== null && ($type->nullable || !$type->isOnly(['bool', 'true', 'false']))) {
                    $this->error($line, sprintf('%s (%s) must be bool to be used as a condition.', self::describe($condition['value']), $type->describe()));
                }

                return [[], []];

            case Node::COND_IS_NULL:
                [$type] = $this->typeOf($condition['value'], $env, $nonNull, $line);
                if ($type !== null && !$type->nullable) {
                    $this->error($line, sprintf('%s (%s) is never null here, so the null check always gives the same result.', self::describe($condition['value']), $type->describe()));
                }

                $key = [self::describe($condition['value']) => true];

                return $condition['negated'] ? [$key, []] : [[], $key];

            case Node::COND_NOT:
                /** @var Condition $operand */
                $operand = $condition['operand'];
                [$truthy, $falsy] = $this->checkCondition($operand, $env, $nonNull, $line);

                return [$falsy, $truthy];

            case Node::COND_AND:
                // 右辺は、左辺が真の側で照合する。全体が真なら、すべての真の側が成り立つ
                $truthy = [];
                foreach ($condition['operands'] as $operand) {
                    /** @var Condition $operand */
                    [$operandTruthy] = $this->checkCondition($operand, $env, $nonNull + $truthy, $line);
                    $truthy += $operandTruthy;
                }

                return [$truthy, []];

            case Node::COND_OR:
                // 右辺は、左辺が偽の側で照合する。全体が偽なら、すべての偽の側が成り立つ
                $falsy = [];
                foreach ($condition['operands'] as $operand) {
                    /** @var Condition $operand */
                    [, $operandFalsy] = $this->checkCondition($operand, $env, $nonNull + $falsy, $line);
                    $falsy += $operandFalsy;
                }

                return [[], $falsy];

            default:
                // 種類は型で限られており、すべての case を書いている。case を書き忘れると、この expect が満たされず Mago が警告する
                // @mago-expect analysis:unreachable-switch-default
                throw new \ExplicitSql\Exceptions\InternalErrorException('Unknown condition type.');
        }
    }

    /**
     * 候補からの選択(`{% match %}`)を照合する。
     *
     * @param array{type: Node::MATCH, line: int, subject: Value, arms: list<array{values: list<int|string>, body: list<array<string, mixed>>}>, default: ?list<array<string, mixed>>} $node ノード
     * @param array<string, Entry> $env 変数の型
     * @param array<string, true> $nonNull null でないことがわかっている値の参照
     */
    private function checkMatch(array $node, array $env, array $nonNull): void
    {
        [$type] = $this->typeOf($node['subject'], $env, $nonNull, $node['line']);
        if ($type !== null) {
            // case のラベルは、パーサーがすべて同じ種類(整数か文字列)であることを確かめている
            $first = $node['arms'][0]['values'][0] ?? null;
            $required = $first === null ? ['int', 'string'] : [is_int($first) ? 'int' : 'string'];

            if ($type->nullable && $node['default'] === null) {
                $this->error($node['line'], sprintf('%s (%s) can be null, but the match has no {%% default %%}.', self::describe($node['subject']), $type->describe()));
            } elseif (!$type->isOnly($required)) {
                $this->error($node['line'], sprintf('%s (%s) must be %s to match the case labels.', self::describe($node['subject']), $type->describe(), implode(' or ', $required)));
            }
        }

        foreach ($node['arms'] as $arm) {
            /** @var list<AnyNode> $body */
            $body = $arm['body'];
            $this->visitNodes($body, $env, $nonNull);
        }

        /** @var list<AnyNode> $default */
        $default = $node['default'] ?? [];
        $this->visitNodes($default, $env, $nonNull);
    }

    /**
     * 部品の埋め込みを照合する。渡す値の型を、部品の中の照合の初期状態とする(design.md 5.3)。
     *
     * @param array{type: Node::INCLUDE, line: int, name: string, arguments: array<string, array{kind: Node::ARGUMENT_LITERAL, literal: string}|array{kind: Node::ARGUMENT_VALUE, value: Value}>} $node ノード
     * @param array<string, Entry> $env 変数の型
     * @param array<string, true> $nonNull null でないことがわかっている値の参照
     */
    private function checkInclude(array $node, array $env, array $nonNull): void
    {
        $id = $this->includes[$node['name']] ?? throw new \ExplicitSql\Exceptions\InternalErrorException(sprintf('Fragment %s was not resolved.', $node['name']));
        $fragment = $this->fragments[$id];

        $inner = [];
        foreach ($node['arguments'] as $name => $argument) {
            if ($argument['kind'] !== Node::ARGUMENT_VALUE) {
                continue;
            }

            $inner[$name] = $this->typeOf($argument['value'], $env, $nonNull, $node['line']);
        }

        $outer = [$this->includes, $this->fragment];
        $this->includes = $fragment['includes'];
        $this->fragment = $id;

        try {
            $this->visitNodes($fragment['analysis']['tree'], $inner, []);
        } finally {
            [$this->includes, $this->fragment] = $outer;
        }
    }

    /**
     * 値の参照の型を求める。誤りがあれば記録し、型を不明とする。
     *
     * @param Value $value 値の参照
     * @param array<string, Entry> $env 変数の型
     * @param array<string, true> $nonNull null でないことがわかっている値の参照
     * @param int $line 行番号
     *
     * @return Entry 型(不明なら null)と、最後に取り出したプロパティ
     */
    private function typeOf(array $value, array $env, array $nonNull, int $line): array
    {
        // 引数にない変数は、名前の照合で誤りにしている
        [$type, $property] = $env[$value['name']] ?? [null, null];
        $key = '$' . $value['name'];
        if ($type !== null && array_key_exists($key, $nonNull)) {
            $type = $type->withoutNull();
        }

        foreach ($value['path'] as $access) {
            if ($type === null) {
                return [null, null];
            }

            if ($access['access'] === Node::ACCESS_INDEX) {
                if ($type->nullable || !$type->isOnly(['array'])) {
                    $this->error($line, sprintf('%s (%s) must be array to read element [%s].', $key, $type->describe(), var_export($access['key'], true)));
                }

                // 配列の要素の型は宣言できないため、要素から先は照合しない(requirements.md 3.3)
                return [null, null];
            }

            $name = (string) $access['key'];
            if ($type->nullable) {
                $this->error($line, sprintf('%s (%s) can be null, so its property "%s" cannot be read. Check it with {%% if %s !== null %%}.', $key, $type->describe(), $name, $key));
                return [null, null];
            }

            [$type, $property] = $this->propertyType($key, $type, $name, $line);
            $key .= '->' . $name;
            if ($type !== null && array_key_exists($key, $nonNull)) {
                $type = $type->withoutNull();
            }
        }

        return [$type, $property];
    }

    /**
     * 型に宣言されたプロパティの型を求める。
     *
     * @param string $key 値の参照(メッセージ用)
     * @param DeclaredType $type プロパティを持つ値の型(null を含まない)
     * @param string $name プロパティ名
     * @param int $line 行番号
     *
     * @return Entry プロパティの型(誤りがあれば null)と、プロパティ(クラスが1つの場合)
     */
    private function propertyType(string $key, DeclaredType $type, string $name, int $line): array
    {
        $names = [];
        $nullable = false;
        $property = null;
        foreach ($type->names as $class) {
            if (!class_exists($class) && !interface_exists($class)) {
                $this->error($line, sprintf('%s (%s) has no property "%s": only objects of a declared class have properties.', $key, $type->describe(), $name));
                return [null, null];
            }

            $reflection = new \ReflectionClass($class);
            if (!$reflection->hasProperty($name)) {
                $this->error($line, sprintf('%s (%s) has no property "%s". Declare the property in %s.', $key, $type->describe(), $name, $class));
                return [null, null];
            }

            $property = $reflection->getProperty($name);
            if (!$property->isPublic() || $property->isStatic()) {
                $this->error($line, sprintf('%s: property %s::$%s must be public and non-static to be used in a template.', $key, $class, $name));
                return [null, null];
            }

            $propertyType = DeclaredType::fromReflection($property->getType(), $property->getDeclaringClass());
            if ($propertyType === null) {
                $this->error($line, sprintf('%s: property %s::$%s has no type declaration.', $key, $class, $name));
                return [null, null];
            }

            $names = [...$names, ...$propertyType->names];
            $nullable = $nullable || $propertyType->nullable;
        }

        // クラスが2つ以上なら、どのクラスのプロパティのアトリビュートを使うかは実行時に決まる
        return [new DeclaredType(array_values(array_unique($names)), $nullable), count($type->names) === 1 ? $property : null];
    }

    /**
     * 型を JSON に変換できない理由を返す(JsonEncoder が実行時に受け付ける範囲。requirements.md 3.3)。
     *
     * @param string $name 型の名前
     *
     * @return ?string 変換できない理由(英文)。変換できれば null
     */
    private function jsonError(string $name): ?string
    {
        if ($name === 'array' || in_array($name, self::SCALAR_TYPES, true) || self::isBindable($name)) {
            return null;
        }

        if (!class_exists($name)) {
            return sprintf('%s is not an array, a scalar, a bindable class or a data class.', $name);
        }

        if (is_a($name, \UnitEnum::class, true)) {
            return sprintf('%s is an enum without values.', $name);
        }

        try {
            $this->plans->plan($name, true);
        } catch (\ExplicitSql\Exceptions\DataClassDefinitionException $e) {
            return $e->getMessage();
        }

        return null;
    }

    /**
     * 型の値を、そのままバインドできるかを返す(requirements.md 4.2 の逆方向の変換の表)。
     *
     * @param string $name 型の名前
     *
     * @return bool バインドできれば true
     */
    private static function isBindable(string $name): bool
    {
        if (in_array($name, self::SCALAR_TYPES, true)) {
            return true;
        }

        if (!class_exists($name) && !interface_exists($name)) {
            return false;
        }

        return (
            is_a($name, \ExplicitSql\DatabaseValue::class, true)
                || is_a($name, \BackedEnum::class, true)
                || $name === \BcMath\Number::class
                || self::isDateTime($name)
        );
    }

    /**
     * 型が日時の型かを返す。
     *
     * @param string $name 型の名前
     *
     * @return bool 日時の型なら true
     */
    private static function isDateTime(string $name): bool
    {
        foreach (self::DATE_TIME_TYPES as $dateTime) {
            if (is_a($name, $dateTime, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * プロパティに、変換を指定するアトリビュートがあるかを返す。
     *
     * @param \ReflectionProperty $property プロパティ
     *
     * @return bool あれば true
     */
    private static function hasConversionAttribute(\ReflectionProperty $property): bool
    {
        foreach (self::PROPERTY_ATTRIBUTES as $attribute) {
            if ($property->getAttributes($attribute) !== []) {
                return true;
            }
        }

        return false;
    }

    /**
     * 誤りを記録する。
     *
     * @param int $line 行番号
     * @param string $detail 誤りの内容
     */
    private function error(int $line, string $detail): void
    {
        $this->errors[] = $this->fragment === null
            ? sprintf('Template type error on line %d: %s', $line, $detail)
            : sprintf('Template type error in fragment %s on line %d: %s', $this->fragment, $line, $detail);
    }

    /**
     * 値の参照を、テンプレートの書き方で表す(`$row['user']->name` など)。
     *
     * @param Value $value 値の参照
     *
     * @return string テンプレートの書き方で表した値
     */
    private static function describe(array $value): string
    {
        $text = '$' . $value['name'];
        foreach ($value['path'] as $access) {
            $text .= $access['access'] === Node::ACCESS_PROPERTY ? '->' . $access['key'] : '[' . var_export($access['key'], true) . ']';
        }

        return $text;
    }
}
