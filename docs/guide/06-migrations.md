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
- If the constant is missing, private, neither a string nor an array, or only whitespace, a `MigrationDefinitionException` is thrown at execution.
- To specify the connection, write `protected $connection = 'analytics';`, the same as in Laravel.

```sh
php artisan migrate
```

## Writing several statements

To write several statements, make the constant `SQL` an array of strings. The elements are sent to the database one at a time, from the first. You can write a table definition and its indexes together in one file.

```php
return new class extends SqlMigration
{
    protected const array SQL = [
        <<<'SQL'
            CREATE TABLE posts (
                id      bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
                user_id bigint NOT NULL
            )
            SQL,
        <<<'SQL'
            CREATE INDEX posts_user_id ON posts (user_id)
            SQL,
    ];
};
```

- **Write only one SQL statement in each string (each array element).** The library does not check this (it is a convention). Two or more statements in one string will be executed, but how far execution got when one fails partway through differs by database.
- The array must be a list (integer keys in order from 0). An empty array, an element that is not a string, and an element that is only whitespace throw a `MigrationDefinitionException`. These mistakes are checked before execution starts, so it never happens that only the earlier elements are executed.
- **If an element fails partway through, the earlier elements are not rolled back** (with the default of no transaction). The migration is not recorded in the history, so running `migrate` again executes from the first element again and fails. Fix the database by hand and then run it again. To roll back, specify `$withinTransaction` as described below.
- The SQL is sent to the database as written, without prepare (Laravel's `unprepared()`). So you do not need to write PostgreSQL's jsonb `?` operator as `??` (unlike in templates).

## Transactions

On PostgreSQL and SQL Server, Laravel wraps each migration in a transaction. Migrations of this library are executed without a transaction by default. So you can write statements that cannot be executed inside a transaction as they are.

```php
return new class extends SqlMigration
{
    protected const string SQL = <<<'SQL'
        CREATE INDEX CONCURRENTLY users_email ON users (email)
        SQL;
};
```

- If PostgreSQL's `CREATE INDEX CONCURRENTLY` fails partway through, an unusable (INVALID) index remains. `DROP INDEX` it before running again (PostgreSQL's behavior).

### Wrapping in a transaction

If you want several statements written as an array to be rolled back together when one fails partway through, set `$withinTransaction` of Laravel's migration to true.

```php
return new class extends SqlMigration
{
    public $withinTransaction = true;

    protected const array SQL = [
        // ...
    ];
};
```

- **It takes effect only on PostgreSQL and SQL Server.** On MySQL, MariaDB and SQLite, Laravel does not wrap the migration in a transaction even if you specify it, so the earlier statements remain (MySQL and MariaDB commit implicitly when DDL is executed, so DDL would not be rolled back even inside a transaction).
- A wrapped migration cannot contain statements that cannot be executed inside a transaction, such as `CREATE INDEX CONCURRENTLY`. Put them in a separate migration.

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
