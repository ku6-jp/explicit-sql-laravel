<?php

declare(strict_types=1);

namespace ExplicitSql\Internal\Execution;

use ExplicitSql\Exceptions\SqlTemplateSyntaxException;

/**
 * 配列の展開の型の指定(`{{ ...$ids<bigint> }}`)と、DB のドライバを照らし合わせる(requirements.md 3.2、design.md 2.2.1)。
 *
 * 型の指定が必要なドライバの一覧を持つ。Generation(生成時)と Executor(手書きの実装の実行時)の両方から使う。
 *
 * @phpstan-import-type Analysis from \ExplicitSql\Internal\Template\Node
 * @phpstan-import-type Resolution from \ExplicitSql\Internal\Template\Node
 *
 * @internal
 */
final class SpreadTyping
{
    /** 配列の展開に型の指定が必要なドライバ(Laravel の設定の `driver`)。それ以外のドライバでは、型の指定を書けない */
    public const array TYPED_DRIVERS = ['pgsql'];

    /**
     * テンプレートと、解決したすべての部品の配列の展開が、ドライバに合っているかを確かめる。
     *
     * @param Resolution $resolution テンプレートの部品の解決の結果(④の結果)
     * @param string $driver DB のドライバ名
     *
     * @throws SqlTemplateSyntaxException 型の指定が必要なドライバで指定がない場合、不要なドライバで指定がある場合
     */
    public static function check(array $resolution, string $driver): void
    {
        $typed = in_array($driver, self::TYPED_DRIVERS, true);

        self::checkAnalysis($resolution['analysis'], $driver, $typed, null);
        foreach ($resolution['fragments'] as $id => $fragment) {
            self::checkAnalysis($fragment['analysis'], $driver, $typed, $id);
        }
    }

    /**
     * 1つのテンプレート(または部品)の配列の展開を確かめる。
     *
     * @param Analysis $analysis テンプレートの解析結果
     * @param string $driver DB のドライバ名
     * @param bool $typed ドライバが型の指定を必要とするか
     * @param ?string $fragment 部品の ID(`宣言したクラス::定数名`)。部品でなければ null
     *
     * @throws SqlTemplateSyntaxException 配列の展開がドライバに合わない場合
     */
    private static function checkAnalysis(array $analysis, string $driver, bool $typed, ?string $fragment): void
    {
        if ($typed && $analysis['spreads']['untyped'] !== []) {
            throw new SqlTemplateSyntaxException(
                sprintf('The array spread requires a type for the driver "%s" (e.g. {{ ...$ids<bigint> }}), because an empty array is replaced with a subquery that needs the type.', $driver),
                $analysis['spreads']['untyped'][0],
                $fragment,
            );
        }

        if (!$typed && $analysis['spreads']['typed'] !== []) {
            throw new SqlTemplateSyntaxException(
                sprintf('The array spread cannot have a type for the driver "%s". Only %s requires it.', $driver, implode(', ', self::TYPED_DRIVERS)),
                $analysis['spreads']['typed'][0],
                $fragment,
            );
        }
    }
}
