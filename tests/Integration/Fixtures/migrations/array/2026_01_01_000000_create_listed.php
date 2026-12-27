<?php

declare(strict_types=1);

use ExplicitSql\SqlMigration;

// 定数を配列にして、複数の文を要素に分けて書く
return new class extends SqlMigration {
    protected const array SQL = [
        <<<'SQL'
            CREATE TABLE listed (id INT PRIMARY KEY, code INT NOT NULL)
            SQL,
        <<<'SQL'
            CREATE INDEX listed_code ON listed (code)
            SQL,
        <<<'SQL'
            INSERT INTO listed (id, code) VALUES (1, 10)
            SQL,
    ];
};
