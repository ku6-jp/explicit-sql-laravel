# 6. Migrations

English | [日本語](ja/06-migrations.md)

> [!NOTE]
> This English documentation is an AI translation (Claude Code) of the Japanese original and has not been reviewed by the author. If it differs from the [Japanese version](ja/06-migrations.md), the Japanese version is correct.

DDL is written in SQL too. The execution mechanism (`php artisan migrate`, the `migrations` table that records history, `RefreshDatabase` in tests) is Laravel's own. The library only provides a way to write the content of migrations in SQL.

## Creating a file

```sh
php artisan explicit-sql:make-migration create_users
```

This creates a file such as `database/migrations/2026_12_21_000000_create_users.php`. The handling of the name and the date-time rules are the same as Laravel's `make:migration`. The only options are `--path` and `--realpath`, with the same meaning as in `make:migration`.

## How to write

```php
<?php

use ExplicitSql\SqlMigration;

return new class extends SqlMigration
{
    protected const string SQL = <<<'SQL'
        CREATE TABLE users (
            id         bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
            name       text NOT NULL,
            email      text NOT NULL UNIQUE,
            created_at timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP
        )
        SQL;
};
```

- Write the SQL as a nowdoc in the class constant `SQL`. Constants cannot contain variables, so runtime values do not enter the DDL.
- If the constant is missing, private, not a string, or only whitespace, a `MigrationDefinitionException` is thrown at execution.
- To specify the connection, write `protected $connection = 'analytics';`, the same as in Laravel.

```sh
php artisan migrate
```

## One statement per file

**Write only one SQL statement in each migration.** The library does not check this (it is a convention).

- The SQL is sent to the database as written, without prepare (Laravel's `unprepared()`). So two or more statements will be executed, but the state after a failure partway through becomes hard to understand.
- A single statement is executed atomically on its own. Even on databases such as MySQL, where DDL cannot be rolled back in a transaction, the state after a failure is clear at the unit of a file.
- Since there is no prepare, you do not need to write PostgreSQL's jsonb `?` operator as `??` (unlike in templates).

## Not wrapped in a transaction

On PostgreSQL and SQL Server, Laravel wraps each migration in a transaction. Migrations of this library are executed without a transaction. So you can write statements that cannot be executed inside a transaction as they are.

```php
return new class extends SqlMigration
{
    protected const string SQL = <<<'SQL'
        CREATE INDEX CONCURRENTLY users_email ON users (email)
        SQL;
};
```

- If PostgreSQL's `CREATE INDEX CONCURRENTLY` fails partway through, an unusable (INVALID) index remains. `DROP INDEX` it before running again (PostgreSQL's behavior).
- If you want to execute several statements in one transaction, or combine settings such as `SET lock_timeout` with DDL, you cannot write that with this library's migrations. Use Laravel's standard migrations alongside them (they run on the same mechanism, so they can be mixed).

## No rollback

Migrations only move forward. To undo something, write a new migration that undoes it.

| Command | Behavior |
|---|---|
| `migrate:rollback` | An exception (`RollbackNotSupportedException`) |
| `migrate:reset` | An exception |
| `migrate:refresh` | An exception |
| `migrate:fresh` | Works (because it drops all tables and rebuilds them) |
| `RefreshDatabase` in tests | Works |

- **If you used `migrate:refresh` during development, use `migrate:fresh` instead.**
- Because execution stops with an exception, the history records are not deleted. It never happens that only the record is deleted without doing anything, so that the next `migrate` re-executes the same DDL and fails.
- If they are mixed in the same batch with Laravel's standard migrations (those with `down()`), rollback undoes them from the newest, so it may roll back partway and then stop with an exception.

## Query log and pretend

`unprepared()` also goes through Laravel's common processing, so the query log, the `QueryExecuted` event, and `php artisan migrate --pretend` work as they are.
