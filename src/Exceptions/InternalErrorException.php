<?php

declare(strict_types=1);

namespace ExplicitSql\Exceptions;

/**
 * ライブラリの内部の誤り(起こりえないはずの状態)を表す例外。
 *
 * 利用者の使い方の誤りではなく、ライブラリの不具合である(requirements.md 3.5)。
 * プログラムの誤りであるため、LogicException を継承する。
 */
final class InternalErrorException extends \LogicException implements \ExplicitSql\Exceptions\ExplicitSqlException
{
    /**
     * 例外を作る。メッセージの末尾には、ライブラリの不具合であることを示す一文を付け加える。
     *
     * @param string $message 崩れた前提の内容(英語)
     */
    public function __construct(string $message)
    {
        parent::__construct($message . ' This is a bug in Explicit SQL.');
    }
}
