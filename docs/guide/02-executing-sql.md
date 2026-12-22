# 2. Executing SQL

English | [日本語](ja/02-executing-sql.md)

> [!NOTE]
> This English documentation is an AI translation (Claude Code) of the Japanese original and has not been reviewed by the author. If it differs from the [Japanese version](ja/02-executing-sql.md), the Japanese version is correct.

SQL is executed by `ExplicitSql\SqlExecutor`. Inside a DAO, use it as `$this->sql`. Auto-implemented DAOs also use this class from the generated code.

## Methods

The methods are divided not by the kind of SQL but by **the shape of the result they return**.

| Method | Returns | When the result does not fit |
|---|---|---|
| `fetchOne($class, $sql, $params)` | One row as a data class. null if there are 0 rows | Exception if there are 2 or more rows |
| `fetchAll($class, $sql, $params)` | A list of all rows as data classes | |
| `fetchValue($type, $sql, $params)` | The value of one row and one column | Exception if there are 2 or more rows or 2 or more columns. For 0 rows, see below |
| `fetchColumn($type, $sql, $params)` | A list of the values of one column | Exception if there are 2 or more columns |
| `fetchIterator($class, $sql, $params)` | A generator that converts rows into data classes one at a time | |
| `execute($sql, $params)` | The number of affected rows | |

```php
$user  = $this->sql->fetchOne(UserRow::class, 'SELECT id, name FROM users WHERE id = {{ $id }}', ['id' => $id]);
$count = $this->sql->fetchValue('int', 'SELECT COUNT(*) FROM users');
$max   = $this->sql->fetchValue('?int', 'SELECT MAX(price) FROM products');
$ids   = $this->sql->fetchColumn('int', 'SELECT id FROM users ORDER BY id');
$rows  = $this->sql->execute('DELETE FROM sessions WHERE expires_at < {{ $now }}', ['now' => $now]);
```

### fetchOne

- Returns null if there are 0 rows. There is no method that throws on 0 rows (an equivalent of `firstOrFail`). If you need one, write `?? throw ...`.
- Throws if there are 2 or more rows. If you only want the first row, write `LIMIT 1` or similar in the SQL.

### Types for fetchValue and fetchColumn

The result type must always be given as a string. You can write it the same way as a PHP type declaration (`'int'`, `'?int'`, `'int|null'`, `\DateTimeImmutable::class`, `'?' . \DateTimeImmutable::class`, and so on).

- When there are 0 rows or the value is NULL, `fetchValue` returns null if the type is nullable, and throws otherwise. For `MAX()` and the like, specify `'?int'`.
- With a nullable type, you cannot tell whether null means "no row" or "the value is NULL". If you need to tell them apart, use `fetchOne`.
- In static analysis, the return values of `fetchValue` and `fetchColumn` are `mixed` (because the type is passed as a string). If you want types, use auto-implemented DAOs. You can declare the return type, and it is checked at generation time.

### fetchIterator

This method lets you avoid holding the data classes of all rows in memory at the same time.

```php
foreach ($this->sql->fetchIterator(OrderRow::class, 'SELECT ... FROM orders ORDER BY id') as $order) {
    // Process one row at a time
}
```

