<?php

declare(strict_types=1);

namespace ExplicitSql\Tests\Internal\Template;

use ExplicitSql\Internal\Template\TemplateParser;

/**
 * 解析結果のキャッシュ(design.md 3.2)。
 */
final class TemplateParserTest extends \PHPUnit\Framework\TestCase
{
    /**
     * 解析結果をキャッシュし、上限の件数に達したら登録した順に捨てる。ヒットしても順序は変えない。
     */
    public function testCache(): void
    {
        $parser = new TemplateParser(2);

        $first = $parser->parse('SELECT 1');
        $parser->parse('SELECT 2');
        self::assertSame($first, $parser->parse('SELECT 1'));
        self::assertSame(['SELECT 1', 'SELECT 2'], self::cachedTemplates($parser));

        $parser->parse('SELECT 3');
        self::assertSame(['SELECT 2', 'SELECT 3'], self::cachedTemplates($parser));
    }

    /**
     * 既定の上限は1000件とする。
     */
    public function testDefaultLimit(): void
    {
        $parser = new TemplateParser();
        for ($i = 0; $i <= TemplateParser::CACHE_LIMIT; $i++) {
            $parser->parse('SELECT ' . $i);
        }

        $templates = self::cachedTemplates($parser);
        self::assertCount(1000, $templates);
        self::assertSame('SELECT 1', $templates[0]);
    }

    /**
     * キャッシュしているテンプレートを、登録した順に返す(キャッシュは外から見えないため、リフレクションで読む)。
     *
     * @param TemplateParser $parser 解析器
     *
     * @return list<array-key> テンプレートの文字列
     */
    private static function cachedTemplates(TemplateParser $parser): array
    {
        /** @var array<array-key, mixed> $cache */
        $cache = new \ReflectionProperty(TemplateParser::class, 'cache')->getValue($parser);

        return array_keys($cache);
    }
}
