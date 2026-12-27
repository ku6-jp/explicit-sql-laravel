<?php

declare(strict_types=1);

use ExplicitSql\SqlMigration;

// 2つ目の要素が失敗する(トランザクションで包まない既定のまま)
return new class extends SqlMigration {
    protected const array SQL = [
        <<<'SQL'
            CREATE TABLE partial (id INT PRIMARY KEY)
            SQL,
        <<<'SQL'
            CREATE TABLE partial (id INT PRIMARY KEY)
            SQL,
    ];
};
