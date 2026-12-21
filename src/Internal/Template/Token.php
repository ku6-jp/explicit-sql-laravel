<?php

declare(strict_types=1);

namespace ExplicitSql\Internal\Template;

/**
 * テンプレートのトークン。
 *
 * トークンは解析の途中でだけ使い、生成するコードには埋め込まない(埋め込むのは構文木)。
 * そのためオブジェクトで表す(design.md 2.2)。
 *
 * @internal
 */
final readonly class Token
{
    /**
     * トークンを作る。
     *
     * @param TokenType $type トークンの種類
     * @param string $value トークンの値。種類ごとの意味は TokenType を参照
     * @param int $line テンプレートの中の行番号(1から数える)
     */
    public function __construct(
        public TokenType $type,
        public string $value,
        public int $line,
    ) {}
}
