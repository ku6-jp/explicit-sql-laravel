<?php

declare(strict_types=1);

use ExplicitSql\SqlMigration;

// 1つのマイグレーションに、複数の文を書く
return new class extends SqlMigration {
    protected const string SQL = <<<'SQL'
        CREATE TABLE migrated (id INT PRIMARY KEY);
        INSERT INTO migrated (id) VALUES (1);
        INSERT INTO migrated (id) VALUES (2);
        SQL;
};
