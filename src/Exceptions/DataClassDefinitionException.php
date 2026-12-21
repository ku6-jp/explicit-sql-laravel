<?php

declare(strict_types=1);

namespace ExplicitSql\Exceptions;

/**
 * データクラスの定義の誤りを表す例外。
 *
 * 型の宣言がない、対応しない型、アトリビュートの誤った組み合わせ、2つのプロパティが同じカラムに対応するなど、
 * 結果を見なくてもクラスだけで決まる誤りを表す。fetchValue / fetchColumn に渡した型の文字列の誤りも含む(requirements.md 3.5)。
 * プログラムの誤りであるため、LogicException を継承する。
 */
final class DataClassDefinitionException extends \LogicException implements \ExplicitSql\Exceptions\ExplicitSqlException {}
