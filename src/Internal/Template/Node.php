<?php

declare(strict_types=1);

namespace ExplicitSql\Internal\Template;

/**
 * 構文木のノードの種類と形(design.md 2.2)、解析結果の形(design.md 2.2.1)、部品の解決の結果の形(design.md 2.2.2)。
 *
 * 構文木は、生成するコードにクラス定数として埋め込むため、配列で表す。
 * 子のノードのリストは、Mago が自分自身を参照する型の別名を解決できないため、緩い型(Children)とする。
 * 子のリストを処理に渡す箇所で、`@var list<AnyNode>` などと指定し直す。
 *
 * @phpstan-type Children list<array<string, mixed>>
 * @phpstan-type Access array{access: Node::ACCESS_PROPERTY|Node::ACCESS_INDEX, key: string|int}
 * @phpstan-type Value array{name: string, path: list<Access>}
 * @phpstan-type BoolCondition array{type: Node::COND_BOOL, value: Value}
 * @phpstan-type IsNullCondition array{type: Node::COND_IS_NULL, value: Value, negated: bool}
 * @phpstan-type NotCondition array{type: Node::COND_NOT, operand: array<string, mixed>}
 * @phpstan-type AndCondition array{type: Node::COND_AND, operands: list<array<string, mixed>>}
 * @phpstan-type OrCondition array{type: Node::COND_OR, operands: list<array<string, mixed>>}
 * @phpstan-type Condition BoolCondition|IsNullCondition|NotCondition|AndCondition|OrCondition
 * @phpstan-type Option Node::OPTION_CONTAINS|Node::OPTION_STARTS_WITH|Node::OPTION_ENDS_WITH|Node::OPTION_JSON|Node::OPTION_FORMAT|Node::OPTION_CAST
 * @phpstan-type TextNode array{type: Node::TEXT, line: int, text: string}
 * @phpstan-type OutputNode array{type: Node::OUTPUT, line: int, value: Value, option: ?Option, argument: ?string}
 * @phpstan-type SpreadNode array{type: Node::SPREAD, line: int, value: Value, sqlType: ?string}
 * @phpstan-type RowsNode array{type: Node::ROWS, line: int, value: Value, fields: list<string>}
 * @phpstan-type IdentifierNode array{type: Node::IDENTIFIER, line: int, name: string}
 * @phpstan-type IfNode array{type: Node::IF, line: int, condition: Condition, then: Children, else: ?Children}
 * @phpstan-type MatchArm array{values: list<int|string>, body: Children}
 * @phpstan-type MatchNode array{type: Node::MATCH, line: int, subject: Value, arms: list<MatchArm>, default: ?Children}
 * @phpstan-type LiteralArgument array{kind: Node::ARGUMENT_LITERAL, literal: string}
 * @phpstan-type ValueArgument array{kind: Node::ARGUMENT_VALUE, value: Value}
 * @phpstan-type IncludeNode array{type: Node::INCLUDE, line: int, name: string, arguments: array<string, LiteralArgument|ValueArgument>}
 * @phpstan-type AnyNode TextNode|OutputNode|SpreadNode|RowsNode|IdentifierNode|IfNode|MatchNode|IncludeNode
 * @phpstan-type IncludeUse array{line: int, arguments: array<string, LiteralArgument|ValueArgument>}
 * @phpstan-type Analysis array{tree: list<AnyNode>, variables: array<string, int>, identifiers: array<string, int>, includes: array<string, list<IncludeUse>>, spreads: array{typed: list<int>, untyped: list<int>}, casts: array<string, int>}
 * @phpstan-type ResolvedFragment array{analysis: Analysis, includes: array<string, string>}
 * @phpstan-type Resolution array{analysis: Analysis, includes: array<string, string>, fragments: array<string, ResolvedFragment>}
 *
 * @internal
 */
final class Node
{
    /** ノードの種類: SQL の部分(verbatim の中身を含む) */
    public const int TEXT = 1;

    /** ノードの種類: 値の埋め込み(`{{ $v }}`、`{{ contains($v) }}` などのオプション付きを含む) */
    public const int OUTPUT = 2;

    /** ノードの種類: 配列の展開(`{{ ...$ids }}`、`{{ ...$ids<bigint> }}`。sqlType は空配列のときに使う型) */
    public const int SPREAD = 3;

    /** ノードの種類: 行の展開(`{{ rows($users, 'id', 'name') }}`) */
    public const int ROWS = 4;

    /** ノードの種類: 識別子の引数の埋め込み(`{{ identifier($alias) }}`) */
    public const int IDENTIFIER = 5;

    /** ノードの種類: 条件分岐(`{% if %}`) */
    public const int IF = 6;

    /** ノードの種類: 候補からの選択(`{% match %}`) */
    public const int MATCH = 7;

    /** ノードの種類: 部品の埋め込み(`{% include %}`) */
    public const int INCLUDE = 8;

    /** 条件の種類: bool の判定(`$active`) */
    public const int COND_BOOL = 11;

    /** 条件の種類: null の判定(`$x === null` / `$x !== null`) */
    public const int COND_IS_NULL = 12;

    /** 条件の種類: 否定(`!`) */
    public const int COND_NOT = 13;

    /** 条件の種類: 論理積(`&&`) */
    public const int COND_AND = 14;

    /** 条件の種類: 論理和(`||`) */
    public const int COND_OR = 15;

    /** 値の参照の経路: プロパティ(`->name`) */
    public const int ACCESS_PROPERTY = 21;

    /** 値の参照の経路: 配列の要素(`['name']`、`[0]`) */
    public const int ACCESS_INDEX = 22;

    /** オプション: 部分一致の LIKE(`contains($v)`) */
    public const int OPTION_CONTAINS = 31;

    /** オプション: 前方一致の LIKE(`startsWith($v)`) */
    public const int OPTION_STARTS_WITH = 32;

    /** オプション: 後方一致の LIKE(`endsWith($v)`) */
    public const int OPTION_ENDS_WITH = 33;

    /** オプション: JSON(`json($v)`) */
    public const int OPTION_JSON = 34;

    /** オプション: 日時の書式(`format($v, 'Y-m-d')`。引数は書式) */
    public const int OPTION_FORMAT = 35;

    /** オプション: 変換クラス(`cast($v, \X::class)`。引数は先頭の `\` を除いたクラス名) */
    public const int OPTION_CAST = 36;

    /** 部品の引数の種類: 文字列リテラル(識別子の引数として使える) */
    public const int ARGUMENT_LITERAL = 41;

    /** 部品の引数の種類: 値(変数と、そのプロパティや要素の参照) */
    public const int ARGUMENT_VALUE = 42;
}
