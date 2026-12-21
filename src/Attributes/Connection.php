<?php

declare(strict_types=1);

namespace ExplicitSql\Attributes;

/**
 * DAO が使う DB の接続名を指定する(requirements.md 3.3)。指定がなければ、既定の接続を使う。
 *
 * DAO のクラス、親クラス、インターフェースのいずれかに付ける。異なる接続名が2つ以上あれば、DAO の定義の誤りとする。
 *
 * ```php
 * #[Connection('analytics')]
 * final class ReportDao extends Dao { ... }
 * ```
 */
#[\Attribute(\Attribute::TARGET_CLASS)]
final readonly class Connection
{
    /**
     * 接続名を指定する。
     *
     * @param string $name Laravel の接続名(`config/database.php` の `connections` のキー)
     */
    public function __construct(
        public string $name,
    ) {}
}
