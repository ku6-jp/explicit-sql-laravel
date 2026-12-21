<?php

declare(strict_types=1);

namespace ExplicitSql\Internal\Types;

/**
 * `DatabaseValue` を実装した型の変換(requirements.md 4.2「ユーザー定義型」)。変換は型自身のメソッドに任せる。
 *
 * @template T of \ExplicitSql\DatabaseValue
 *
 * @internal
 */
final readonly class DatabaseValueType implements TypeHandler
{
    /**
     * 型を指定して作る。
     *
     * @param class-string<T> $class 変換先の型
     */
    public function __construct(
        private string $class,
    ) {}

    /**
     * {@inheritDoc}
     *
     * @return T 変換した値
     */
    #[\Override]
    public function fromDatabase(mixed $value, Context $context): \ExplicitSql\DatabaseValue
    {
        // $this->class は DatabaseValue を実装したクラスである(呼び出し側が型から選ぶときに確かめる)。インターフェースそのものは渡されない
        // @mago-expect analysis:possibly-static-access-on-interface
        return $this->class::fromDatabase($value);
    }

    /**
     * {@inheritDoc}
     *
     * @return int|string|bool|null バインドする値。null は、toDatabase() が null を返した場合
     */
    #[\Override]
    public function toDatabase(mixed $value, Context $context): int|string|bool|null
    {
        if (!$value instanceof $this->class) {
            throw new \ExplicitSql\Exceptions\InternalErrorException(sprintf('DatabaseValueType for %s cannot bind %s.', $this->class, get_debug_type($value)));
        }

        return ScalarResult::toDatabase($value->toDatabase(), $value::class . '::toDatabase()');
    }
}
