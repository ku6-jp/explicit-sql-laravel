<?php

declare(strict_types=1);

namespace ExplicitSql\Tests\Internal\Types\Fixtures;

/**
 * DatabaseValue を実装した型(DatabaseValueType のテストに使う)。
 */
final readonly class EmailAddress implements \ExplicitSql\DatabaseValue
{
    /**
     * メールアドレスを作る。
     *
     * @param string $address メールアドレス
     */
    public function __construct(
        public string $address,
    ) {}

    /**
     * DB の文字列から作る。
     *
     * @param mixed $value DB の値
     *
     * @return static 作ったインスタンス
     */
    #[\Override]
    public static function fromDatabase(mixed $value): static
    {
        if (!is_string($value)) {
            throw new \InvalidArgumentException('An email address must be a string.');
        }

        return new static($value);
    }

    /**
     * 文字列にする。
     *
     * @return string バインドする値
     */
    #[\Override]
    public function toDatabase(): string
    {
        return $this->address;
    }
}
