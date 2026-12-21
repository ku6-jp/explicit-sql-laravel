<?php

declare(strict_types=1);

namespace ExplicitSql\Internal\Hydration;

use ExplicitSql\Exceptions\DataClassDefinitionException;
use ExplicitSql\Internal\Types\TypeHandler;

/**
 * データクラスのマッピング計画と、型の文字列の変換を組み立てて、キャッシュする(design.md 4.3)。
 *
 * データクラスの構造だけで判定できる誤りは、ここで DataClassDefinitionException にする。
 *
 * @internal
 */
final class PlanBuilder
{
    /** PHP の組み込みの型の名前(小文字。型の文字列で、クラス名と区別するため) */
    private const array BUILTIN_TYPES = [
        'int',
        'float',
        'string',
        'bool',
        'mixed',
        'array',
        'object',
        'iterable',
        'callable',
        'null',
        'void',
        'never',
        'false',
        'true',
        'self',
        'static',
        'parent',
    ];

    /** マッピングに関わるアトリビュート */
    private const array ATTRIBUTES = [
        \ExplicitSql\Attributes\Ignore::class,
        \ExplicitSql\Attributes\Column::class,
        \ExplicitSql\Attributes\Json::class,
        \ExplicitSql\Attributes\JsonListOf::class,
        \ExplicitSql\Attributes\Cast::class,
        \ExplicitSql\Attributes\Format::class,
        \ExplicitSql\Attributes\Embedded::class,
    ];

    /** 変換に関わるアトリビュート(1つのプロパティに1つだけ指定できる) */
    private const array CONVERSION_ATTRIBUTES = [
        \ExplicitSql\Attributes\Json::class,
        \ExplicitSql\Attributes\JsonListOf::class,
        \ExplicitSql\Attributes\Cast::class,
        \ExplicitSql\Attributes\Format::class,
        \ExplicitSql\Attributes\Embedded::class,
    ];

    /**
     * データクラス(JSON の中のクラスでは、後ろに `\0json` を付ける) => 計画
     *
     * @var array<string, MappingPlan>
     */
    private array $plans = [];

    /**
     * 外側の計画を組み立て終えてから組み立てる、JSON の中のクラス(design.md 4.3)
     *
     * @var list<class-string>
     */
    private array $pendingJsonClasses = [];

    /** 組み立て中の計画が、JSON の中のクラスの計画かどうか */
    private bool $json = false;

    /**
     * 型の文字列 => [変換, null を返せるかどうか]
     *
     * @var array<string, array{TypeHandler, bool}>
     */
    private array $valueTypes = [];

    /** 組み立て中の計画の、データクラスの名前(エラーのメッセージに使う) */
    private string $rootClass = '';

    /**
     * 組み立て中の計画の、すべての値の項目(番号の順)
     *
     * @var list<ValueMember>
     */
    private array $values = [];

    /**
     * 組み立て中の計画の、`#[Column]` で明示したカラム名 => 値の項目の番号
     *
     * @var array<string, int>
     */
    private array $columns = [];

    /**
     * 組み立て中の計画の、接頭辞 => (プロパティ名 => 値の項目の番号)
     *
     * @var array<string, array<string, int>>
     */
    private array $properties = [];

    /**
     * 組み立てる。
     *
     * @param TypeResolver $resolver 型から変換を選ぶ処理
     */
    public function __construct(
        private readonly TypeResolver $resolver = new TypeResolver(),
    ) {}

