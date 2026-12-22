# 4. Auto-implemented DAOs

English | [日本語](ja/04-auto-implement.md)

> [!NOTE]
> This English documentation is an AI translation (Claude Code) of the Japanese original and has not been reviewed by the author. If it differs from the [Japanese version](ja/04-auto-implement.md), the Japanese version is correct.

In this style, you write SQL in method attributes and let the library generate the implementation class. Template variables are assigned from the method arguments of the same name. Names and types are checked at generation time, so more mistakes are found before execution than with hand-written implementations.

## How to write

```php
use ExplicitSql\Attributes\{AutoImplement, Execute, FetchAll, FetchOne, FetchValue};
use ExplicitSql\Dao;

#[AutoImplement]
abstract class UserDao extends Dao
{
    #[FetchOne(UserRow::class, <<<'SQL'
        SELECT id, name, email FROM users WHERE id = {{ $id }}
        SQL)]
    abstract public function find(int $id): ?UserRow;

    /** @return list<UserRow> */
    #[FetchAll(UserRow::class, <<<'SQL'
        SELECT id, name, email FROM users WHERE id IN ({{ ...$ids }}) ORDER BY id
        SQL)]
    abstract public function findMany(array $ids): array;

    #[FetchValue('int', 'SELECT COUNT(*) FROM users')]
    abstract public function count(): int;

    #[Execute(<<<'SQL'
        UPDATE users SET email = {{ $email }} WHERE id = {{ $id }}
        SQL)]
    abstract public function changeEmail(int $id, string $email): int;
}
```

- Add `#[AutoImplement]` to the class, and extend `ExplicitSql\Dao`.
- Declare the methods to be auto-implemented as `abstract`, and add an execution attribute.
- Fragments (constants with `#[Fragment]`) and hand-written methods can be written in the same class.
- The name of the generated class is `ExplicitSql\Generated\` followed by the original fully qualified name (`ExplicitSql\Generated\App\Dao\UserDao`). It appears in exception stack traces and the like.
- The generated class is bound in the container to the original type (`UserDao`). A new instance is created each time it is resolved from the container.

### Attributes

| Attribute | Method executed | Return type |
|---|---|---|
| `#[FetchOne(class, SQL)]` | `fetchOne` | A nullable type (`?UserRow`) |
| `#[FetchAll(class, SQL)]` | `fetchAll` | `array` |
| `#[FetchValue(type, SQL)]` | `fetchValue` | A type to which the attribute's type can be assigned |
| `#[FetchColumn(type, SQL)]` | `fetchColumn` | `array` |
| `#[FetchIterator(class, SQL)]` | `fetchIterator` | `iterable` / `Traversable` / `Iterator` / `Generator` |
| `#[Execute(SQL)]` | `execute` | `int` (the number of affected rows) or `void` |

Each has a `ForWrite` version (`#[FetchOneForWrite]` and so on; see 2. Executing SQL).

- The result class and type are always written in the attribute. They are not determined from the return type. `@return` PHPDoc is not read either.
- You can also make the return type an interface and write a class implementing it in the attribute.
- If the types disagree, such as `#[FetchValue('?int', ...)]` with a return type of `int`, it is an error at generation time.

### Declaring with an interface

```php
#[AutoImplement]
interface UserQueries
{
    #[FetchOne(UserRow::class, 'SELECT id, name, email FROM users WHERE id = {{ $id }}')]
    public function find(int $id): ?UserRow;
}
```

The generated class extends `Dao` and implements the interface. Fragments can be written in interfaces too (they become public constants).

Declaring with an interface has the following limitations. If you need any of these, declare with an abstract class.

| Limitation | Reason | With an abstract class |
|---|---|---|
| Hand-written methods cannot be written | Interface methods cannot have bodies, and `$this->sql` cannot be used | They can be written in the same class as auto-implemented methods |
| A custom constructor cannot be written | Same as above | It can be written (pass the required arguments to the `Dao` constructor) |
| Auto-implemented methods can only be public | Interface methods are limited to public | protected abstract methods can also be auto-implemented and called internally from hand-written methods |
| Fragments become public constants | Interface constants are limited to public | They can be protected and hidden from the outside |
| Traits cannot be used | A PHP restriction | Fragments can be shared with traits |
| No hint to review the configuration is shown when the DAO is outside the scan | An interface is not a child of `Dao` (see "Outside the scan" below) | A hint is shown in the development environment |

To share fragments among several interfaces, write the fragments in a parent interface and inherit them with `extends`.

```php
interface SoftDeleteFragments
{
    #[Fragment]
    const string NOT_DELETED = '{{ identifier($alias) }}.deleted_at IS NULL';
}

#[AutoImplement]
interface UserQueries extends SoftDeleteFragments { /* ... */ }
```

