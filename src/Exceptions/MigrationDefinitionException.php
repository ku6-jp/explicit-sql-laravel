<?php

declare(strict_types=1);

namespace ExplicitSql\Exceptions;

/**
 * マイグレーションの定義の誤りを表す例外。
 *
 * `SqlMigration` を継承したマイグレーションで、定数 `SQL` がない、private である、文字列でない、空白だけである場合に投げる(requirements.md 3.5、6章)。
 * プログラムの誤りであるため、LogicException を継承する。
 */
final class MigrationDefinitionException extends \LogicException implements \ExplicitSql\Exceptions\ExplicitSqlException {}
