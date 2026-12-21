<?php

declare(strict_types=1);

use ExplicitSql\SqlMigration;

return new class extends SqlMigration {
    protected const string SQL = <<<'SQL'
        CREATE TABLE items (id integer PRIMARY KEY, name text NOT NULL)
        SQL;
};
