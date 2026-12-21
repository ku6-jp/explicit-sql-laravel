<?php

declare(strict_types=1);

namespace ExplicitSql\Internal\Template;

use ExplicitSql\Exceptions\SqlTemplateSyntaxException;

/**
 * テンプレートの解析時の集計(design.md 2.1 の③)。
 *
 * 構文木を一度たどり、参照する変数、identifier() で使う変数、include する部品とその引数、配列の展開の型の有無を集める。
 * 実行されない分岐の中も含めて、テンプレート全体を対象とする(requirements.md 3.2)。
 *
 * @phpstan-import-type AnyNode from Node
 * @phpstan-import-type Analysis from Node
 * @phpstan-import-type Condition from Node
 * @phpstan-import-type Value from Node
 * @phpstan-import-type IncludeUse from Node
 *
 * @internal
 */
final class Analyzer
{
    /**
     * 参照する変数名と、最初に参照した行(analyze() の呼び出しごとに作り直す)。
     *
     * @var array<string, int>
     */
    private array $variables = [];

    /**
     * identifier() で使う変数名と、最初に使った行。
     *
     * @var array<string, int>
     */
    private array $identifiers = [];

    /**
     * identifier() 以外の使い方をした変数名と、最初に使った行(identifier() との併用の検査に使う)。
     *
     * @var array<string, int>
     */
    private array $valueUses = [];

    /**
     * include する部品名と、埋め込んだ回ごとの行と引数。
     *
     * @var array<string, list<IncludeUse>>
     */
    private array $includes = [];

    /**
     * 型を指定した配列の展開の行(出現順)。
     *
     * @var list<int>
     */
    private array $typedSpreads = [];

    /**
     * 型を指定していない配列の展開の行(出現順)。
     *
     * @var list<int>
     */
    private array $untypedSpreads = [];

    /**
     * cast() のクラス名(先頭の `\` を除く)と、最初に使った行(④でクラスを確かめる。design.md 4.4)。
     *
     * @var array<string, int>
     */
    private array $casts = [];

    /**
     * 構文木を集計し、解析結果を作る。
     *
     * @param list<AnyNode> $tree 構文解析の結果
     *
     * @return Analysis 構文木と集計をまとめた解析結果
     *
     * @throws SqlTemplateSyntaxException identifier() で使う変数を、それ以外の使い方にも使った場合
     */
    public function analyze(array $tree): array
    {
        $this->variables = [];
        $this->identifiers = [];
        $this->valueUses = [];
        $this->includes = [];
        $this->typedSpreads = [];
        $this->untypedSpreads = [];
        $this->casts = [];

        $this->visitNodes($tree);

        foreach ($this->identifiers as $name => $identifierLine) {
            if (!array_key_exists($name, $this->valueUses)) {
                continue;
            }

            throw new SqlTemplateSyntaxException(
                sprintf('$%s is used in identifier() on line %d and also as a value. A variable used in identifier() cannot be used in other ways.', $name, $identifierLine),
                $this->valueUses[$name],
            );
        }

        return [
            'tree' => $tree,
            'variables' => $this->variables,
            'identifiers' => $this->identifiers,
            'includes' => $this->includes,
            'spreads' => ['typed' => $this->typedSpreads, 'untyped' => $this->untypedSpreads],
            'casts' => $this->casts,
        ];
    }

    /**
     * ノードのリストを順にたどる。
     *
     * @param list<AnyNode> $nodes たどるノード
     */
    private function visitNodes(array $nodes): void
    {
        foreach ($nodes as $node) {
            $this->visitNode($node);
        }
    }

