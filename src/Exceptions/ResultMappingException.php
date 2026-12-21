<?php

declare(strict_types=1);

namespace ExplicitSql\Exceptions;

/**
 * 結果が、データクラスや指定した型に合わない場合の例外。
 *
 * 足りないカラム、同じ名前のカラムが複数ある、NULL を nullable でないプロパティに入れる、値を変換できないなど、
 * 結果を見て初めてわかる誤りを表す(requirements.md 3.5)。
 */
final class ResultMappingException extends \UnexpectedValueException implements \ExplicitSql\Exceptions\ExplicitSqlException {}
