# 3. Templates

English | [日本語](ja/03-templates.md)

> [!NOTE]
> This English documentation is an AI translation (Claude Code) of the Japanese original and has not been reviewed by the author. If it differs from the [Japanese version](ja/03-templates.md), the Japanese version is correct.

SQL is written as a template. The library parses the template, converts it into SQL and bound values, and executes it.

## Delimiters

| Delimiter | Purpose | Example |
|---|---|---|
| `{{ }}` | Embedding values | `WHERE id = {{ $id }}` |
| `{% %}` | Control structures | `{% if $name !== null %}` |
| `{# #}` | Template comments (not output) | `{# exclude deleted rows #}` |

- Inside the delimiters, the syntax follows PHP. Variables have a `$`, and you use `&&`, `||`, `!` and `=== null`.
- Outside the delimiters, the text is output as SQL as it is. Templates do not recognize the structure of SQL (string literals or comments). `{{ }}` inside SQL comments (`--`, `/* */`) is also interpreted as template syntax. Write comments that you do not want to output with `{# #}`.
- Lines that contain only control structures or comments are removed from the output entirely. This makes the query log easier to read.

## Write templates as nowdocs

Always write templates as nowdocs (`<<<'SQL'`) or in single quotes.

```php
// Good
$this->sql->fetchOne(UserRow::class, <<<'SQL'
    SELECT id, name FROM users WHERE id = {{ $id }}
    SQL, ['id' => $id]);

// Bad: in heredocs and double quotes, PHP interpolates $id
$this->sql->fetchOne(UserRow::class, <<<SQL
    SELECT id, name FROM users WHERE id = {{ $id }}
    SQL, ['id' => $id]);
```

With a heredoc, the template ends up in a form without `$`, such as `{{ 1 }}`. Template variables require a `$`, so in most cases this becomes a syntax error and you notice. However, if the interpolated value happens to contain a string that is valid template syntax, there is no syntax error. If the value is user input, **this can lead to SQL injection**.

With auto-implemented DAOs, this problem does not occur, because a heredoc that interpolates variables in an attribute argument is a PHP compile error.

## Embedding values

```sql
WHERE u.id = {{ $id }}
```

Values always become placeholders (`?`) and bound values. They are never embedded into SQL as strings.

### Properties and array elements

```sql
INSERT INTO users (name, email) VALUES ({{ $user->name }}, {{ $user->email }})
UPDATE users SET name = {{ $row['name'] }} WHERE id = {{ $row['id'] }}
```

- They can be chained (`$order->customer->name`, `$row['address']['city']`).
- A property or element that does not exist throws an exception. So does a null value along the way. There is no null-safe access (`?->`).
- Only string and integer literals can be written inside the `[...]` of an array element (`$row[$key]` cannot be written).
- Properties are read with normal property access. Virtual properties with `get` hooks can also be referenced.

### Value conversion

Values are converted into bound values according to their type (5. Data classes and type conversion).

