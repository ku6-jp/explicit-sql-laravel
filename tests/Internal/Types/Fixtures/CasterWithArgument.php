<?php

declare(strict_types=1);

namespace ExplicitSql\Tests\Internal\Types\Fixtures;

/**
 * コンストラクタに引数が必要な変換クラス(cast() のクラスの検査のテストに使う)。
 *
 * @implements \ExplicitSql\Caster<string>
 */
final readonly class CasterWithArgument implements \ExplicitSql\Caster
{
    /**
     * 引数を受け取って作る。
     *
     * @param string $prefix 付ける文字列
     */
    public function __construct(
        private string $prefix,
    ) {}

    /**
     * 文字列を付ける。
     *
     * @param mixed $value DB の値
     *
     * @return string 文字列を付けた値
     */
    #[\Override]
    public function fromDatabase(mixed $value): string
    {
        return $this->prefix . (string) $value;
    }

    /**
     * そのまま返す。
     *
     * @param string $value PHP の値
     *
     * @return string 受け取った値
     */
    #[\Override]
    public function toDatabase(mixed $value): string
    {
        return $value;
    }
}
