<?php

declare(strict_types=1);

namespace ExplicitSql\Tests\Internal\Hydration\Fixtures;

use ExplicitSql\Attributes\Cast;
use ExplicitSql\Attributes\Column;
use ExplicitSql\Attributes\Format;
use ExplicitSql\Attributes\Ignore;
use ExplicitSql\Attributes\Json;

/**
 * いろいろな型のプロパティを持つデータクラス。
 */
final class UserRow
{
    /** static プロパティは対象外 */
    public static int $count = 0;

    /** ID */
    public readonly int $id;

    /** 名前 */
    public readonly string $name;

    /** 作成日時 */
    public readonly ?\DateTimeImmutable $createdAt;

    /** カラム名を明示したプロパティ */
    #[Column('UserCode')]
    public readonly string $code;

    /**
     * JSON の配列
     *
     * @var array<array-key, mixed>
     */
    #[Json]
    public readonly array $tags;

    /** 変換クラスで変換する値 */
    #[Cast(\ExplicitSql\Tests\Internal\Types\Fixtures\UpperCaster::class)]
    public readonly string $upper;

    /** 書式を指定した日付 */
    #[Format('Ymd')]
    public readonly \DateTimeImmutable $day;

    /**
     * 除外したプロパティ
     *
     * @var list<string>
     */
    #[Ignore]
    public array $memo = [];

    /** get フックだけを持つ仮想プロパティは対象外 */
    public string $label {
        get => $this->name . '#' . $this->id;
    }
}