    /**
     * データクラスのマッピング計画を返す(初めてのクラスでは組み立てる)。
     *
     * `#[Json]` で JSON の中に含むクラスの計画も、このときに組み立てる。そのため、定義の誤りはすべてここで見つかる。
     *
     * @param string $class データクラス
     * @param bool $json JSON の中のクラスの計画かどうか(入れ子の `#[Json]` が解析済みの値を受け取る。design.md 4.3)
     *
     * @return MappingPlan 計画
     *
     * @throws DataClassDefinitionException データクラスの定義が誤っている場合
     */
    public function plan(string $class, bool $json = false): MappingPlan
    {
        $key = self::key($class, $json);
        if (array_key_exists($key, $this->plans)) {
            return $this->plans[$key];
        }

        $this->pendingJsonClasses = [];
        $plan = $this->build($class, $json);
        $built = [$key => $plan];

        // JSON の中のクラスは、組み立て中の状態を入れ子にしないよう、外側の計画を組み立て終えてから順に組み立てる。
        // 自分自身を含むクラスも、組み立て済みの計画を使い回すので終わる
        while ($this->pendingJsonClasses !== []) {
            $pending = array_shift($this->pendingJsonClasses);
            $pendingKey = self::key($pending, true);
            if (!array_key_exists($pendingKey, $this->plans) && !array_key_exists($pendingKey, $built)) {
                $built[$pendingKey] = $this->build($pending, true);
            }
        }

        // すべて組み立てられた場合だけキャッシュする(誤りがあれば、次に使うときにも例外にする)
        $this->plans += $built;

        return $plan;
    }

    /**
     * 計画のキャッシュのキーを作る。
     *
     * @param string $class データクラス
     * @param bool $json JSON の中のクラスの計画かどうか
     *
     * @return string キー
     */
    private static function key(string $class, bool $json): string
    {
        return $json ? $class . "\0json" : $class;
    }

    /**
     * fetchValue / fetchColumn の型の文字列を確かめ、型の名前と nullable かどうかを返す(自動実装の戻り値の型の照合に使う。design.md 5.3)。
     *
     * @param string $type 型の文字列
     *
     * @return array{string, bool} 型の名前(組み込みの型は小文字、クラスは先頭の `\` を除いた名前)と、null を返せるかどうか
     *
     * @throws DataClassDefinitionException 型の文字列が誤っている場合、対応しない型の場合
     */
    public function valueTypeName(string $type): array
    {
        [, $nullable] = $this->valueType($type);
        [$name] = self::parseType($type);

        return [in_array(strtolower($name), self::BUILTIN_TYPES, true) ? strtolower($name) : $name, $nullable];
    }

    /**
     * fetchValue / fetchColumn の型の文字列の変換を返す(requirements.md 3.1)。
     *
     * PHP の型の宣言と同じ書き方を広く受け付ける(`?int`、`int|null`、`null|int`、先頭の `\`、組み込みの型の大文字、`|` の前後の空白)。
     *
     * @param string $type 型の文字列
     *
     * @return array{TypeHandler, bool} 変換と、null を返せるかどうか
     *
     * @throws DataClassDefinitionException 型の文字列が誤っている場合、対応しない型の場合
     */
    public function valueType(string $type): array
    {
        if (array_key_exists($type, $this->valueTypes)) {
            return $this->valueTypes[$type];
        }

        [$name, $nullable] = self::parseType($type);
        $builtin = in_array(strtolower($name), self::BUILTIN_TYPES, true);
        if ($builtin) {
            $name = strtolower($name);
            if ($name === 'mixed' && $nullable) {
                throw new DataClassDefinitionException(sprintf("Invalid result type '%s': mixed cannot be nullable, because it already includes null.", $type));
            }
        }

        try {
            $handler = $this->resolver->resolve($name, $builtin, null);
        } catch (DefinitionError $e) {
            throw new DataClassDefinitionException(sprintf("Invalid result type '%s': %s", $type, $e->getMessage()), 0, $e);
        }

        return $this->valueTypes[$type] = [$handler, $nullable || $name === 'mixed'];
    }