### Intermediate parent classes

A class without `#[AutoImplement]` is not a generation target (and is not an error). You can write an intermediate parent class that collects shared fragments.

```php
abstract class AppDao extends Dao
{
    #[Fragment]
    protected const string NOT_DELETED = '{{ identifier($alias) }}.deleted_at IS NULL';
}

#[AutoImplement]
abstract class UserDao extends AppDao { /* ... */ }
```

## Checks at generation time

The following mistakes are found when the implementation class is generated.

### Arguments and variables

- A variable referenced by the template has no corresponding argument.
- An argument is not used in the template.

### Argument types and usage

The argument types are checked against how the arguments are used in the template. **If not every value of the declared type fits the usage, it is an error** (anything that "might pass when executed" is not allowed).

| Usage in the template | Type required of the argument |
|---|---|
| `{% if $x %}` | `bool` |
| `$x === null` / `$x !== null` | A nullable type |
| `...$x` / `rows($x, ...)` | `array` |
| LIKE, such as `contains($x)` | `string` |
| `format($x, 'format')` | A date-time type (`DateTimeInterface` and the brick/date-time types) |
| `json($x)` | Arrays, scalars, bindable classes, data classes |
| `cast($x, caster class)` | Any declared type |
| `{% match $x %}` | `int` if the case labels are integers, `string` if they are strings |
| `$x->prop` | The declared type declares that property |
| `$x['key']` | `array` (the elements are not checked) |
| `{{ $x }}` | A bindable type (see "Value conversion" in 3. Templates) |

- An argument without a type declaration is an error. `mixed` and `object` are errors too, because they do not fit any usage.
- Inside `{% if $x !== null %}`, `$x` is checked as the type without null. The "null means no condition" style can be written as is with a `?string` argument.

```php
#[FetchAll(UserRow::class, <<<'SQL'
    SELECT id, name, email FROM users
    WHERE 1 = 1
      {% if $name !== null %} AND name LIKE {{ contains($name) }} {% endif %}
    SQL)]
abstract public function search(?string $name = null): array;   // passes
```

### Declaration mistakes

- There is an abstract method without an execution attribute.
- A method has an execution attribute but also a body.
- A method has two or more execution attributes.
- Static methods, by-reference arguments (`&$x`), variadic arguments (`...$ids`). Receive arrays as `array $ids`.
- `#[AutoImplement]` is on a concrete class. The abstract class does not extend `Dao`.
- An argument default value is not a constant expression (such as `new Foo()`). Scalars, null, arrays, enum cases and constants can be used.
- Template syntax errors, fragments that cannot be found, mistakes in data class definitions.

All the mistakes in one DAO are collected into a single `DaoDefinitionException`. The message lists them one per line, in the form `App\Dao\UserDao::find: ...`.

## When classes are generated

| Environment | When they are generated |
|---|---|
| Development | When the application boots. Only changed DAOs are regenerated |
| Production | At deployment, with `php artisan explicit-sql:cache` (or `php artisan optimize`) |

Which behavior applies is determined not by the environment name but by **whether the scan result file (`bootstrap/cache/explicit-sql.php`) exists**. This is the same approach as Laravel's `route:cache`. See 7. Deployment for details.

### Development environment

- At boot, the directories in `scan_directories` are scanned, and implementations of the classes and interfaces with `#[AutoImplement]` are generated in `storage/framework/explicit-sql/`.
- From the second boot on, the modification times of the DAOs and the files they reference (parent classes, traits, interfaces, classes of argument types, data classes, caster classes and so on) are compared, and only the changed ones are regenerated.
- Classes in `vendor/` are not compared. If you change classes of packages installed with Composer, delete the generated files with `php artisan explicit-sql:clear`.
- Classes in the scanned directories that cannot be loaded by the autoloader (for example, placed in a location that does not follow PSR-4) are skipped.

### When mistakes are reported

**No exceptions are thrown when the application boots.** A DAO with mistakes throws an exception when it is resolved from the container. This prevents a mistake in one DAO from breaking the whole application, or even commands such as `php artisan migrate`. DAOs without mistakes can be used as they are.

### Outside the scan

If a DAO is outside `scan_directories`, or you forgot to configure it, requesting that DAO throws an exception (`DaoGenerationException`) that tells you to review the scan configuration. This hint is given only in the development environment, and only for DAOs declared as abstract classes. In production and for interfaces, you get Laravel's error (`Target [...] is not instantiable`).

## Generated code

The generated classes are in `storage/framework/explicit-sql/` (development) or `bootstrap/cache/explicit-sql/` (production). They contain the parse results of the templates (array constants) and the original template strings. At runtime, templates are not parsed; the embedded parse results are used. Values are expanded by the same process as in hand-written implementations.

Do not edit the generated files.
