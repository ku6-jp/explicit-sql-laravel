<?php

declare(strict_types=1);

namespace ExplicitSql\Tests\Internal\Hydration\Fixtures;

/**
 * 親クラス(private プロパティとトレイトのプロパティを持つ)。
 */
abstract class ParentRow
{
    use CreatedTrait;

    /** 親クラスの private プロパティ */
    private string $note;

    /**
     * 親クラスの private プロパティを読む。
     *
     * @return string 値
     */
    public function note(): string
    {
        return $this->note;
    }
}
