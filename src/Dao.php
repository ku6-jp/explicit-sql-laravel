<?php

declare(strict_types=1);

namespace ExplicitSql;

/**
 * DAO の基底クラス(requirements.md 3.3)。
 *
 * コンストラクタで受け取った SqlExecutor を、この DAO のクラスに結び付けて `$this->sql` に入れる。
 * 結び付けることで、テンプレートの include がこのクラスの部品(`#[Fragment]`)を探し、`#[Connection]` の接続を使う。
 *
 * ```php
 * final class UserDao extends Dao
 * {
 *     public function findById(int $id): ?UserRow
 *     {
 *         return $this->sql->fetchOne(UserRow::class, <<<'SQL'
 *             SELECT id, name FROM users WHERE id = {{ $id }}
 *             SQL, compact('id'));
 *     }
 * }
 * ```
 *
 * 独自のコンストラクタを書く場合は、`parent::__construct($sql)` を呼ぶこと。
 */
abstract class Dao
{
    /** SQL を実行するもの(この DAO のクラスと接続に結び付けたもの) */
    protected readonly SqlExecutor $sql;

    /**
     * SqlExecutor を、この DAO のクラスに結び付ける。
     *
     * @param SqlExecutor $sql SQL を実行するもの(通常はコンテナが注入する)
     *
     * @throws Exceptions\DaoDefinitionException 異なる接続名の `#[Connection]` が2つ以上ある場合
     */
    public function __construct(SqlExecutor $sql)
    {
        $this->sql = $sql->forDao(static::class);
    }
}
