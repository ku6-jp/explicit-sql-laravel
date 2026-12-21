<?php

declare(strict_types=1);

namespace ExplicitSql\Tests\Internal\Types\Fixtures;

/**
 * 受け取った値をそのまま返す変換クラス(戻り値に、その型の書き込みの規則を適用することのテストに使う)。
 *
 * @implements \ExplicitSql\Caster<int|string|float|bool|null>
 */
final class ReturningCaster implements \ExplicitSql\Caster
{
    /**
     * テストでは使わない。
     *
     * @param mixed $value DB の値
     *
     * @return never 常に例外を投げる
     */
    #[\Override]
    public function fromDatabase(mixed $value): never
    {
        throw new \LogicException('ReturningCaster is only used for toDatabase().');
    }

    /**
     * そのまま返す。
     *
     * @param int|string|float|bool|null $value PHP の値
     *
     * @return int|string|float|bool|null 受け取った値
     */
    #[\Override]
    public function toDatabase(mixed $value): int|string|float|bool|null
    {
        return $value;
    }
}
