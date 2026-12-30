# Explicit SQL

English | [日本語](README.ja.md)

> [!NOTE]
> This English documentation is an AI translation (Claude Code) of the Japanese original and has not been reviewed by the author. If it differs from the [Japanese version](README.ja.md), the Japanese version is correct.

A data access library for Laravel that does not hide SQL. Use it instead of Eloquent.

> **The database is the core of the application. Therefore, SQL is not hidden.**

What Explicit SQL makes explicit is **when SQL is issued**. SQL is issued only when you call a method that executes SQL, so looking at the call site tells you where SQL is issued. Reading a model property never runs SQL behind the scenes.

On the other hand, the library automatically helps you write SQL safely. Values are always bound, and results are converted into typed classes. DAO implementation classes can also be generated from the SQL written on the methods.

## Example

Define a class that receives results (a data class) for each shape of row you fetch.

```php
final class UserRow
{
    public readonly int $id;
    public readonly string $name;
    public readonly \DateTimeImmutable $createdAt;
}
```

List methods and their SQL in a DAO. The library generates the implementations of the abstract methods.

```php
use ExplicitSql\Attributes\{AutoImplement, Execute, FetchAll, FetchOne, Fragment};
use ExplicitSql\Dao;

#[AutoImplement]
abstract class UserDao extends Dao
{
    #[Fragment]
    protected const string VISIBLE = <<<'SQL'
        {{ identifier($alias) }}.deleted_at IS NULL
        SQL;

    #[FetchOne(UserRow::class, <<<'SQL'
        SELECT u.id, u.name, u.created_at
        FROM users u
        WHERE u.id = {{ $id }} AND {% include VISIBLE(alias: 'u') %}
        SQL)]
    abstract public function find(int $id): ?UserRow;

    /** @return list<UserRow> */
    #[FetchAll(UserRow::class, <<<'SQL'
        SELECT u.id, u.name, u.created_at
        FROM users u
        WHERE {% include VISIBLE(alias: 'u') %}
          {% if $name !== null %}
            AND u.name LIKE {{ contains($name) }}
          {% endif %}
        ORDER BY u.id
        SQL)]
    abstract public function search(?string $name = null): array;

    #[Execute(<<<'SQL'
        UPDATE users SET name = {{ $name }}, updated_at = CURRENT_TIMESTAMP WHERE id = {{ $id }}
        SQL)]
    abstract public function rename(int $id, string $name): int;
}
```

Inject the DAO from the container.

```php
final class UserController
{
    public function __construct(private readonly UserDao $users) {}

    public function show(int $id): UserRow
    {
        return $this->users->find($id) ?? abort(404);
    }
}
```

Template variables (`$id`, `$name`) are assigned from the method arguments. Their names and types are checked when the implementation is generated, and any mismatch is an error at that point.

## Features

- **All SQL is written by hand.** Simple INSERTs and UPDATEs by primary key are no exception. There is no query builder.
- **Templates build SQL safely.** You can embed values, branch on conditions, expand IN lists, escape LIKE patterns, and reuse common conditions (fragments). Values always become placeholders and bound values; they are never embedded into SQL as strings.
- **Results are received as typed classes.** Conversion is determined by the property type declarations. Lossy conversions (such as `'12abc'` to int) throw exceptions.
- **DAO implementations are generated.** The SQL in the method attributes is checked against the method arguments, so mistakes are found before execution. Generated methods can be mixed with hand-written ones.
- **Migrations are written in SQL, too.** They run on Laravel's own mechanism (`php artisan migrate`).
- **Database-specific features are not in the way.** You can write `RETURNING`, window functions, JSON types and so on as they are.

## Requirements

- PHP 8.6 or later
- Laravel 13 or later
- Databases: PostgreSQL, MySQL, MariaDB, SQL Server, SQLite (the databases Laravel supports)
- To handle date-only, time-only or year-month values: [brick/date-time](https://github.com/brick/date-time) 0.10 (optional)

## Installation

```sh
composer require explicit-sql/laravel
php artisan vendor:publish --tag=explicit-sql-config
```

The service provider is registered by package auto-discovery. Continue with [Getting started](docs/guide/01-getting-started.md).

## Guide

The main branch of this repository is the development version, so the README and the guide may include unreleased changes. For the documentation of a release, refer to the tag of the version you use (such as `v0.2.0`).

| Page | Contents |
|---|---|
| [1. Getting started](docs/guide/01-getting-started.md) | Configuration and your first DAO |
| [2. Executing SQL](docs/guide/02-executing-sql.md) | `SqlExecutor` methods, hand-written DAOs, transactions, connections |
| [3. Templates](docs/guide/03-templates.md) | Template syntax |
| [4. Auto-implemented DAOs](docs/guide/04-auto-implement.md) | DAOs written with attributes, and checks at generation time |
| [5. Data classes and type conversion](docs/guide/05-data-classes.md) | How results are received, and the rules for converting values |
| [6. Migrations](docs/guide/06-migrations.md) | Migrations written in SQL |
| [7. Deployment](docs/guide/07-deployment.md) | Building the generated files for production |
| [8. Coming from Eloquent](docs/guide/08-from-eloquent.md) | Differences from Eloquent, and how to write common tasks |
| [9. Database notes](docs/guide/09-databases.md) | Things to watch for in PostgreSQL, MySQL, SQL Server and others |

## About development

The code and documentation of this library are written with Claude Code (Anthropic's AI).

- The specifications are decided by the author and recorded, together with the reasons and the rejected alternatives, in the [requirements](docs/requirements.md) and [design](docs/design.md) documents (in Japanese).
- Integration tests on PostgreSQL, MySQL, MariaDB, SQL Server and SQLite, and static analysis (Mago), all pass.
- The English documentation is an AI translation of the Japanese version. The author reviews only the Japanese version.

## License

0BSD
