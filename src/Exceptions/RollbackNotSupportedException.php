<?php

declare(strict_types=1);

namespace ExplicitSql\Exceptions;

/**
 * `SqlMigration` のロールバック(`down()`)が呼ばれた場合の例外(requirements.md 3.5、6章)。
 *
 * マイグレーションは前進のみとし、ロールバックは提供しない。`migrate:rollback` / `migrate:reset` / `migrate:refresh` で投げる。
 * 例外で処理を止めるため、実行履歴(`migrations` テーブル)の記録は削除されない。
 * 提供しない操作を使ったという使い方の誤りであるため、LogicException を継承する。
 */
final class RollbackNotSupportedException extends \LogicException implements \ExplicitSql\Exceptions\ExplicitSqlException {}