    /**
     * 型の文字列を、型の名前と nullable かどうかに分ける。
     *
     * @param string $type 型の文字列
     *
     * @return array{string, bool} 型の名前(先頭の `\` を除いたもの)と、nullable かどうか
     *
     * @throws DataClassDefinitionException 型が1つでない場合など、書き方が誤っている場合
     */
    private static function parseType(string $type): array
    {
        $text = trim($type);
        $question = str_starts_with($text, '?');
        $parts = array_map(trim(...), explode('|', $question ? substr($text, 1) : $text));
        $names = array_values(array_filter($parts, static fn(string $part): bool => strtolower($part) !== 'null'));
        $hasNull = count($names) !== count($parts);

        if ($question && count($parts) > 1) {
            throw new DataClassDefinitionException(sprintf("Invalid result type '%s': ? cannot be combined with |.", $type));
        }

        if (count($names) !== 1) {
            throw new DataClassDefinitionException(sprintf("Invalid result type '%s': specify exactly one type besides null. Union types are not supported.", $type));
        }

        $name = str_starts_with($names[0], '\\') ? substr($names[0], 1) : $names[0];
        if (preg_match('/\A[A-Za-z_\x80-\xff][A-Za-z0-9_\x80-\xff]*(\\\\[A-Za-z_\x80-\xff][A-Za-z0-9_\x80-\xff]*)*\z/', $name) !== 1) {
            throw new DataClassDefinitionException(sprintf("Invalid result type '%s': '%s' is not a type name.", $type, $names[0]));
        }

        return [$name, $question || $hasNull];
    }

    /**
     * データクラスのマッピング計画を組み立てる。
     *
     * @param string $class データクラス
     * @param bool $json JSON の中のクラスの計画かどうか
     *
     * @return MappingPlan 計画
     *
     * @throws DataClassDefinitionException データクラスの定義が誤っている場合
     */
    private function build(string $class, bool $json): MappingPlan
    {
        $this->rootClass = $class;
        $this->json = $json;
        $this->values = [];
        $this->columns = [];
        $this->properties = [];

        try {
            $root = $this->classPlan($this->reflectClass($class, null), '', [$class]);

            return new MappingPlan($root, $this->values, $this->columns, $this->properties, $json);
        } finally {
            $this->values = [];
            $this->columns = [];
            $this->properties = [];
        }
    }

    /**
     * データクラスや埋め込んだクラスを、生成できるクラスとして調べる。
     *
     * @param string $class クラス名
     * @param ?string $embeddedIn 埋め込んだプロパティ(エラーのメッセージに使う)。データクラス自身なら null
     *
     * @return \ReflectionClass<object> クラス
     *
     * @throws DataClassDefinitionException クラスがない場合、生成できない種類の場合
     */
    private function reflectClass(string $class, ?string $embeddedIn): \ReflectionClass
    {
        $subject = $embeddedIn === null ? sprintf('the class %s', $class) : sprintf('%s: the class %s', $embeddedIn, $class);

        if (!class_exists($class) && !interface_exists($class)) {
            throw $this->definitionError(sprintf('%s does not exist.', $subject));
        }

        $reflection = new \ReflectionClass($class);
        if ($reflection->isInterface() || $reflection->isAbstract() || $reflection->isEnum() || $reflection->isInternal()) {
            throw $this->definitionError(sprintf('%s cannot be instantiated. Use a concrete class that is not an interface, an abstract class, an enum or a built-in class.', $subject));
        }

        return $reflection;
    }

    /**
     * 1つのクラスの計画を組み立てる。
     *
     * @param \ReflectionClass<object> $class クラス
     * @param string $prefix カラム名の接頭辞
     * @param non-empty-list<string> $stack データクラスから、このクラスまでの埋め込みの経路(循環の検出に使う)
     *
     * @return ClassPlan クラスの計画
     *
     * @throws DataClassDefinitionException データクラスの定義が誤っている場合
     */
    private function classPlan(\ReflectionClass $class, string $prefix, array $stack): ClassPlan
    {
        $members = [];
        foreach ($this->mappedProperties($class) as $property) {
            $member = $this->member($property, $prefix, $stack);
            if ($member !== null) {
                $members[] = $member;
            }
        }

        return new ClassPlan($class, $members);
    }

