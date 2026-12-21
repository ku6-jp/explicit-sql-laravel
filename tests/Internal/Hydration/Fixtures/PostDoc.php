<?php

declare(strict_types=1);

namespace ExplicitSql\Tests\Internal\Hydration\Fixtures;

use ExplicitSql\Attributes\Json;
use ExplicitSql\Attributes\JsonListOf;

/**
 * JSON の中のデータクラス(投稿。返信として自分自身の配列を持つ)。
 */
final class PostDoc
{
    /** ID */
    public int $id;

    /** 表題 */
    public string $title;

    /** 評価(JSON の数値のまま書き込む) */
    public float $score;

    /** 状態 */
    public \ExplicitSql\Tests\Internal\Types\Fixtures\IntStatus $status;

    /** 作成日時 */
    public ?\DateTimeImmutable $createdAt;

    /**
     * 入れ子の JSON(解析済みの配列)
     *
     * @var array<array-key, mixed>
     */
    #[Json]
    public array $meta;

    /**
     * 返信(自分自身の配列)
     *
     * @var list<PostDoc>
     */
    #[JsonListOf(PostDoc::class)]
    public array $replies;

    /** 住所(接頭辞つきの埋め込み) */
    #[\ExplicitSql\Attributes\Embedded(prefix: 'addr_')]
    public ?Address $address;

    /** get フックだけを持つ仮想プロパティ(対象外) */
    public string $label {
        get => $this->title . '#' . $this->id;
    }
}
