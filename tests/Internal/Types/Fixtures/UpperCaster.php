<?php

declare(strict_types=1);

namespace ExplicitSql\Tests\Internal\Types\Fixtures;

/**
 * 読み込みで大文字に、書き込みで小文字にする変換クラス(CastType のテストに使う)。
 *
 * @implements \ExplicitSql\Caster<string>
 */
final class UpperCaster implements \ExplicitSql\Caster
{
    /**
     * 大文字にする。
     *
     * @param mixed $value DB の値
     *
     * @return string 大文字にした文字列
     */
    #[\Override]
    public function fromDatabase(mixed $value): string
    {
        return strtoupper((string) $value);
    }

    /**
     * 小文字にする。
     *
     * @param string $value PHP の値
     *
     * @return string バインドする値
     */
    #[\Override]
    public function toDatabase(mixed $value): string
    {
        return strtolower($value);
    }
}
