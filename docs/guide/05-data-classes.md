# 5. Data classes and type conversion

English | [日本語](ja/05-data-classes.md)

> [!NOTE]
> This English documentation is an AI translation (Claude Code) of the Japanese original and has not been reviewed by the author. If it differs from the [Japanese version](ja/05-data-classes.md), the Japanese version is correct.

## Data classes

SQL results are received as data classes. A data class is a class that only holds values. It has no database connection and no means of issuing SQL.

```php
final class UserRow
{
    public readonly int $id;
    public readonly string $name;
    public readonly ?string $email;
    public readonly \DateTimeImmutable $createdAt;
}
```

- **Define one for each shape of row you fetch.** If the fetched columns are the same, you may reuse it. If the columns differ, define a new class. There is no concept of a class corresponding to a table (an Eloquent model).
- readonly is recommended but not required.
- Values are set via reflection. **The constructor is not called** (even if there is one). Property default values are applied.
- The library has no mechanism for creating data classes. If you create data classes for INSERTs, write a constructor.
- Copies with changed values can be made with PHP's `clone with`. readonly properties cannot be modified from outside the class, so write a `withXxx()` method inside the class, or make the properties `public(set)`.

## Mapping columns to properties

Column names are converted from snake_case to camelCase and mapped to properties.

| Column | Property |
|---|---|
| `created_at` | `createdAt` |
| `address_line1` | `addressLine1` |
| `line_1` | `line1` |
| `UserId` | `UserId` (not converted; does not map to `userId`) |

- Case is distinguished.
- For names that do not follow the conversion rule, specify the corresponding column explicitly with `#[Column('UserId')]`.
- **Extra columns** (with no corresponding property) are ignored.
- **Missing columns** (leaving properties whose values cannot be set) throw an exception. This happens even if the property is nullable or has a default value. This lets you notice columns forgotten in the SQL.
- A result with several columns of the same name (such as overlapping `id`s in a JOIN) throws an exception. Give them aliases with `AS`.
- Two columns mapping to the same property (`user_id` and `userId`) also throw an exception.

On PostgreSQL, unquoted aliases become lowercase. `AS createdAt` becomes `createdat` and throws as a missing column. Write `AS created_at`.

## Basics of type conversion

- **The target type is determined by the property type declaration.** The column type in the database is not considered.
- **Conversions that lose information throw exceptions** (`'12abc'` → int, `1.5` → int, a value beyond the int range → int).
- A property without a type declaration is a definition mistake. If you want to accept anything, declare it as `mixed` (no conversion).
- Union types (`int|string`) are not supported. Nullable types (`?int`) are supported.
- Putting NULL into a non-nullable property throws an exception.

## Rules by type

### int / float / string / bool

| Type | Accepted values | Values that throw |
|---|---|---|
| `int` | int, strings in integer form (`'42'`) | Strings with decimals, out-of-range values, bool |
| `float` | float, int, strings in numeric form | bool, non-numeric strings |
| `string` | string, int | float, bool |
| `bool` | bool, `1` / `0`, `'1'` / `'0'`, `'t'` / `'f'`, `'true'` / `'false'` | Anything else (`2`, `'yes'` and so on) |

### DECIMAL

Can be received as `string`, `BcMath\Number` or `float`.

- For values that need exactness, such as amounts of money, use `BcMath\Number` or `string`.
- `float` can lose precision. Choosing `float` is regarded as your decision about precision.
- `BcMath\Number` does not accept float values (because precision has already been lost when they arrive).

### Date-times

`DateTimeImmutable`, `DateTimeInterface` (creates a `DateTimeImmutable`), `Carbon\CarbonImmutable`, and the mutable `DateTime`, `Carbon\Carbon` and `Illuminate\Support\Carbon` are supported.

- **Immutable classes are recommended.** With mutable classes, even a readonly property's contents can be changed with `$row->createdAt->modify(...)`.
- **The accepted formats are limited, for each database, to the forms that database actually outputs.** Strings that are not date-times, such as `'tomorrow'`, and dates that do not exist (`2026-02-30`, `0000-00-00 00:00:00`) throw exceptions.
- **Date-only values (`'2026-12-10'`) are not accepted as they are.** Receive `date` columns with brick/date-time's `LocalDate`. To receive them with a date-time class, add `#[Format('Y-m-d')]`.
- Time-only values (the `TIME` type) are not made into date-time classes. Receive them with brick/date-time's `LocalTime` or as `string`.

#### Time zones

- **Values without an offset are read as times in the application time zone (`timezone` in `config/app.php`).** This assumes the database stores date-times in the application time zone. It is the same interpretation as Eloquent.
- Values with an offset (PostgreSQL's `timestamptz`, SQL Server's `datetimeoffset`) are read as that point in time and then converted to the application time zone.
- **The date-times returned by the library are always in the application time zone.**
- When writing, values are converted to the application time zone and formatted as `Y-m-d H:i:s` without an offset.

