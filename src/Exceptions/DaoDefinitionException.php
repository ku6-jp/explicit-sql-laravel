<?php

declare(strict_types=1);

namespace ExplicitSql\Exceptions;

/**
 * DAO の定義の誤りを表す例外。
 *
 * クラス、親クラス、インターフェースに異なる `#[Connection]` があるなど、DAO のクラスだけで決まる誤りを表す(requirements.md 3.5)。
 * プログラムの誤りであるため、LogicException を継承する。
 */
final class DaoDefinitionException extends \LogicException implements \ExplicitSql\Exceptions\ExplicitSqlException {}