    /**
     * クラスの、static でないプロパティを集める。親クラスの private プロパティも含める(requirements.md 4.2「継承、トレイト、プロパティフック」)。
     *
     * @param \ReflectionClass<object> $class クラス
     *
     * @return list<\ReflectionProperty> プロパティ
     *
     * @throws DataClassDefinitionException 親クラスの private プロパティと、名前が重なる場合
     */
    private function mappedProperties(\ReflectionClass $class): array
    {
        $properties = [];
        $nonStatic = array_filter($class->getProperties(), static fn(\ReflectionProperty $property): bool => !$property->isStatic());
        foreach ($nonStatic as $property) {
            $properties[$property->name] = $property;
        }

        // getProperties() は、親クラスの private プロパティを含まないため、親クラスをたどって集める
        for ($parent = $class->getParentClass(); $parent !== false; $parent = $parent->getParentClass()) {
            foreach ($parent->getProperties(\ReflectionProperty::IS_PRIVATE) as $property) {
                if ($property->isStatic() || $property->class !== $parent->name) {
                    continue;
                }

                if (array_key_exists($property->name, $properties)) {
                    throw $this->definitionError(sprintf(
                        'the private property %s::$%s has the same name as %s::$%s. Rename one of them.',
                        $property->class,
                        $property->name,
                        $properties[$property->name]->class,
                        $property->name,
                    ));
                }

                $properties[$property->name] = $property;
            }
        }

        return array_values($properties);
    }

    /**
     * 1つのプロパティの項目を作る。
     *
     * @param \ReflectionProperty $property プロパティ
     * @param string $prefix カラム名の接頭辞
     * @param non-empty-list<string> $stack データクラスから、このクラスまでの埋め込みの経路
     *
     * @return ValueMember|EmbeddedMember|null 項目。マッピングの対象でなければ null
     *
     * @throws DataClassDefinitionException プロパティの定義が誤っている場合
     */
    private function member(\ReflectionProperty $property, string $prefix, array $stack): ValueMember|EmbeddedMember|null
    {
        $subject = sprintf('%s::$%s', $property->class, $property->name);
        try {
            $attributes = self::attributes($property);
        } catch (DefinitionError $e) {
            throw $this->definitionError(sprintf('%s: %s', $subject, $e->getMessage()), $e);
        }

        $names = array_map(static fn(string $name): string => '#[' . $name . ']', array_keys($attributes));

        if (array_key_exists(\ExplicitSql\Attributes\Ignore::class, $attributes)) {
            if (count($attributes) > 1) {
                throw $this->definitionError(sprintf('%s: #[Ignore] cannot be combined with other attributes (%s).', $subject, implode(', ', $names)));
            }

            return null;
        }

        // get フックだけを持つ仮想プロパティは、値を設定できないため対象外とする
        if ($property->isVirtual() && !$property->hasHook(\PropertyHookType::Set)) {
            return null;
        }

        $conversions = array_values(array_intersect_key($attributes, array_flip(self::CONVERSION_ATTRIBUTES)));
        if (count($conversions) > 1) {
            throw $this->definitionError(sprintf('%s: only one of #[Json], #[JsonListOf], #[Cast], #[Format] and #[Embedded] can be specified, but it has %s.', $subject, implode(', ', $names)));
        }

        $conversion = $conversions[0] ?? null;
        $column = $attributes[\ExplicitSql\Attributes\Column::class] ?? null;
        $columnName = $column instanceof \ExplicitSql\Attributes\Column ? $prefix . $column->name : null;
        if ($conversion instanceof \ExplicitSql\Attributes\Embedded && $column !== null) {
            throw $this->definitionError(sprintf('%s: #[Embedded] cannot be combined with #[Column]. Use the prefix of #[Embedded] instead.', $subject));
        }

        $type = $property->getType();
        if ($type === null) {
            throw $this->definitionError(sprintf('%s has no type declaration. Declare a type (use mixed to accept any value).', $subject));
        }

        if (!$type instanceof \ReflectionNamedType) {
            throw $this->definitionError(sprintf('%s has the type %s. Union and intersection types are not supported.', $subject, (string) $type));
        }

        if ($conversion instanceof \ExplicitSql\Attributes\Embedded) {
            return $this->embeddedMember($property, $type, $conversion, $prefix, $stack);
        }

        try {
            $handler = match (true) {
                $conversion instanceof \ExplicitSql\Attributes\Json => $this->jsonHandler($type, $subject),
                $conversion instanceof \ExplicitSql\Attributes\JsonListOf => $this->jsonListHandler($type, $conversion->class, $subject),
                default => $this->resolver->resolve($type->getName(), $type->isBuiltin(), $conversion),
            };
        } catch (DefinitionError $e) {
            throw $this->definitionError(sprintf('%s: %s', $subject, $e->getMessage()), $e);
        }

        $member = new ValueMember($property, $handler, $type->allowsNull(), count($this->values), $columnName, $prefix);
        $this->register($member, $subject);

        return $member;
    }

