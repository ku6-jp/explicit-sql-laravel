<?php

declare(strict_types=1);

namespace ExplicitSql\Internal\Generation;

/**
 * 走査と生成の結果(DAO ごとの、生成したクラスのファイルか誤り)。サービスプロバイダが、これを使ってコンテナに紐付ける(design.md 5.4、5.7)。
 *
 * @internal
 */
final readonly class DaoEntries
{
    /**
     * 作る。
     *
     * @param bool $cached 走査結果のファイル(本番環境の目印)を読んだか
     * @param array<class-string, string> $files DAO => 生成したクラスのファイルの絶対パス
     * @param array<class-string, string> $definitionErrors DAO => 定義の誤り(DaoDefinitionException のメッセージ)
     * @param array<class-string, string> $generationErrors DAO => 生成物を用意できない理由(DaoGenerationException のメッセージ)
     */
    public function __construct(
        public bool $cached,
        public array $files,
        public array $definitionErrors,
        public array $generationErrors,
    ) {}
}
