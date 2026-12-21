<?php

declare(strict_types=1);

namespace ExplicitSql\Internal\Template;

/**
 * テンプレートの文字列から、解析結果を作る(design.md 2.1 の①〜③)。
 *
 * 解析結果は、テンプレートの文字列をキーにしてキャッシュする(design.md 3章)。上限の件数に達したら、登録した順に捨てる。
 *
 * @phpstan-import-type Analysis from Node
 *
 * @internal
 */
final class TemplateParser
{
    /** キャッシュの上限の件数(design.md 3.2) */
    public const int CACHE_LIMIT = 1000;

    /** 字句解析(①) */
    private readonly Lexer $lexer;

    /** 構文解析(②) */
    private readonly Parser $parser;

    /** 解析時の集計(③) */
    private readonly Analyzer $analyzer;

    /**
     * 解析結果のキャッシュ(テンプレートの文字列 => 解析結果)。登録した順に並ぶ。
     *
     * @var array<string, Analysis>
     */
    private array $cache = [];

    /**
     * 解析の各段階の処理を用意する。
     *
     * @param int $cacheLimit キャッシュの上限の件数(テストで小さくするため)
     */
    public function __construct(
        private readonly int $cacheLimit = self::CACHE_LIMIT,
    ) {
        $this->lexer = new Lexer();
        $this->parser = new Parser();
        $this->analyzer = new Analyzer();
    }

    /**
     * テンプレートを解析する。同じ文字列を解析したことがあれば、キャッシュした結果を返す。
     *
     * @param string $template テンプレートの文字列
     *
     * @return Analysis 解析結果
     *
     * @throws \ExplicitSql\Exceptions\SqlTemplateSyntaxException テンプレートの構文が誤っている場合
     */
    public function parse(string $template): array
    {
        if (array_key_exists($template, $this->cache)) {
            return $this->cache[$template];
        }

        $analysis = $this->analyzer->analyze($this->parser->parse($this->lexer->tokenize($template)));

        $oldest = array_key_first($this->cache);
        if ($oldest !== null && count($this->cache) >= $this->cacheLimit) {
            unset($this->cache[$oldest]);
        }

        $this->cache[$template] = $analysis;

        return $analysis;
    }
}