    /**
     * 値の項目を、組み立て中の計画に登録する。同じカラムに対応する項目が既にあれば、定義の誤りとする。
     *
     * @param ValueMember $member 値の項目(番号は、登録済みの項目の数)
     * @param string $subject 項目のプロパティ(`クラス::$プロパティ`。メッセージ用)
     *
     * @throws DataClassDefinitionException 同じカラムに対応する項目が既にある場合
     */
    private function register(ValueMember $member, string $subject): void
    {
        if ($member->column !== null) {
            if (array_key_exists($member->column, $this->columns)) {
                throw $this->definitionError(sprintf('%s and %s are both mapped to the column "%s".', $this->values[$this->columns[$member->column]]->describe(), $subject, $member->column));
            }

            $this->columns[$member->column] = $member->index;
        } else {
            $name = $member->property->name;
            if (array_key_exists($name, $this->properties[$member->prefix] ?? [])) {
                throw $this->definitionError(sprintf(
                    '%s and %s are both mapped to %s. Give a prefix to #[Embedded] to tell them apart.',
                    $this->values[$this->properties[$member->prefix][$name]]->describe(),
                    $subject,
                    $member->describeColumn(),
                ));
            }

            $this->properties[$member->prefix][$name] = $member->index;
        }

        $this->values[] = $member;
    }

    /**
     * `#[Json]` のプロパティの変換を選ぶ(requirements.md 4.2「JSON」)。
     *
     * データクラスの場合は、そのクラスを、JSON の中のクラスとして後で組み立てる。
     *
     * @param \ReflectionNamedType $type プロパティの型
     * @param string $subject エラーのメッセージ用の、プロパティを表す文字列
     *
     * @return TypeHandler 変換
     *
     * @throws DefinitionError 型が配列でもクラスでもない場合
     * @throws DataClassDefinitionException 型のクラスを生成できない場合
     */
    private function jsonHandler(\ReflectionNamedType $type, string $subject): TypeHandler
    {
        if (!$type->isBuiltin()) {
            return $this->jsonObjectType($type->getName(), false, $subject);
        }

        if ($type->getName() !== 'array') {
            throw new DefinitionError(sprintf('#[Json] requires an array type or a data class, but the type is %s.', $type->getName()));
        }

        // カラムの値は JSON の文字列なので解析する。JSON の中の値は、外側の JSON を解析した結果を受け取る
        return $this->json ? new \ExplicitSql\Internal\Types\DecodedJsonType() : new \ExplicitSql\Internal\Types\JsonType();
    }

    /**
     * `#[JsonListOf]` のプロパティの変換を作る(requirements.md 4.2「JSON」)。要素のクラスを、JSON の中のクラスとして後で組み立てる。
     *
     * @param \ReflectionNamedType $type プロパティの型
     * @param string $class 要素のデータクラス
     * @param string $subject エラーのメッセージ用の、プロパティを表す文字列
     *
     * @return TypeHandler 変換
     *
     * @throws DefinitionError 型が配列でない場合
     * @throws DataClassDefinitionException 要素のクラスを生成できない場合
     */
    private function jsonListHandler(\ReflectionNamedType $type, string $class, string $subject): TypeHandler
    {
        if ($type->getName() !== 'array') {
            throw new DefinitionError(sprintf('#[JsonListOf] requires an array type, but the type is %s.', $type->getName()));
        }

        return $this->jsonObjectType($class, true, $subject);
    }