- The SQL is executed when the method is called (not when you start iterating the generator).
- It can be iterated only once.
- **The database driver may read the whole result into memory** (MySQL's PDO uses buffered queries by default). What you mainly save is the memory of the data class objects. Laravel's `cursor()` has the same limitation.
- For truly large amounts of data, fetch in chunks with the keyset method.

  ```php
  $lastId = 0;
  do {
      $orders = $this->orders->after($lastId, 1000);   // WHERE id > {{ $lastId }} ORDER BY id LIMIT {{ $limit }}
      foreach ($orders as $order) {
          // ...
      }
      $lastId = $orders === [] ? $lastId : end($orders)->id;
  } while (count($orders) === 1000);
  ```

### execute

Executes SQL that returns no rows, and returns the number of affected rows. It always uses the write connection.

## The write connection (ForWrite)

If you separate connections with Laravel's read / write configuration, the `fetch` methods use the read connection (replica). The following SQL must be executed on the write connection:

- SQL that writes and returns results at the same time, such as `INSERT ... RETURNING`
- `SELECT ... FOR UPDATE`

For this reason, each method has a `ForWrite` version (`fetchOneForWrite`, `fetchAllForWrite`, `fetchValueForWrite`, `fetchColumnForWrite`, `fetchIteratorForWrite`).

```php
$id = $this->sql->fetchValueForWrite('int', <<<'SQL'
    INSERT INTO users (name) VALUES ({{ $name }}) RETURNING id
    SQL, ['name' => $name]);
```

After executing, the ForWrite versions tell Laravel's connection that a write has happened. With the `sticky` setting, later reads in the same request use the write connection.

**Even if you do not separate read / write connections, use the ForWrite versions for SQL that writes, and for `SELECT ... FOR UPDATE`.**

- If you separate the connections later, the code keeps working correctly without changes.
- Without separate connections, `INSERT ... RETURNING` can be executed with the versions without ForWrite (such as `fetchValue`). However, writing it that way is not recommended. If there is a ForWrite version but you write with the other one, readers will misunderstand your intent.
- The library does not parse SQL, so it does not check this choice.

## Parameters

In hand-written implementations, pass the parameters as an associative array. The keys are the template variable names (without the `$`).

```php
$this->sql->fetchAll(UserRow::class, <<<'SQL'
    SELECT id, name FROM users WHERE status = {{ $status }} LIMIT {{ $limit }}
    SQL, ['status' => $status, 'limit' => $limit]);
```

PHP's `compact()` saves you from writing the names twice.

```php
$this->sql->fetchAll(UserRow::class, '...', compact('status', 'limit'));
```

Parameters are checked strictly at runtime.

- If a variable referenced by the template is not in the array, an exception is thrown. A null value and a missing key are distinguished.
- If a parameter passed in the array is never used in the template, an exception is thrown as well.
- The check covers the whole template. A reference inside a `{% if %}` branch that was not executed also throws if it is not in the array. Typos in branches that your tests did not go through are found too.

This strictness exists because treating a missing variable as "false" could silently drop a `WHERE` condition and execute SQL that targets every row.

In hand-written implementations, there is no way to check parameter names and types statically. If type safety matters to you, use auto-implemented DAOs (4. Auto-implemented DAOs).

## Checking without executing SQL (render)

Gets the result of converting a template into SQL and bound values. It does not connect to the database. Use it for unit testing and debugging templates.

```php
$rendered = $this->sql->render('SELECT * FROM users WHERE id IN ({{ ...$ids }})', ['ids' => [1, 2]]);
$rendered->sql;       // 'SELECT * FROM users WHERE id IN (?, ?)'
$rendered->bindings;  // [1, 2]
```

The bound values are the values actually passed to the database, after type conversion (date-time formatting and so on).

## Hand-written DAOs

Extend `ExplicitSql\Dao` and write methods that use `$this->sql`.

```php
use ExplicitSql\Dao;

final class ReportDao extends Dao
{
    /** @return list<SalesRow> */
    public function monthlySales(\Brick\DateTime\YearMonth $month): array
    {
        return $this->sql->fetchAll(SalesRow::class, <<<'SQL'
            SELECT product_id, SUM(amount) AS total
            FROM sales
            WHERE sold_month = {{ $month }}
            GROUP BY product_id
            SQL, ['month' => $month]);
    }
}
```

- The constructor of `Dao` receives a `SqlExecutor`. If you get the DAO from Laravel's container, a `SqlExecutor` for the default connection is injected.
- If you write your own constructor, call `parent::__construct($sql)`.
- Method names and shapes are up to you. The library does not depend on method names.
- The intended usage is "one method, one SQL" (the library does not enforce it).

Where you do not use the container, you can create one with `new SqlExecutor($connection, $databaseManager, $timezone)` (a Laravel connection, the `DatabaseManager`, and the application time zone).

## Specifying the database connection

Add `#[Connection]` to a DAO that uses a connection other than the default. The name is a connection name in `config/database.php`.

```php
use ExplicitSql\Attributes\Connection;

#[Connection('analytics')]
final class EventDao extends Dao
{
    // ...
}
```

- It works for hand-written DAOs, auto-implemented DAOs, and DAOs declared as interfaces.
- Attributes on parent classes and interfaces are read too. If two or more different connection names are found, an exception (`DaoDefinitionException`) is thrown.
- It has the same name as Laravel's `Illuminate\Database\Connection`. If you use both in the same file, give one an alias with `use ... as ...`.

## Transactions

The library has no transaction feature. Use the `transaction()` of Laravel's connection one layer above the DAO (in a service or similar). Nesting (savepoints), retries on deadlock, and `afterCommit` work as they are.

```php
final class OrderService
{
    public function __construct(
        private readonly \Illuminate\Database\ConnectionInterface $db,
        private readonly OrderDao $orders,
        private readonly StockDao $stocks,
    ) {}

    public function place(Order $order): int
    {
        return $this->db->transaction(function () use ($order): int {
            $this->stocks->reserve($order->productId, $order->quantity);

            return $this->orders->create($order);
        });
    }
}
```

**A DAO with `#[Connection]` is not included in a transaction on the default connection.** Even if you start `transaction()` on the default connection, the SQL of a `#[Connection('analytics')]` DAO is executed outside the transaction. Start the transaction on the same connection as that DAO.

## Relationship with Laravel features

SQL is executed with the `select()` / `cursor()` / `affectingStatement()` of Laravel's connection. Therefore the following features work as they are:

- The query log (`DB::enableQueryLog()`), `DB::listen()`, and the `QueryExecuted` event (Telescope, Debugbar, Pulse and others)
- `DB::whenQueryingForLongerThan()`
- Reconnecting when the connection is lost (outside a transaction)
- Switching between read / write connections, and `sticky`

Laravel's exceptions (`QueryException`, `UniqueConstraintViolationException` and so on) are thrown as they are, without wrapping. Existing code that catches unique constraint violations keeps working.

### pretend()

Inside `DB::pretend()`, SQL is not executed and the results are empty. Therefore methods such as a non-nullable `fetchValue` throw exceptions. `fetchIterator` causes a PHP `Error` (the same as Laravel's `cursor()`). To check the SQL of a DAO, use the query log or `DB::listen()` instead of `pretend()`.

## Exceptions

All exceptions thrown by the library implement `ExplicitSql\Exceptions\ExplicitSqlException`. You can catch them all with `catch (ExplicitSqlException $e)`.

| Exception | Extends | When |
|---|---|---|
| `SqlTemplateSyntaxException` | `LogicException` | Syntax errors in a template, including a fragment that cannot be found |
| `SqlTemplateParameterException` | `InvalidArgumentException` | Missing or extra parameters, null passed to LIKE or IN, a value that cannot be converted, and so on |
| `DataClassDefinitionException` | `LogicException` | Mistakes in a data class definition (no type declaration, a union type, and so on), including mistakes in the type string of `fetchValue` |
| `ResultMappingException` | `UnexpectedValueException` | The result does not fit (missing columns, duplicate column names, a value that cannot be converted, NULL into a non-nullable property, 2 or more rows in `fetchOne`, and so on) |
| `DaoDefinitionException` | `LogicException` | Mistakes in a DAO definition, including mistakes found when generating an auto-implemented DAO |
| `DaoGenerationException` | `RuntimeException` | The generated files for DAOs cannot be prepared (7. Deployment) |
| `MigrationDefinitionException` | `LogicException` | Mistakes in a migration definition |
| `RollbackNotSupportedException` | `LogicException` | A migration rollback was executed |
| `InternalErrorException` | `LogicException` | A bug in the library |

Exception messages are in English. For template mistakes, the message includes the line number and, inside a fragment, the name of the fragment.