    /**
     * ノードの種類ごとに、参照する変数や include を記録し、子のノードをたどる。
     *
     * @param AnyNode $node たどるノード
     */
    private function visitNode(array $node): void
    {
        switch ($node['type']) {
            case Node::TEXT:
                return;

            case Node::OUTPUT:
                $this->useValue($node['value'], $node['line']);
                // クラスの存在と Caster の実装は、④で確かめる(design.md 4.4)
                if ($node['option'] === Node::OPTION_CAST && $node['argument'] !== null) {
                    $this->recordFirst($this->casts, $node['argument'], $node['line']);
                }

                return;

            case Node::ROWS:
                $this->useValue($node['value'], $node['line']);
                return;

            case Node::SPREAD:
                $this->useValue($node['value'], $node['line']);
                // ドライバとの照合は Template の外で行う(design.md 2.2.1)
                if ($node['sqlType'] !== null) {
                    $this->typedSpreads[] = $node['line'];
                } else {
                    $this->untypedSpreads[] = $node['line'];
                }

                return;

            case Node::IDENTIFIER:
                $this->recordFirst($this->variables, $node['name'], $node['line']);
                $this->recordFirst($this->identifiers, $node['name'], $node['line']);
                return;

            case Node::IF:
                $this->visitCondition($node['condition'], $node['line']);
                /** @var list<AnyNode> $then */
                $then = $node['then'];
                $this->visitNodes($then);
                if ($node['else'] !== null) {
                    /** @var list<AnyNode> $else */
                    $else = $node['else'];
                    $this->visitNodes($else);
                }

                return;

            case Node::MATCH:
                $this->useValue($node['subject'], $node['line']);
                foreach ($node['arms'] as $arm) {
                    /** @var list<AnyNode> $body */
                    $body = $arm['body'];
                    $this->visitNodes($body);
                }

                if ($node['default'] !== null) {
                    /** @var list<AnyNode> $default */
                    $default = $node['default'];
                    $this->visitNodes($default);
                }

                return;

            case Node::INCLUDE:
                foreach ($node['arguments'] as $argument) {
                    if ($argument['kind'] !== Node::ARGUMENT_VALUE) {
                        continue;
                    }

                    $this->useValue($argument['value'], $node['line']);
                }

                $this->includes[$node['name']][] = ['line' => $node['line'], 'arguments' => $node['arguments']];
                return;

            default:
                // 種類は型で限られており、すべての case を書いている。case を書き忘れると、この expect が満たされず Mago が警告する
                // @mago-expect analysis:unreachable-switch-default
                throw new \ExplicitSql\Exceptions\InternalErrorException('Unknown node type.');
        }
    }

    /**
     * 条件の中で参照する変数を記録する。
     *
     * @param Condition $condition たどる条件
     * @param int $line 条件を書いた `{% if` の行番号
     */
    private function visitCondition(array $condition, int $line): void
    {
        switch ($condition['type']) {
            case Node::COND_BOOL:
            case Node::COND_IS_NULL:
                $this->useValue($condition['value'], $line);
                return;

            case Node::COND_NOT:
                /** @var Condition $operand */
                $operand = $condition['operand'];
                $this->visitCondition($operand, $line);
                return;

            case Node::COND_AND:
            case Node::COND_OR:
                /** @var list<Condition> $operands */
                $operands = $condition['operands'];
                foreach ($operands as $operand) {
                    $this->visitCondition($operand, $line);
                }

                return;

            default:
                // 種類は型で限られており、すべての case を書いている。case を書き忘れると、この expect が満たされず Mago が警告する
                // @mago-expect analysis:unreachable-switch-default
                throw new \ExplicitSql\Exceptions\InternalErrorException('Unknown condition type.');
        }
    }

    /**
     * identifier() 以外の使い方で値を参照したことを記録する。記録するのは根の変数だけである。
     *
     * @param Value $value 参照した値
     * @param int $line 参照した行番号
     */
    private function useValue(array $value, int $line): void
    {
        $this->recordFirst($this->variables, $value['name'], $line);
        $this->recordFirst($this->valueUses, $value['name'], $line);
    }

    /**
     * 名前と行番号を、まだ記録していなければ記録する(最初の行だけを残す)。
     *
     * @param array<string, int> $records 記録先
     * @param string $name 変数名
     * @param int $line 行番号
     */
    private function recordFirst(array &$records, string $name, int $line): void
    {
        if (array_key_exists($name, $records)) {
            return;
        }

        $records[$name] = $line;
    }
}
