<?php

declare(strict_types=1);

namespace ExplicitSql\Tests\Internal\Execution;

use ExplicitSql\Exceptions\SqlTemplateSyntaxException;
use ExplicitSql\Internal\Execution\SpreadTyping;
use ExplicitSql\Internal\Template\FragmentResolver;
use ExplicitSql\Internal\Template\TemplateParser;

/**
 * 配列の展開の型の指定と、ドライバの照合(requirements.md 3.2、design.md 2.2.1)。
 *
 * @phpstan-import-type Resolution from \ExplicitSql\Internal\Template\Node
 */
final class SpreadTypingTest extends \PHPUnit\Framework\TestCase
{
    /**
     * 型の指定が必要なドライバでは指定があり、不要なドライバでは指定がなければ、誤りとしない。
     *
     * @param string $template テンプレート
     * @param string $driver ドライバ名
     */
    #[\PHPUnit\Framework\Attributes\DoesNotPerformAssertions]
    #[\PHPUnit\Framework\Attributes\TestWith(['SELECT 1 WHERE id IN ({{ ...$ids<int> }})', 'pgsql'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['SELECT 1 WHERE id IN ({{ ...$ids }})', 'mysql'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['SELECT 1 WHERE id IN ({{ ...$ids }})', 'sqlite'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['SELECT 1', 'pgsql'])]
    public function testValid(string $template, string $driver): void
    {
        SpreadTyping::check(self::resolve($template, null), $driver);
    }

    /**
     * 部品の中の配列の展開も照らし合わせ、誤りには部品の名前と、部品の中の行番号を付ける。
     */
    public function testFragment(): void
    {
        $this->expectException(SqlTemplateSyntaxException::class);
        $this->expectExceptionMessageIsOrContains(sprintf(
            'Template syntax error in fragment %s::IN_IDS on line 2: The array spread requires a type for the driver "pgsql"',
            Fixtures\SpreadDao::class,
        ));

        SpreadTyping::check(self::resolve("SELECT 1\nWHERE {% include IN_IDS(ids: \$ids) %}", Fixtures\SpreadDao::class), 'pgsql');
    }

    /**
     * テンプレートの部品を解決する。
     *
     * @param string $template テンプレート
     * @param ?class-string $class 部品を探すクラス
     *
     * @return Resolution 部品の解決の結果
     */
    private static function resolve(string $template, ?string $class): array
    {
        $parser = new TemplateParser();

        return new FragmentResolver($parser)->resolve($parser->parse($template), $class);
    }
}
