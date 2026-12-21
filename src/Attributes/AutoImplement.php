<?php

declare(strict_types=1);

namespace ExplicitSql\Attributes;

/**
 * DAO の自動実装の対象であることを示す目印(requirements.md 3.3)。
 *
 * `Dao` を継承した抽象クラスか、インターフェースに付ける。実行のアトリビュート(`#[FetchOne]` など)を付けた抽象メソッドを、
 * ライブラリが生成するクラスで実装する。生成したクラスは、コンテナで元の型に紐付ける。
 *
 * ```php
 * #[AutoImplement]
 * abstract class UserDao extends Dao
 * {
 *     #[FetchOne(UserRow::class, <<<'SQL'
 *         SELECT id, name FROM users WHERE id = {{ $id }}
 *         SQL)]
 *     abstract public function findById(int $id): ?UserRow;
 * }
 * ```
 */
#[\Attribute(\Attribute::TARGET_CLASS)]
final class AutoImplement {}
