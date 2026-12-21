<?php

declare(strict_types=1);

namespace ExplicitSql\Exceptions;

/**
 * テンプレートに渡したパラメータが誤っている場合の例外。
 *
 * パラメータの過不足、参照したプロパティや要素がない、bool の判定に bool 以外を渡したなど、
 * テンプレートを展開するときに値によって見つかる誤りを表す(requirements.md 3.5)。
 */
final class SqlTemplateParameterException extends \InvalidArgumentException implements \ExplicitSql\Exceptions\ExplicitSqlException
{
    /**
     * 例外を作る。メッセージの先頭には、部品の名前(あれば)と行番号(あれば)を付け加える。
     *
     * @param string $detail 誤りの内容(英語。部品の名前と行番号を含まない)
     * @param ?int $templateLine 誤りに関わるテンプレートの行番号(1から数える)。部品の中の誤りでは、部品の中の行。行に結び付かない誤りでは null
     * @param ?string $fragment 誤りのある部品の名前(`宣言したクラス::定数名`)。部品の外なら null
     * @param ?\Throwable $previous 元の例外(部品の名前やメソッド名を付けて投げ直す場合)
     * @param ?string $method 誤りのあるテンプレートを書いた、自動実装のメソッド(`クラス名::メソッド名`。design.md 2.4)。手書きの実装では null
     */
    public function __construct(
        public readonly string $detail,
        public readonly ?int $templateLine = null,
        public readonly ?string $fragment = null,
        ?\Throwable $previous = null,
        public readonly ?string $method = null,
    ) {
        $places = [];
        if ($method !== null) {
            $places[] = 'in ' . $method;
        }

        if ($fragment !== null) {
            $places[] = 'in fragment ' . $fragment;
        }

        $location = $places === [] ? '' : ' ' . implode(', ', $places);
        if ($templateLine !== null) {
            $location .= sprintf(' on line %d', $templateLine);
        }

        parent::__construct(sprintf('Template parameter error%s: %s', $location, $detail), 0, $previous);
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
        return new self($this->detail, $this->templateLine, $fragment, $this, $this->method);
    }

    /**
     * 自動実装のメソッド名を付けた例外を作る。
     *
     * @param string $method メソッド(`クラス名::メソッド名`)
     *
     * @return self メソッド名を付けた例外(元の例外を previous に持つ)
     */
    public function withMethod(string $method): self
    {
        return new self($this->detail, $this->templateLine, $this->fragment, $this, $method);
    }
}
