<?php

declare(strict_types=1);

namespace ExplicitSql\Exceptions;

/**
 * 自動実装の DAO の生成物を用意できない場合の例外。
 *
 * 生成物が古いライブラリで作られている、開発環境で生成物を書き込めない、走査の範囲外の DAO を要求した、`explicit-sql:cache` が失敗した場合に投げる(requirements.md 3.3、3.5)。
 * DAO のコードではなく、デプロイの手順、環境、設定を直すものであるため、RuntimeException を継承する。
 */
final class DaoGenerationException extends \RuntimeException implements \ExplicitSql\Exceptions\ExplicitSqlException {}
