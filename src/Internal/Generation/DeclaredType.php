<?php

declare(strict_types=1);

namespace ExplicitSql\Internal\Generation;

/**
 * 宣言した型の、型の照合(T2)のための表現(design.md 5.3)。型の名前の集合と、null を許すかを持つ。
 *
 * - 組み込みの型の名前は小文字、クラスの名前は先頭の `\` を除いた完全修飾名とする。`self` / `parent` は、宣言したクラスの名前に置き換える。
 * - インターセクション型(`A&B`)は、`A&B` という1つの名前とする(どの使い方にも合わない型として扱う)。
 * - `mixed` は、名前を `mixed` とし、null を許すものとする。
 *
 * @internal
 */
final readonly class DeclaredType
{
    /**
     * 型を作る。
     *
     * @param list<string> $names 型の名前(null を除く)
     * @param bool $nullable null を許すか
     */
    public function __construct(
        public array $names,
        public bool $nullable,
    ) {}

    /**
     * リフレクションの型から作る。
     *
     * @param ?\ReflectionType $type リフレクションの型
     * @param \ReflectionClass<object> $declaringClass 型を宣言したクラス(`self` / `parent` の解決に使う)
     *
     * @return ?self 型。宣言がなければ null
     */
    public static function fromReflection(?\ReflectionType $type, \ReflectionClass $declaringClass): ?self
    {
        if ($type === null) {
            return null;
        }

        $members = $type instanceof \ReflectionUnionType ? $type->getTypes() : [$type];
        $names = [];
        foreach ($members as $member) {
            if ($member instanceof \ReflectionNamedType) {
                $name = self::resolveName($member->getName(), $declaringClass);
                if ($name !== 'null') {
                    $names[] = $name;
                }

                continue;
            }

            if ($member instanceof \ReflectionIntersectionType) {
                $names[] = implode('&', array_map(static fn(\ReflectionType $part): string => (string) $part, $member->getTypes()));
            }
        }

        return new self(array_values(array_unique($names)), $type->allowsNull());
    }

    /**
     * null を除いた型を返す。
     *
     * @return self null を除いた型
     */
    public function withoutNull(): self
    {
        return new self($this->names, false);
    }

    /**
     * 型の名前がすべて、指定した名前のいずれかであるかを返す(null は見ない)。
     *
     * @param list<string> $allowed 許す型の名前
     *
     * @return bool すべての名前が許す型であり、名前が1つ以上あれば true
     */
    public function isOnly(array $allowed): bool
    {
        return $this->names !== [] && array_diff($this->names, $allowed) === [];
    }

    /**
     * メッセージ用に、PHP の型の宣言の書き方で表す。
     *
     * @return string 型(`?int`、`int|string|null` など)
     */
    public function describe(): string
    {
        if ($this->names === ['mixed']) {
            return 'mixed';
        }

        if (!$this->nullable) {
            return implode('|', $this->names);
        }

        return count($this->names) === 1 ? '?' . $this->names[0] : implode('|', [...$this->names, 'null']);
    }

    /**
     * `parent` が指すクラスの名前を返す。
     *
     * @param \ReflectionClass<object> $declaringClass `parent` を書いたクラス
     *
     * @return string 親クラスの名前。親クラスがなければ(PHP がコンパイル時に誤りとするため、通常は起きない)、そのクラスの名前
     */
    public static function parentName(\ReflectionClass $declaringClass): string
    {
        $parent = $declaringClass->getParentClass();

        return $parent === false ? $declaringClass->getName() : $parent->getName();
    }

    /**
     * 型の名前の `self` / `parent` を、宣言したクラスの名前に置き換える。組み込みの型は小文字にする。
     *
     * @param string $name 型の名前
     * @param \ReflectionClass<object> $declaringClass 型を宣言したクラス
     *
     * @return string 置き換えた名前
     */
    private static function resolveName(string $name, \ReflectionClass $declaringClass): string
    {
        $lower = strtolower($name);

        return match ($lower) {
            'self' => $declaringClass->getName(),
            'parent' => self::parentName($declaringClass),
            'int', 'float', 'string', 'bool', 'true', 'false', 'null', 'array', 'iterable', 'callable', 'object', 'mixed', 'void', 'never', 'static' => $lower,
            default => $name,
        };
    }
}
