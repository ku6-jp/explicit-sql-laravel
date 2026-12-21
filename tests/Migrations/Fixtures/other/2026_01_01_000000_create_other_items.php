<?php

declare(strict_types=1);

use ExplicitSql\SqlMigration;

// 接続を指定したマイグレーション
return new class extends SqlMigration {
    /** 接続名 */
    protected $connection = 'other';

    protected const string SQL = <<<'SQL'
        CREATE TABLE other_items (id integer PRIMARY KEY)
        SQL;
};
