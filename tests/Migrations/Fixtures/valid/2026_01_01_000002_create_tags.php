<?php

declare(strict_types=1);

use ExplicitSql\SqlMigration;

// 定数を配列にして、複数の文を書く
return new class extends SqlMigration {
    protected const array SQL = [
        <<<'SQL'
            CREATE TABLE tags (id integer PRIMARY KEY, name text NOT NULL)
            SQL,
        <<<'SQL'
            CREATE INDEX tags_name ON tags (name)
            SQL,
    ];
};
