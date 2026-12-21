<?php

declare(strict_types=1);

namespace ExplicitSql\Exceptions;

/**
 * SQL のテンプレートの構文が誤っている場合の例外。
 *
 * テンプレートの誤りはプログラムの誤りであり、実行時の状況によらないため、LogicException を継承する。
 * 部品(include)の解決で見つかる誤りも含む(requirements.md 3.5)。
 */
final class SqlTemplateSyntaxException extends \LogicException implements \ExplicitSql\Exceptions\ExplicitSqlException
{
    /**
     * 例外を作る。メッセージの先頭には、部品の名前(あれば)と行番号を付け加える。
     *
     * @param string $detail 誤りの内容(英語。部品の名前と行番号を含まない)
     * @param int $templateLine 誤りのあるテンプレートの行番号(1から数える)。部品の中の誤りでは、部品の中の行
     * @param ?string $fragment 誤りのある部品の名前(`宣言したクラス::定数名`)。部品の外なら null
     * @param ?\Throwable $previous 元の例外(部品の名前を付けて投げ直す場合)
     */
    public function __construct(
        public readonly string $detail,
        public readonly int $templateLine,
        public readonly ?string $fragment = null,
        ?\Throwable $previous = null,
    ) {
        parent::__construct(
            $fragment === null
                ? sprintf('Template syntax error on line %d: %s', $templateLine, $detail)
                : sprintf('Template syntax error in fragment %s on line %d: %s', $fragment, $templateLine, $detail),
            0,
            $previous,
        );
    }

    /**
     * 部品の名前を付けた例外を作る。
     *
     * @param string $fragment 部品の名前(`宣言したクラス::定数名`)
     *
     * @return self 部品の名前を付けた例外(元の例外を previous に持つ)
     */
    public function withFragment(string $fragment): self
    {
        return new self($this->detail, $this->templateLine, $fragment, $this);
    }
}
