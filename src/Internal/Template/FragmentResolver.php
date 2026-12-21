<?php

declare(strict_types=1);

namespace ExplicitSql\Internal\Template;

use ExplicitSql\Exceptions\SqlTemplateSyntaxException;

/**
 * 部品の解決(design.md 2.1 の④)。
 *
 * テンプレートが include する部品を、結び付けたクラスの定数から探し、部品の解析結果と対応付ける。
 * 部品の中の include も、同じクラスから探す。引数の過不足や循環など、テンプレートと部品の組み合わせで決まる誤りを、
 * 実行時の分岐によらずテンプレート全体を対象に検査する(design.md 2.2.2)。
 *
 * @phpstan-import-type Analysis from Node
 * @phpstan-import-type Resolution from Node
 * @phpstan-import-type ResolvedFragment from Node
 * @phpstan-import-type IncludeUse from Node
 *
 * @internal
 */
final class FragmentResolver
{
    /** 識別子の引数に使える文字列(requirements.md 3.2) */
    private const string IDENTIFIER_PATTERN = '/^[A-Za-z_][A-Za-z0-9_]*$/';

    /** 部品を探すクラス(resolve() の呼び出しごとに設定する。結び付けていなければ null) */
    private ?\ReflectionClass $class = null;

    /**
     * 解決した部品(部品の ID => 部品)。
     *
     * @var array<string, ResolvedFragment>
     */
    private array $fragments = [];

    /**
     * 部品のテンプレートを解析する処理を受け取る。
     *
     * @param TemplateParser $parser 部品のテンプレートの解析(①〜③)
     */
    public function __construct(
        private readonly TemplateParser $parser,
    ) {}

    /**
     * テンプレートの部品を解決する。
     *
     * @param Analysis $analysis テンプレートの解析結果(③の結果)
     * @param ?class-string $class 部品を探すクラス(結び付けたオブジェクトのクラス)。結び付けていなければ null
     *
     * @return Resolution テンプレートの解析結果と、部品の対応
     *
     * @throws SqlTemplateSyntaxException 部品がない、引数が合わない、循環しているなど、部品を解決できない場合
     *                                     cast() のクラスが変換クラスとして使えない場合
     */
    public function resolve(array $analysis, ?string $class): array
    {
        foreach ($analysis['identifiers'] as $name => $line) {
            throw new SqlTemplateSyntaxException(sprintf('identifier($%s) can only be used in a fragment (a constant with #[Fragment]).', $name), $line);
        }

        self::checkCasts($analysis, null);

        $this->class = $class === null ? null : new \ReflectionClass($class);
        $this->fragments = [];

        try {
            $includes = $this->resolveIncludes($analysis, [], null);

            return ['analysis' => $analysis, 'includes' => $includes, 'fragments' => $this->fragments];
        } finally {
            $this->class = null;
            $this->fragments = [];
        }
    }

    /**
     * テンプレート(または部品)が include する部品を解決し、部品名と部品の ID を対応付ける。
     *
     * @param Analysis $analysis include する側の解析結果
     * @param list<string> $stack 解決している途中の部品の ID(外側から順。循環の検出に使う)
     * @param ?string $within include する側の部品の ID(エラーのメッセージに使う)。テンプレート自身なら null
     *
     * @return array<string, string> 部品名 => 部品の ID
     *
     * @throws SqlTemplateSyntaxException 部品を解決できない場合
     */
    private function resolveIncludes(array $analysis, array $stack, ?string $within): array
    {
        $includes = [];

        foreach ($analysis['includes'] as $name => $uses) {
            $line = $uses[0]['line'];
            [$id, $template] = $this->findFragment($name, $line, $within);

            if (in_array($id, $stack, true)) {
                throw new SqlTemplateSyntaxException(
                    sprintf('Fragments include each other in a cycle: %s.', implode(' -> ', [...$stack, $id])),
                    $line,
                    $within,
                );
            }

            if (!array_key_exists($id, $this->fragments)) {
                try {
                    $fragmentAnalysis = $this->parser->parse($template);
                } catch (SqlTemplateSyntaxException $e) {
                    throw $e->withFragment($id);
                }

                self::checkCasts($fragmentAnalysis, $id);

                // 入れ子の部品を解決する前に登録し、同じ部品を何度も解析しないようにする(循環は $stack で検出する)
                $this->fragments[$id] = ['analysis' => $fragmentAnalysis, 'includes' => []];
                $this->fragments[$id]['includes'] = $this->resolveIncludes($fragmentAnalysis, [...$stack, $id], $id);
            }

            foreach ($uses as $use) {
                $this->checkArguments($id, $this->fragments[$id]['analysis'], $use, $within);
            }

            $includes[$name] = $id;
        }

        return $includes;
    }