#### Fractional seconds and formats

- The default format for writing is `Y-m-d H:i:s`, and **fractional seconds are not output** (the same as Laravel's default). This avoids the database rounding `10:00:00.6` to `10:00:01` in columns without fractional seconds.
- For columns that need fractional seconds, add `#[Format('Y-m-d H:i:s.u')]`, or write `{{ format($at, 'Y-m-d H:i:s.u') }}` in the template.
- **If you search a column with fractional seconds by equality without specifying a format (`WHERE created_at = {{ $t }}`), the fractional seconds are lost and nothing matches.**
- When reading, the fractional seconds output by the database are accepted. The 7th digit of SQL Server's `datetime2` is truncated for date-time classes (PHP date-times have up to 6 digits). It is not truncated for brick/date-time types.
- A property with `#[Format]` accepts only that format (it does not fall back to the default format). The same format is used for writing.

```php
final class EventRow
{
    #[Format('Y-m-d H:i:s.u')]
    public readonly \DateTimeImmutable $occurredAt;

    #[Format('Y-m-d')]
    public readonly \DateTimeImmutable $eventDate;   // Receives a date-only column with a date-time class

    #[Format('Ymd')]
    public readonly \DateTimeImmutable $legacyDate;   // Stored in the form '20261210'
}
```

### Date-only, time-only and year-month values (brick/date-time)

With brick/date-time installed, the following types can be used. The conversion is determined by the property type alone (no attribute needed).

| Type | Values read | Values written |
|---|---|---|
| `LocalDate` | `2026-12-10` | `2026-12-10` |
| `LocalTime` | `10:00:00` (fractional seconds optional) | `10:00:00` (no fractional seconds) |
| `LocalDateTime` | The same rules as date-time classes. Values with an offset are converted to the application time zone and then the offset is removed | `2026-12-10 10:00:00` (no fractional seconds) |
| `YearMonth` | The integer `YYYYMM` (`202612`) | The integer `YYYYMM` |

- These types have no time zone, so they naturally fit the rule "values without an offset are not converted". `LocalDate` is recommended for date columns.
- `YearMonth` handles only January 1000 to December 9999. Values whose month is not 1 to 12 (`202613`) throw exceptions. If values are stored in a form such as `'2026-12'`, add `#[Format('Y-m')]`.
- `#[Format]` uses the same PHP format as date-time classes. If a part of the value read that the type does not hold is not at its initial value, an exception is thrown (a time other than midnight for `LocalDate`, a day other than the 1st for `YearMonth`, and so on).
- Negative values and values of 24 hours or more in MySQL's `TIME` type (such as `-838:59:59`) cannot be represented by `LocalTime`, so they throw exceptions.

### BackedEnum

Converted with `from()`. Values with no matching case throw exceptions. Enums without values (pure enums) are not supported (if you store case names, renaming a case breaks the existing data).

### JSON

To parse JSON strings, add an attribute. What arrives from the database is a string, and the type alone cannot tell whether it should be parsed as JSON.

```php
use ExplicitSql\Attributes\{Json, JsonListOf};

final class PostRow
{
    public readonly int $id;

    /** @var array<string, mixed> */
    #[Json]
    public readonly array $settings;          // Into an array

    #[Json]
    public readonly AuthorRow $author;        // Into a data class

    /** @var list<CommentRow> */
    #[JsonListOf(CommentRow::class)]
    public readonly array $comments;          // Into a list of data classes
}
```

Parent-child structures built with database functions can be received as they are.

```sql
SELECT p.id, p.settings,
       json_build_object('id', a.id, 'name', a.name) AS author,
       (SELECT COALESCE(json_agg(json_build_object('id', c.id, 'body', c.body) ORDER BY c.id), '[]')
        FROM comments c WHERE c.post_id = p.id) AS comments
FROM posts p JOIN authors a ON a.id = p.author_id
```

- Conversion into data classes uses the same rules as result mapping (key names are converted, missing keys throw, extra keys are ignored).
- A JSON `null` follows the same rules as SQL NULL (null if nullable, otherwise an exception).
- Date-times inside JSON are accepted in a common form regardless of the database (separated by a space or `T`, 1 to 7 digits of fractional seconds, offset none / `Z` / `+09` / `+09:00`).
- Integers beyond the int range are parsed without losing precision. In `#[Json] array`, they become numeric strings.
- **Decimals inside JSON throw exceptions for `BcMath\Number` properties**, because `json_decode()` turns decimals into floats. To handle DECIMAL inside JSON, convert it to a string in SQL before putting it in (`price::text` and so on).
- Nested `#[Json]` properties accept only JSON arrays or objects. If the JSON contains a JSON string (such as when a text column is put into `json_build_object`), convert it with `settings::json` in SQL before putting it in.
- **JSON objects and arrays cannot be distinguished in PHP arrays.** Both `{}` and `[]` become `[]`. Reading `{}` into `#[Json] array` and writing it back produces `[]`. Receive values that must stay JSON objects with a data class (`#[Json] SettingsRow`).

When writing, values of `#[Json]` properties and of the `json()` option are converted to JSON with `JSON_UNESCAPED_UNICODE` and `JSON_UNESCAPED_SLASHES`. Data classes in the value become JSON objects. The keys are the `#[Column]` name if there is one, otherwise the property name converted to snake_case (`createdAt` → `created_at`). Date-times, BackedEnums, `DatabaseValue` and so on in the value are converted by the same rules as binding.

The notation of floats inside JSON follows `serialize_precision` in php.ini (with the default `-1`, the shortest notation that represents the value exactly). If you need exact values, use `BcMath\Number` instead of float (it becomes a string inside JSON).

## Custom types

### Implementing conversion on the type (DatabaseValue)

Value objects you write yourself implement `ExplicitSql\DatabaseValue`. They can be used in any data class without attributes. They can also be passed as template values as they are.

```php
use ExplicitSql\DatabaseValue;

final readonly class Email implements DatabaseValue
{
    private function __construct(public string $value) {}

    public static function fromDatabase(mixed $value): static
    {
        return new static(strtolower((string) $value));
    }

    public function toDatabase(): mixed
    {
        return $this->value;
    }
}

final class UserRow
{
    public readonly Email $email;
}
```

### Specifying a caster class (Cast)

For types you cannot modify yourself (such as `Money` from an external library), or when the same type is stored in different forms depending on the column, write a caster class and specify it with `#[Cast]`.

```php
use ExplicitSql\Caster;

/** @implements Caster<Money> */
final class MoneyCaster implements Caster
{
    public function fromDatabase(mixed $value): mixed
    {
        return Money::ofMinor((int) $value, 'JPY');
    }

    public function toDatabase(mixed $value): mixed
    {
        return $value->getMinorAmount()->toInt();
    }
}

final class OrderRow
{
    #[Cast(MoneyCaster::class)]
    public readonly Money $total;
}
```

- Caster classes are limited to stateless classes that can be created with a constructor without arguments.
- `#[Cast]` takes precedence over the type's `DatabaseValue`.
- For template values, write `{{ cast($total, \App\Casts\MoneyCaster::class) }}`.
- With either approach, null is never passed to the conversion methods. The library handles null.
- `toDatabase()` can return only int / string / float / bool / null.

## Grouping several columns into one class (Embedded)

```php
use ExplicitSql\Attributes\Embedded;

final class Address
{
    public readonly string $postalCode;
    public readonly string $prefecture;
    public readonly string $city;
}

final class CustomerRow
{
    public readonly int $id;

    #[Embedded]
    public readonly Address $address;                // postal_code, prefecture, city

    #[Embedded(prefix: 'shipping_')]
    public readonly ?Address $shippingAddress;       // shipping_postal_code, ...
}
```

- The inner properties use the same rules as result mapping. They can be nested (prefixes are joined from the outside in).
- If you have the same class two or more times, distinguish them with `prefix`. If several properties map to the same column, an exception is thrown.
- If all the corresponding columns are NULL and the property is nullable, it becomes null (such as when a `LEFT JOIN` has no match).
- When writing, reference the inner properties, as in `{{ $customer->address->postalCode }}`. If nullable, branch with `{% if $customer->shippingAddress !== null %}`.

## Properties that are not mapped (Ignore)

The library does nothing with properties that have `#[Ignore]`. It is a discouraged escape hatch for holding values temporarily during processing.

On a readonly property, it stays uninitialized (readonly properties cannot have default values). Use non-readonly properties for temporary values.

## Inheritance and property hooks

- Properties of parent classes and traits are mapped too (including private properties of parents). Static properties are not.
- Reading goes through `set` hooks, and references in templates go through `get` hooks. If a `set` hook normalizes the value, the object's value can differ from the database value. If a `set` hook validates, database data that fails validation throws an exception.
- Virtual properties with only a `get` hook cannot be set, so they are not mapped.

## List of attributes

| Attribute | Meaning |
|---|---|
| `#[Column('name')]` | Specifies the corresponding column name explicitly |
| `#[Format('format')]` | Date-time format |
| `#[Json]` | Converts JSON into an array or a data class |
| `#[JsonListOf(class)]` | Converts JSON into a list of data classes |
| `#[Cast(class)]` | Uses a caster class |
| `#[Embedded(prefix: '...')]` | Groups several columns into one class |
| `#[Ignore]` | Not mapped |

Only one of `#[Json]`, `#[JsonListOf]`, `#[Cast]`, `#[Format]` and `#[Embedded]` can be put on a single property.
