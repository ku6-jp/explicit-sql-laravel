<?php

declare(strict_types=1);

use ExplicitSql\SqlMigration;

// 2つ目の要素が失敗する。トランザクションで包むことを指定する
return new class extends SqlMigration {
    public $withinTransaction = true;

    protected const array SQL = [
        <<<'SQL'
            CREATE TABLE partial (id INT PRIMARY KEY)
            SQL,
        <<<'SQL'
            CREATE TABLE partial (id INT PRIMARY KEY)
            SQL,
    ];
};
