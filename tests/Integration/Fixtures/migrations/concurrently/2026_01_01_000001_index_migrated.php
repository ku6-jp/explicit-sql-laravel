<?php

declare(strict_types=1);

use ExplicitSql\SqlMigration;

// PostgreSQL で、トランザクションの中では実行できない文
return new class extends SqlMigration {
    protected const string SQL = <<<'SQL'
        CREATE INDEX CONCURRENTLY migrated_id ON migrated (id)
        SQL;
};
