# 9. Database notes

English | [日本語](ja/09-databases.md)

> [!NOTE]
> This English documentation is an AI translation (Claude Code) of the Japanese original and has not been reviewed by the author. If it differs from the [Japanese version](ja/09-databases.md), the Japanese version is correct.

The library works on the databases Laravel supports (PostgreSQL, MySQL, MariaDB, SQL Server, SQLite). It does not try to make SQL portable between databases. You may use database-specific features as they are. Setups where tests and production use different kinds of databases are not supported.

This page collects things to watch for on each database.

## PostgreSQL

- **Write a type when expanding arrays (IN lists)** (`{{ ...$ids<bigint> }}`). Without one, an exception is thrown. A typo in the type does not cause a database error until the array becomes empty (3. Templates).
- **Write the jsonb operators `?`, `?|` and `?&` as `??`, `??|` and `??&` in templates** (a PDO rule). Alternatively, use functions such as `jsonb_exists()`. In migrations, write `?` as it is.
- Unquoted aliases become lowercase. `AS createdAt` becomes `createdat` and does not map to the property `createdAt`. Write `AS created_at`.
- `timestamptz` values are output in the session time zone. The library reads the offset and converts the value to the application time zone. It is a good idea to align the time zone in the connection settings (`timezone` in `config/database.php`).
- Including the offset in values written to `timestamptz` is recommended (`#[Format('Y-m-d H:i:sP')]`). Values without an offset are interpreted as times in the session time zone, and the point in time shifts if that differs from the application time zone.
- Receive generated IDs with `RETURNING`.
- Migrations are not wrapped in a transaction, so you can write `CREATE INDEX CONCURRENTLY` and `VACUUM`. If `CREATE INDEX CONCURRENTLY` fails, an INVALID index remains, so `DROP INDEX` it before running again.
- Building JSON: `json_build_object()`, `json_agg()`, `jsonb_build_object()`.

## MySQL

- **There is no `RETURNING`.** Receive generated IDs by executing `SELECT LAST_INSERT_ID()` with `fetchValueForWrite` after the INSERT (8. Coming from Eloquent).
- **The `TIMESTAMP` type is converted with the session time zone (`time_zone`) before being returned.** Align `timezone` in the connection settings with the application time zone. The `DATETIME` type is not converted.
- Even with `fetchIterator`, PDO uses buffered queries by default and reads the whole result into memory. The library does not handle switching to unbuffered queries (`PDO::MYSQL_ATTR_USE_BUFFERED_QUERY`).
- Negative values and values of 24 hours or more in the `TIME` type cannot be represented by `LocalTime`, so they throw exceptions. Receive them as `string`.
- When receiving `TINYINT(1)` as `bool`, values other than 0 and 1 throw exceptions.
- String comparison and LIKE follow the collation. With Laravel's default collation (`utf8mb4_unicode_ci`), case is not distinguished (`'a' = 'A'` is true; the same applies to MariaDB).
- Building JSON: `JSON_OBJECT()`, `JSON_ARRAYAGG()`.

## MariaDB

- Generated IDs can be received with `RETURNING`.
- Date-times are handled the same as in MySQL.
- The JSON type is an alias of `LONGTEXT`.
- Building JSON: `JSON_OBJECT()`, `JSON_ARRAYAGG()`.

## SQL Server

- **Add `PDO::SQLSRV_ATTR_FORMAT_DECIMALS => true` to the connection settings.** Without it, the driver returns DECIMAL and MONEY values below 1 as strings with the leading 0 omitted (`-0.25` as `'-.25'`, `0` as `'.00'`). `string` properties receive them in that form (`BcMath\Number` and `float` receive correct values).

  ```php
  // config/database.php
  'sqlsrv' => [
      'driver' => 'sqlsrv',
      // ...
      'options' => [
          PDO::SQLSRV_ATTR_FORMAT_DECIMALS => true,
      ],
  ],
  ```

- Receive generated IDs with `OUTPUT INSERTED.id`.
- **Write to `datetime` columns with 3 digits of fractional seconds (`#[Format('Y-m-d H:i:s.v')]`).** Strings with 6 digits of fractional seconds are not accepted. The default format (`Y-m-d H:i:s`) is accepted.
- For the 7 digits of fractional seconds of `datetime2`, the 7th digit is truncated for date-time classes. It is kept for brick/date-time types.
- Including the offset in values written to `datetimeoffset` is recommended (`#[Format('Y-m-d H:i:sP')]`). Values without an offset are interpreted as `+00:00`.
- The `decimal` type does not accept strings in exponent notation. The library binds floats without exponent notation. However, floats inside JSON can be in exponent notation (such as `1.0e+25`). To receive numbers inside JSON as `decimal`, use `BcMath\Number` (it becomes a string inside JSON).
- In LIKE, `[` is also a wildcard. `contains()` and the like also escape `[`.
- Placeholders are limited to 2,099 (the error message says "maximum 2100", but exactly 2,100 fails). When bulk inserting with `rows()`, split the rows.
- Identifiers can be quoted as `[order]`. This does not conflict with the template symbols.
- Building JSON: `FOR JSON PATH`.

## SQLite

- There are no date-time types. The stored string is returned as it is. The form `Y-m-d H:i:s` with optional 1 to 6 digits of fractional seconds is accepted (offsets are not accepted).
- Columns of the `NUMERIC` type store decimals as REAL (floating-point numbers). To keep DECIMAL values exact, store them as strings in `TEXT` columns.
- Generated IDs can be received with `RETURNING`.
- Building JSON: `json_object()`, `json_group_array()`.

## Date-time forms inside JSON

When database functions put date-times into JSON, the form differs by database. The library accepts all of them.

| Database | Example |
|---|---|
| PostgreSQL | `2026-12-10T10:00:00.5+09:00` |
| MySQL | `2026-12-10 10:00:00.000000` |
| MariaDB | `2026-12-10 10:00:00.500` |
| SQL Server | `2026-12-10T10:00:00.5000000+09:00` |
| SQLite | The stored string as it is |