| PHP value | Bound value |
|---|---|
| int / string / null | As is |
| float | The shortest string that represents the value exactly (no exponent notation) |
| bool | 1 / 0 (Laravel's conversion) |
| `DateTimeInterface` | `Y-m-d H:i:s` in the application time zone (no fractional seconds) |
| brick/date-time types | `LocalDate` as `Y-m-d`, `LocalTime` as `H:i:s`, `LocalDateTime` as `Y-m-d H:i:s`, `YearMonth` as the integer `YYYYMM` |
| BackedEnum | `->value` |
| `BcMath\Number` | A string |
| Types implementing `DatabaseValue` | The value of `toDatabase()` |
| Other objects, arrays | An exception (even with `__toString()`, they are not implicitly converted to strings) |

## Options

Options are specified on an embedded value in the form of a PHP function call.

| Option | Purpose | Example |
|---|---|---|
| `contains($v)` / `startsWith($v)` / `endsWith($v)` | LIKE matching anywhere / at the start / at the end | `name LIKE {{ contains($name) }}` |
| `format($v, 'format')` | Date-time format | `{{ format($at, 'Y-m-d H:i:s.u') }}` |
| `json($v)` | Convert to JSON | `settings = {{ json($settings) }}` |
| `cast($v, \FullyQualifiedName::class)` | Use a caster class | `{{ cast($price, \App\Casts\MoneyCaster::class) }}` |
| `identifier($v)` | Embed an identifier argument inside a fragment | See "Fragments" below |
| `rows($rows, 'field', ...)` | Expand multiple rows | See "Expanding rows" below |

- Options cannot be nested (`contains(cast(...))` cannot be written).
- Only the names above can be called. Arbitrary functions cannot be called.
- The class name in `cast()` is written inside the template string, so `use` does not apply. Write the fully qualified name with a leading `\`.
- Options in the template take precedence over the attributes on data class properties (`#[Format]` and so on).

### LIKE

```sql
WHERE name LIKE {{ contains($name) }}
```

`%`, `_` and the escape character in the value (and `[` on SQL Server) are escaped, `%` is added, and the value is bound. The ESCAPE clause is output too (`name LIKE ? ESCAPE '!'`). Even if user input contains `%`, the character itself is searched for. It works on the five databases and with PostgreSQL's `ILIKE`.

- A null value throws an exception, because `LIKE NULL` silently matches 0 rows. If you want no condition when the value is null, wrap it in `{% if $name !== null %}`.
- A value that is not a string (such as int) also throws. Value objects such as `DatabaseValue` can be used if the converted result is a string.

## Expanding arrays (IN lists)

```sql
WHERE id IN ({{ ...$ids }})
```

`[1, 2, 3]` becomes `IN (?, ?, ?)`.

- **An empty array becomes the empty set.** `IN` matches no rows, and `NOT IN` matches all rows. It works correctly when combined with other conditions using `AND` / `OR`.
- null throws an exception. So does a null element in the array (because `NOT IN (1, NULL)` silently excludes all rows).
- A value that is not an array also throws. Conversely, passing an array to a normal embedding (`{{ $ids }}`) also throws.

### On PostgreSQL, write the type

On PostgreSQL, write a type when expanding an array. Without one, an exception is thrown.

```sql
WHERE id IN ({{ ...$ids<bigint> }})
WHERE code IN ({{ ...$codes<text> }})
```

An empty array is replaced with `SELECT CAST(NULL AS bigint) WHERE 1 = 0`, because PostgreSQL cannot compare an untyped NULL with a column.

- The type only has to be comparable with the column (bigint works with an integer column; text with a uuid column is an error).
- When the array is not empty, the type is not used. Therefore **a typo in the type does not cause a database error until the array becomes empty.**
- On databases other than PostgreSQL, writing a type throws an exception.

### "null means no condition, an empty array means the empty set"

If you do not want to filter, pass null and do not output the IN list at all in the template.

```sql
WHERE 1 = 1
  {% if $ids !== null %}
    AND id IN ({{ ...$ids }})
  {% endif %}
```

## Expanding rows (bulk INSERT)

```php
$this->sql->execute(<<<'SQL'
    INSERT INTO users (id, name, created_at) VALUES {{ rows($users, 'id', 'name', 'createdAt') }}
    SQL, ['users' => $users]);
```

This expands to `(?, ?, ?), (?, ?, ?), ...`.

- Always write the field names. The values of each row are arranged in the order written, so that you can visually match them against the column list of the INSERT.
- The names are PHP-side names: the public property names (`createdAt`) if the rows are objects, or the keys if they are arrays.
- Properties and keys that are not written are ignored. You can pass data classes as they are.
- **An empty array throws an exception.** If it can be empty, check `if ($users !== [])` on the caller side.
- A null value inside a row is bound as NULL. If the array itself or a row is null, an exception is thrown.
- If the rows are data classes, the property attributes (`#[Format]`, `#[Json]` and so on) are used too.
- **Each database limits the number of placeholders** (up to 2,099 on SQL Server, up to 65,535 on PostgreSQL, MySQL and MariaDB). The library does not check this. If there can be many rows, execute in chunks.

  ```php
  foreach (array_chunk($users, 500) as $chunk) {
      $this->users->insertMany($chunk);
  }
  ```

This is much faster than inserting one row at a time. It can also be used for bulk UPDATEs with `FROM (VALUES ...) AS v(...)`.

## Conditional branches

```sql
{% if $name !== null %}
  AND name LIKE {{ contains($name) }}
{% endif %}

{% if $includeDeleted %}
  ...
{% else %}
  AND deleted_at IS NULL
{% endif %}
```

Only the following can be written in a condition:

- A bool variable (`{% if $active %}`). If the value is not a bool, an exception is thrown. PHP's truthy / falsy (treating `'0'` or `0` as false) is not used.
- A null check (`$x === null` / `$x !== null`). Write null on the right.
- `!`, `&&`, `||` and parentheses. Parentheses are required when mixing `&&` and `||`. They are also required when a null check directly follows `!` (`!($x === null)`).

Comparison operators and function calls cannot be written. Compute the check you need as a bool in PHP and pass it in. There is no `else if`; nest `if`s instead.

## Choosing from candidates (match)

Switches identifiers and keywords that cannot be bound, such as sort columns and directions.

```sql
ORDER BY
  {% match $sort %}
    {% case 'name', 'title' %} u.name
    {% case 'created' %}       u.created_at
    {% default %}              u.id
  {% endmatch %}
  {% match $direction %}
    {% case 'asc' %}  ASC
    {% case 'desc' %} DESC
  {% endmatch %}
```

- The value is used only to decide which candidate to choose, and does not go into the SQL. Only the candidates written in the template go into the SQL.
- As with PHP's `match` expression, the comparison is strict (`===`) and there is no fallthrough. If nothing matches and there is no `{% default %}`, an exception is thrown.
- `case` is a keyword that PHP's `match` expression does not have. Since the content of each branch is a piece of SQL, it marks the start of a branch.
- Case labels are single-quoted strings or integers. Strings and integers cannot be mixed in one match.
- The value is limited to int / string / null. null matches no case (it goes to `{% default %}` if there is one).
- The type of the value must be the same as the type of the case labels (string if the labels are strings). If it differs, an exception is thrown even if there is a `{% default %}`, so that you notice a mistake in the value passed. To choose by an enum, write `{% match $sort->value %}`.

If you bind an identifier (`ORDER BY ?`), it is treated as a constant, and the sorting is ignored without an error. There is also no feature for embedding raw SQL. Choose the pieces you want to change dynamically from candidates with this syntax.

## Fragments (include)

Conditions shared by several SQL statements are made into fragments and embedded. They correspond to Eloquent's scopes.

```php
use ExplicitSql\Attributes\Fragment;

abstract class UserDao extends Dao
{
    #[Fragment]
    protected const string VISIBLE = <<<'SQL'
        {{ identifier($alias) }}.deleted_at IS NULL
          AND {{ identifier($alias) }}.created_at >= {{ $since }}
        SQL;

    // ...
}
```

```sql
SELECT u.id, u.name
FROM users u
WHERE {% include VISIBLE(alias: 'u', since: $since) %}
```

- A fragment is written as a class constant of the DAO with `#[Fragment]`. It cannot be private (it must be protected or public).
- Constants cannot contain variables or function calls, so there is no room for runtime values to enter the SQL.
- The name of a fragment is the constant name. It is case-sensitive.
- Fragments are looked up in the DAO class, its parent classes, traits and interfaces. Write fragments used by several DAOs in a trait (DAOs declared as interfaces cannot use traits, so write them in a parent interface; see 4. Auto-implemented DAOs).
- Arguments are passed by name. For a fragment without arguments, do not write parentheses (`{% include VISIBLE %}`).
- Inside a fragment, only what is passed as arguments can be referenced. The variables of the outer template are not visible.
- A fragment can embed another fragment. Cycles throw an exception.
- To combine fragments, use `{% include %}` inside a fragment rather than concatenating constants (`self::A . ' AND ...'`). Concatenation is not forbidden either (the value is fixed at compile time, so no runtime values enter it).

### Identifier arguments and value arguments

| Kind | How it is used inside the fragment | What can be passed |
|---|---|---|
| Identifier argument | `{{ identifier($alias) }}` | A string literal written in the template (`alias: 'u'`). Allowed characters are `[A-Za-z_][A-Za-z0-9_]*` |
| Value argument | `{{ $since }}` and so on | A variable (`since: $since`, `since: $filter->since`) |

Which kind an argument is depends on how it is used inside the fragment. A variable cannot be passed as an identifier argument, because a runtime value entering the SQL as an identifier would be the same hole as embedding raw SQL.

## Escaping (verbatim)

Use this when you want to write template symbols in the SQL as they are.

```sql
SELECT {% verbatim %}'{{1,2},{3,4}}'{% endverbatim %}::int[][]
```

- Everything from `{% verbatim %}` to `{% endverbatim %}` is not parsed and is output as it is.
- If a closing delimiter (`}}`, `%}`, `#}`) appears in the SQL without an opening delimiter, it is a syntax error. Wrap PostgreSQL two-dimensional array literals and nested JSON literals in verbatim.

## No automatic fixes

The library does not remove leftover `AND` / `OR`, empty `WHERE`s, or leftover commas. Write templates so that every combination of branches produces correct SQL.

```sql
WHERE 1 = 1
  {% if $name !== null %} AND name LIKE {{ contains($name) }} {% endif %}
  {% if $status !== null %} AND status = {{ $status }} {% endif %}
```

In the SET clause of a dynamic UPDATE, put a column that is always updated (such as `updated_at`) first.

```sql
UPDATE users
SET updated_at = CURRENT_TIMESTAMP
  {% if $name !== null %}, name = {{ $name }}{% endif %}
  {% if $email !== null %}, email = {{ $email }}{% endif %}
WHERE id = {{ $id }}
```

## Literals and detailed rules

- The only literals that can be used inside delimiters are single-quoted strings (escaped with `\'` and `\\`), integers and `null`.
- Keywords (`if`, `match` and so on) and option names (`contains` and so on) are case-sensitive.
- A trailing comma cannot be written at the end of a comma-separated list.
- The end tags are `{% endif %}`, `{% endmatch %}` and `{% endverbatim %}`.

## PostgreSQL jsonb `?` operators

PDO treats `?` as a placeholder. Write PostgreSQL's jsonb operators `?`, `?|` and `?&` as `??`, `??|` and `??&` in templates (a PDO rule).

```sql
WHERE settings ?? 'theme'
```

Alternatively, use functions such as `jsonb_exists()`. If you forget, it is a database error. The library does not replace them. In migrations, SQL is sent without prepare, so write `?` as it is.
