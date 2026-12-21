<?php

declare(strict_types=1);

namespace ExplicitSql;

/**
 * テンプレートを変換した結果。`SqlExecutor::render()` が返す(requirements.md 3.2「変換結果の確認」)。
 *
 * ```php
 * $rendered = $this->sql->render($template, $params);
 * $rendered->sql;       // 'SELECT ... WHERE id = ?'
 * $rendered->bindings;  // [1]
 * ```
 */
final readonly class RenderedSql
{
    /**
     * 変換した結果を作る。
     *
     * @param string $sql プレースホルダ(`?`)を含む SQL
     * @param list<int|string|bool|null> $bindings バインド値(`?` の順)。型の変換(日時の書式など)を済ませた、実際に DB に渡す値
     */
    public function __construct(
        public string $sql,
        public array $bindings,
    ) {}
}
