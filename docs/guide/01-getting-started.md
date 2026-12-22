# 1. Getting started

English | [日本語](ja/01-getting-started.md)

> [!NOTE]
> This English documentation is an AI translation (Claude Code) of the Japanese original and has not been reviewed by the author. If it differs from the [Japanese version](ja/01-getting-started.md), the Japanese version is correct.

## Installation

```sh
composer require explicit-sql/laravel
```

The service provider (`ExplicitSql\ExplicitSqlServiceProvider`) is registered by package auto-discovery.

To handle date-only, time-only or year-month values, also install brick/date-time (optional).

```sh
composer require brick/date-time:^0.10
```

## Configuration

Publish the configuration file.

```sh
php artisan vendor:publish --tag=explicit-sql-config
```

This creates `config/explicit-sql.php`. To use auto-implemented DAOs, list the directories that contain your DAOs in `scan_directories`. There is no default; if you list nothing, nothing is scanned.

```php
return [
    'scan_directories' => [
        app_path('Dao'),
    ],

    // Where generated files are placed. Usually you do not need to change this (7. Deployment)
    'generated' => [
        'manifest' => base_path('bootstrap/cache/explicit-sql.php'),
        'classes' => base_path('bootstrap/cache/explicit-sql'),
        'development' => storage_path('framework/explicit-sql'),
    ],
];
```

- Subdirectories are scanned too. You can list several directories.
- The directory name is up to you. It does not have to be `app/Dao`.

Database connections are taken from Laravel's `config/database.php` as they are.

## Your first DAO

### Create a table

Migrations can be written in SQL too (6. Migrations).

```sh
php artisan explicit-sql:make-migration create_products
```

```php
<?php

use ExplicitSql\SqlMigration;

return new class extends SqlMigration
{
    protected const string SQL = <<<'SQL'
        CREATE TABLE products (
            id         bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
            name       text NOT NULL,
            price      integer,
            created_at timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP
        )
        SQL;
};
```

```sh
php artisan migrate
```

This example is PostgreSQL SQL. For other databases, write the SQL of that database.

### Write a data class

Write a class that receives one row of the result. Column names are mapped to properties by converting snake_case to camelCase (`created_at` → `createdAt`).

```php
namespace App\Rows;

final class ProductRow
{
    public readonly int $id;
    public readonly string $name;
    public readonly ?int $price;
    public readonly \DateTimeImmutable $createdAt;
}
```

- Values are set via reflection. The constructor is not called.
- The property types determine how values are converted (5. Data classes and type conversion).

### Write a DAO

```php
namespace App\Dao;

use App\Rows\ProductRow;
use ExplicitSql\Attributes\{AutoImplement, FetchAll, FetchOne, FetchValueForWrite};
use ExplicitSql\Dao;

#[AutoImplement]
abstract class ProductDao extends Dao
{
    #[FetchOne(ProductRow::class, <<<'SQL'
        SELECT id, name, price, created_at FROM products WHERE id = {{ $id }}
        SQL)]
    abstract public function find(int $id): ?ProductRow;

    /** @return list<ProductRow> */
    #[FetchAll(ProductRow::class, <<<'SQL'
        SELECT id, name, price, created_at
        FROM products
        WHERE 1 = 1
          {% if $name !== null %}
            AND name LIKE {{ contains($name) }}
          {% endif %}
        ORDER BY id
        SQL)]
    abstract public function search(?string $name = null): array;

    #[FetchValueForWrite('int', <<<'SQL'
        INSERT INTO products (name, price) VALUES ({{ $name }}, {{ $price }}) RETURNING id
        SQL)]
    abstract public function create(string $name, ?int $price): int;
}
```

- `#[AutoImplement]` marks the class for which an implementation class is generated. The abstract class extends `ExplicitSql\Dao`.
- Write templates as nowdocs (`<<<'SQL'`). Do not use double quotes or heredocs (`<<<SQL`), because PHP would interpolate `$name` (3. Templates).
- Placeholders such as `{{ $id }}` in the template receive their values from the method arguments of the same name.

### Use it

Inject the DAO from the container. The generated implementation class is bound in the container to the original type (`ProductDao`).

```php
use App\Dao\ProductDao;

final class ProductController
{
    public function __construct(private readonly ProductDao $products) {}

    public function index(Request $request): array
    {
        return $this->products->search($request->query('name'));
    }
}
```

In the development environment, when you change a DAO, its implementation class is regenerated on the next request. In production, generate it as part of the deployment (7. Deployment).

## Hand-written DAOs

You can also write methods that execute SQL with `$this->sql`, without attributes (2. Executing SQL). They can be mixed with auto-implemented methods in the same class.

```php
#[AutoImplement]
abstract class ProductDao extends Dao
{
    // Auto-implemented methods (same as above)...

    /** @return list<ProductRow> */
    public function cheaperThan(int $price): array
    {
        return $this->sql->fetchAll(ProductRow::class, <<<'SQL'
            SELECT id, name, price, created_at FROM products WHERE price < {{ $price }} ORDER BY price
            SQL, ['price' => $price]);
    }
}
```

A DAO that has only hand-written methods is written as a concrete class extending `Dao`, without `#[AutoImplement]`. It is injected by Laravel's normal auto-resolution.

## What to read next

- [2. Executing SQL](02-executing-sql.md)
- [3. Templates](03-templates.md)
- [8. Coming from Eloquent](08-from-eloquent.md) (if you have been using Eloquent)