    /**
     * 結び付けたクラスから、部品の定数を探す。
     *
     * @param string $name 部品名(定数名)
     * @param int $line include を書いた行番号
     * @param ?string $within include する側の部品の ID。テンプレート自身なら null
     *
     * @return array{string, string} 部品の ID(`宣言したクラス::定数名`)と、部品のテンプレート
     *
     * @throws SqlTemplateSyntaxException クラスを結び付けていない場合、部品として使える定数がない場合
     */
    private function findFragment(string $name, int $line, ?string $within): array
    {
        if ($this->class === null) {
            throw new SqlTemplateSyntaxException(
                sprintf('{%% include %s %%} cannot be resolved because no class is bound to look up fragments. Use include in a DAO.', $name),
                $line,
                $within,
            );
        }

        $className = $this->class->getName();
        $constant = $this->class->getReflectionConstant($name);
        if ($constant === false) {
            throw new SqlTemplateSyntaxException(sprintf('Fragment %s is not defined in %s.', $name, $className), $line, $within);
        }

        $id = $constant->getDeclaringClass()->getName() . '::' . $name;

        if ($constant->getAttributes(\ExplicitSql\Attributes\Fragment::class) === []) {
            throw new SqlTemplateSyntaxException(sprintf('Constant %s is not a fragment. Add #[Fragment] to use it in {%% include %%}.', $id), $line, $within);
        }

        if ($constant->isPrivate()) {
            throw new SqlTemplateSyntaxException(sprintf('Fragment %s must be protected or public, not private.', $id), $line, $within);
        }

        /** @var mixed $template 定数の値(文字列であることは、この後で検査する) */
        $template = $constant->getValue();
        if (!is_string($template)) {
            throw new SqlTemplateSyntaxException(sprintf('Fragment %s must be a string, %s given.', $id, get_debug_type($template)), $line, $within);
        }

        return [$id, $template];
    }

    /**
     * include の引数を、部品の中での使い方と照合する(requirements.md 3.2)。
     *
     * @param string $id 部品の ID
     * @param Analysis $fragment 部品の解析結果
     * @param IncludeUse $use include を書いた1回分の行と引数
     * @param ?string $within include する側の部品の ID。テンプレート自身なら null
     *
     * @throws SqlTemplateSyntaxException 引数の過不足がある場合、引数の種類が部品の中での使い方と合わない場合
     */
    private function checkArguments(string $id, array $fragment, array $use, ?string $within): void
    {
        foreach ($fragment['variables'] as $variable => $_) {
            if (array_key_exists($variable, $use['arguments'])) {
                continue;
            }

            throw new SqlTemplateSyntaxException(sprintf('Fragment %s requires the argument "%s", but it is not passed.', $id, $variable), $use['line'], $within);
        }

        foreach ($use['arguments'] as $argumentName => $argument) {
            if (!array_key_exists($argumentName, $fragment['variables'])) {
                throw new SqlTemplateSyntaxException(sprintf('Fragment %s does not use the argument "%s".', $id, $argumentName), $use['line'], $within);
            }

            if (array_key_exists($argumentName, $fragment['identifiers'])) {
                // 識別子の引数: 文字列リテラルで、識別子として使える文字だけ
                if ($argument['kind'] !== Node::ARGUMENT_LITERAL) {
                    throw new SqlTemplateSyntaxException(
                        sprintf('The argument "%s" of fragment %s is used in identifier(), so it must be a string literal, not a variable.', $argumentName, $id),
                        $use['line'],
                        $within,
                    );
                }

                if (preg_match(self::IDENTIFIER_PATTERN, $argument['literal']) !== 1) {
                    throw new SqlTemplateSyntaxException(
                        sprintf('The argument "%s" of fragment %s must be an identifier matching [A-Za-z_][A-Za-z0-9_]*, \'%s\' given.', $argumentName, $id, $argument['literal']),
                        $use['line'],
                        $within,
                    );
                }

                continue;
            }

            // 値の引数: 変数だけ
            if ($argument['kind'] === Node::ARGUMENT_LITERAL) {
                throw new SqlTemplateSyntaxException(
                    sprintf('The argument "%s" of fragment %s is used as a value, so it must be a variable, not a string literal.', $argumentName, $id),
                    $use['line'],
                    $within,
                );
            }
        }
    }

    /**
     * cast() に指定したクラスが存在し、Caster を実装し、引数なしで生成できることを確かめる(requirements.md 4.2、design.md 4.4)。
     *
     * @param Analysis $analysis テンプレート(または部品)の解析結果
     * @param ?string $within 部品の ID。テンプレート自身なら null
     *
     * @throws SqlTemplateSyntaxException クラスがない、Caster を実装していない、または引数なしで生成できない場合
     */
    private static function checkCasts(array $analysis, ?string $within): void
    {
        foreach ($analysis['casts'] as $class => $line) {
            $error = \ExplicitSql\Internal\Types\CastType::classError($class);
            if ($error !== null) {
                throw new SqlTemplateSyntaxException(sprintf('The class \%s given to cast() %s.', $class, $error), $line, $within);
            }
        }
    }
}
