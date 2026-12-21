<?php

declare(strict_types=1);

namespace ExplicitSql\Tests\Internal\Generation\Fixtures;

/**
 * 型の照合で、プロパティの参照を確かめるための引数のクラス。
 */
final class Filter
{
    /** 名前(nullable) */
    public ?string $name = null;

    /** ID */
    public int $id = 0;

    /** 日時(nullable) */
    public ?\DateTimeImmutable $since = null;

    /** 埋め込み(全体はバインドできない) */
    #[\ExplicitSql\Attributes\Embedded]
    public ?Filter $embedded = null;

    /** JSON に変換して渡す配列(変換のアトリビュートでバインドする) */
    #[\ExplicitSql\Attributes\Json]
    public array $tags = [];

    /** 型の宣言のないプロパティ */
    public $untyped;

    /** private のプロパティ */
    private int $hidden = 0;

    /**
     * private のプロパティを返す(未使用の警告を避ける)。
     *
     * @return int 値
     */
    public function hidden(): int
    {
        return $this->hidden;
    }
}