    /**
     * JSON のデータクラス(とその配列)への変換を作り、そのクラスを、JSON の中のクラスとして後で組み立てる。
     *
     * @param string $class データクラス
     * @param bool $list データクラスの配列かどうか
     * @param string $subject エラーのメッセージ用の、プロパティを表す文字列
     *
     * @return JsonObjectType 変換
     *
     * @throws DataClassDefinitionException 指定したクラスを生成できない場合
     */
    private function jsonObjectType(string $class, bool $list, string $subject): JsonObjectType
    {
        $reflection = $this->reflectClass($class, $subject);
        $this->pendingJsonClasses[] = $reflection->name;

        // カラムの値は JSON の文字列なので解析する。JSON の中の値は、外側の JSON を解析した結果を受け取る
        return new JsonObjectType($this, $reflection->name, $list, !$this->json);
    }

    /**
     * `#[Embedded]` のプロパティの項目を作る。
     *
     * @param \ReflectionProperty $property プロパティ
     * @param \ReflectionNamedType $type プロパティの型
     * @param \ExplicitSql\Attributes\Embedded $embedded アトリビュート
     * @param string $prefix 外側の接頭辞
     * @param non-empty-list<string> $stack データクラスから、このクラスまでの埋め込みの経路
     *
     * @return EmbeddedMember 項目
     *
     * @throws DataClassDefinitionException 型がクラスでない場合、埋め込みが循環する場合
     */
    private function embeddedMember(\ReflectionProperty $property, \ReflectionNamedType $type, \ExplicitSql\Attributes\Embedded $embedded, string $prefix, array $stack): EmbeddedMember
    {
        $subject = sprintf('%s::$%s', $property->class, $property->name);
        if ($type->isBuiltin()) {
            throw $this->definitionError(sprintf('%s: #[Embedded] requires a class type, but the type is %s.', $subject, $type->getName()));
        }

        $class = $this->reflectClass($type->getName(), $subject);
        if (in_array($class->name, $stack, true)) {
            throw $this->definitionError(sprintf('#[Embedded] classes embed each other in a cycle: %s.', implode(' -> ', [...$stack, $class->name])));
        }

        $first = count($this->values);
        $plan = $this->classPlan($class, $prefix . $embedded->prefix, [...$stack, $class->name]);

        return new EmbeddedMember($property, $type->allowsNull(), $plan, $first < count($this->values) ? range($first, count($this->values) - 1) : []);
    }

    /**
     * プロパティの、マッピングに関わるアトリビュートを読む。
     *
     * @param \ReflectionProperty $property プロパティ
     *
     * @return array<class-string, object> アトリビュートのクラス => インスタンス
     *
     * @throws DefinitionError `#[Json]` に引数を渡している場合
     */
    private static function attributes(\ReflectionProperty $property): array
    {
        $attributes = [];
        foreach ($property->getAttributes() as $attribute) {
            if (!in_array($attribute->getName(), self::ATTRIBUTES, true)) {
                continue;
            }

            // PHP は、コンストラクタのないクラスに渡した引数を無視するため、検査しないと #[Json(PostRow::class)] が #[Json] になる
            if ($attribute->getName() === \ExplicitSql\Attributes\Json::class && $attribute->getArguments() !== []) {
                throw new DefinitionError('#[Json] takes no arguments. For a list of data classes, use #[JsonListOf(PostRow::class)].');
            }

            $attributes[$attribute->getName()] = $attribute->newInstance();
        }

        return $attributes;
    }

    /**
     * 組み立て中のデータクラスの名前を付けて、定義の誤りの例外を作る。
     *
     * @param string $detail 誤りの内容(英語)
     * @param ?\Throwable $previous 元の例外
     *
     * @return DataClassDefinitionException 例外
     */
    private function definitionError(string $detail, ?\Throwable $previous = null): DataClassDefinitionException
    {
        return new DataClassDefinitionException(sprintf('Invalid data class %s: %s', $this->rootClass, $detail), 0, $previous);
    }
}
