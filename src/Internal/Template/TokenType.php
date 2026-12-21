<?php

declare(strict_types=1);

namespace ExplicitSql\Internal\Template;

/**
 * テンプレートのトークンの種類。
 *
 * @internal
 */
enum TokenType
{
    /** SQL の部分(テンプレートとして解釈しない文字列) */
    case Text;

    /** `{{` */
    case OutputStart;

    /** `}}` */
    case OutputEnd;

    /** `{%` */
    case BlockStart;

    /** `%}` */
    case BlockEnd;

    /** `$name`(値は `$` を除いた名前) */
    case Variable;

    /** `if` / `contains` / `VISIBLE` / `null` など(キーワード、関数名、部品名、プロパティ名) */
    case Name;

    /** `\App\Casts\MoneyCaster`(値は先頭の `\` を除いた名前) */
    case FullyQualifiedName;

    /** シングルクォートの文字列(値はエスケープを解除した中身) */
    case String;

    /** 整数(値は10進数の文字列) */
    case Integer;

    /** `===` */
    case Identical;

    /** `!==` */
    case NotIdentical;

    /** `!` */
    case Not;

    /** `&&` */
    case And;

    /** `||` */
    case Or;

    /** `(` */
    case OpenParen;

    /** `)` */
    case CloseParen;

    /** `[` */
    case OpenBracket;

    /** `]` */
    case CloseBracket;

    /** `,` */
    case Comma;

    /** `:` */
    case Colon;

    /** `::` */
    case DoubleColon;

    /** `->` */
    case Arrow;

    /** `...` */
    case Ellipsis;

    /** 配列の展開の型(`<bigint>`)。値は `<` と `>` の内側(前後の空白を除く) */
    case SqlType;

    /** テンプレートの終わり */
    case End;
}
