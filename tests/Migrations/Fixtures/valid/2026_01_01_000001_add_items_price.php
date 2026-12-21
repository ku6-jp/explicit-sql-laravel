<?php

declare(strict_types=1);

use ExplicitSql\SqlMigration;

// 型のない定数も使える
return new class extends SqlMigration {
    protected const SQL = <<<'SQL'
        ALTER TABLE items ADD COLUMN price integer
        SQL;
};
