<?php

declare(strict_types=1);

namespace ExplicitSql\Internal\Hydration;

use ExplicitSql\Internal\Types\TypeHandler;

/**
 * 読み込みの変換先の型とアトリビュートから、変換(TypeHandler)を選ぶ(requirements.md 4.2、design.md 4.3)。
 *
 * データクラスのプロパティと、fetchValue / fetchColumn の型の文字列で共有する。
 * 状態を持たない変換は、1つのインスタンスを使い回す。
 *
 * @internal
 */
final class TypeResolver
{
    /** 組み込みの型のうち、変換に対応するもの(小文字) */
    private const array BUILTIN_TYPES = ['int', 'float', 'string', 'bool', 'mixed', 'array'];

    /**
     * 状態を持たない変換(種類 => 変換)
     *
     * @var array<string, TypeHandler>
     */
    private array $handlers = [];

    /**
     * 変換の対象の型を、変換に選ぶ。
     *
     * @param string $type 型の名前(組み込みの型は小文字。クラスは宣言されたとおりの名前)
     * @param bool $builtin 組み込みの型かどうか
     * @param ?object $attribute 変換に関わるアトリビュート(`#[Cast]` / `#[Format]`。`#[Json]` は PlanBuilder が扱う)。なければ null
     *
     * @return TypeHandler 変換
     *
     * @throws DefinitionError 対応しない型や、型に合わないアトリビュートの場合
     */
    public function resolve(string $type, bool $builtin, ?object $attribute): TypeHandler
    {
        if ($attribute instanceof \ExplicitSql\Attributes\Cast) {
            $error = \ExplicitSql\Internal\Types\CastType::classError($attribute->class);
            if ($error !== null) {
                throw new DefinitionError(sprintf('the class \%s given to #[Cast] %s.', $attribute->class, $error));
            }

            $class = $attribute->class;

            return $this->shared('cast:' . $class, static fn(): TypeHandler => new \ExplicitSql\Internal\Types\CastType(new \ReflectionClass($class)->newInstance()));
        }

        if ($builtin) {
            return $this->resolveBuiltin($type, $attribute);
        }

        return $this->resolveClass($type, $attribute instanceof \ExplicitSql\Attributes\Format ? $attribute->format : null);
    }

    /**
     * 組み込みの型を、変換に選ぶ。
     *
     * @param string $type 型の名前(小文字)
     * @param ?object $attribute 変換に関わるアトリビュート(`#[Format]` だけがありうる)
     *
     * @return TypeHandler 変換
     *
     * @throws DefinitionError 対応しない型の場合、`#[Format]` を指定した場合
     */
    private function resolveBuiltin(string $type, ?object $attribute): TypeHandler
    {
        if ($attribute !== null) {
            throw new DefinitionError(sprintf('#[Format] requires a date-time type, but the type is %s.', $type));
        }

        if ($type === 'array') {
            throw new DefinitionError('array requires #[Json]. Values from the database are not arrays.');
        }

        if (!in_array($type, self::BUILTIN_TYPES, true)) {
            throw new DefinitionError(sprintf('the type %s is not supported.', $type));
        }

        return $this->shared($type, static fn(): TypeHandler => match ($type) {
            'int' => new \ExplicitSql\Internal\Types\IntType(),
            'float' => new \ExplicitSql\Internal\Types\FloatType(),
            'string' => new \ExplicitSql\Internal\Types\StringType(),
            'bool' => new \ExplicitSql\Internal\Types\BoolType(),
            default => new \ExplicitSql\Internal\Types\MixedType(),
        });
    }

    /**
     * クラスの型を、変換に選ぶ。
     *
     * @param string $class クラス名
     * @param ?string $format `#[Format]` の書式。なければ null
     *
     * @return TypeHandler 変換
     *
     * @throws DefinitionError 対応しないクラスの場合、日時でないクラスに `#[Format]` を指定した場合
     */
    private function resolveClass(string $class, ?string $format): TypeHandler
    {
        if (!class_exists($class) && !interface_exists($class)) {
            throw new DefinitionError(sprintf('the type %s does not exist.', $class));
        }

        // クラス名の大文字と小文字は区別されないため、宣言された名前にそろえてから比べる
        $class = new \ReflectionClass($class)->name;

        $handler = match (true) {
            in_array($class, \ExplicitSql\Internal\Types\DateTimeType::CLASSES, true) => new \ExplicitSql\Internal\Types\DateTimeType($class, $format),
            $class === \Brick\DateTime\LocalDate::class => new \ExplicitSql\Internal\Types\LocalDateType($format),
            $class === \Brick\DateTime\LocalTime::class => new \ExplicitSql\Internal\Types\LocalTimeType($format),
            $class === \Brick\DateTime\LocalDateTime::class => new \ExplicitSql\Internal\Types\LocalDateTimeType($format),
            $class === \Brick\DateTime\YearMonth::class => new \ExplicitSql\Internal\Types\YearMonthType($format),
            default => null,
        };
        if ($handler !== null) {
            return $handler;
        }

        if ($format !== null) {
            throw new DefinitionError(sprintf('#[Format] requires a date-time type, but the type is %s.', $class));
        }

        // 利用者が定義した変換を、ほかの規則より優先する
        if (is_subclass_of($class, \ExplicitSql\DatabaseValue::class) && !interface_exists($class)) {
            return new \ExplicitSql\Internal\Types\DatabaseValueType($class);
        }

        if (is_subclass_of($class, \BackedEnum::class)) {
            return new \ExplicitSql\Internal\Types\BackedEnumType($class);
        }

        if (is_subclass_of($class, \UnitEnum::class)) {
            throw new DefinitionError(sprintf('%s is an enum without values. Only backed enums are supported.', $class));
        }

        if ($class === \BcMath\Number::class) {
            return $this->shared('decimal', static fn(): TypeHandler => new \ExplicitSql\Internal\Types\DecimalType());
        }

        throw new DefinitionError(sprintf('the type %s is not supported. Implement %s in the class, or use #[Cast] to convert it.', $class, \ExplicitSql\DatabaseValue::class));
    }

    /**
     * 状態を持たない変換を、1つのインスタンスで使い回す。
     *
     * @param string $key 変換の種類
     * @param \Closure(): TypeHandler $create 変換を作る処理
     *
     * @return TypeHandler 変換
     */
    private function shared(string $key, \Closure $create): TypeHandler
    {
        return $this->handlers[$key] ??= $create();
    }
}
