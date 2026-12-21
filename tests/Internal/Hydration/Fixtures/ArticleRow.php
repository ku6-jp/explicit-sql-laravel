<?php

declare(strict_types=1);

namespace ExplicitSql\Tests\Internal\Hydration\Fixtures;

use ExplicitSql\Attributes\Json;
use ExplicitSql\Attributes\JsonListOf;

/**
 * JSON のカラムをデータクラスに変換するデータクラス。
 */
final readonly class ArticleRow
{
    /** 本文の投稿(JSON のオブジェクト) */
    #[Json]
    public PostDoc $post;

    /**
     * 投稿の一覧(JSON の配列)
     *
     * @var list<PostDoc>
     */
    #[JsonListOf(PostDoc::class)]
    public array $posts;

    /** 下書き(nullable) */
    #[Json]
    public ?PostDoc $draft;
}
