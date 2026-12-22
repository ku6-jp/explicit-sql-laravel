# Changelog

English | [日本語](CHANGELOG.ja.md)

> [!NOTE]
> This English document is an AI translation (Claude Code) of the Japanese original and has not been reviewed by the author. If it differs from the [Japanese version](CHANGELOG.ja.md), the Japanese version is correct.

All notable changes to this project are recorded here. The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and versions follow [Semantic Versioning](https://semver.org/). Before 1.0.0, even minor versions may contain incompatible changes.

## [Unreleased]

## [0.1.0] - 2026-12-23

Initial release.

### Added

- Executing SQL with `SqlExecutor` (`fetchOne`, `fetchAll`, `fetchValue`, `fetchColumn`, `fetchIterator`, `execute`, and the `ForWrite` version of each), and `render` for checking without executing.
- SQL templates: embedding values (always as bound values), LIKE escaping, expanding arrays (IN lists), expanding rows (bulk INSERT), conditional branches, choosing from candidates (`match`), fragments (`include`), and `verbatim`.
- Mapping results to data classes, and converting values by property type (date-times, brick/date-time types, BackedEnum, `BcMath\Number`, JSON, `DatabaseValue`, `#[Cast]`, `#[Embedded]` and more).
- Auto-implemented DAOs (`#[AutoImplement]`): implementation classes are generated from the SQL written in method attributes, and the names and types of template variables and arguments are checked at generation time. They can be declared with abstract classes or interfaces.
- Specifying the database connection per DAO with `#[Connection]`.
- Migrations written in SQL (`SqlMigration`, `explicit-sql:make-migration`).
- Building and deleting the generated files for production (`explicit-sql:cache`, `explicit-sql:clear`; also run by `optimize` / `optimize:clear`).
- Supported databases: PostgreSQL, MySQL, MariaDB, SQL Server, SQLite.

[Unreleased]: https://github.com/ku6-jp/explicit-sql-laravel/compare/v0.1.0...HEAD
[0.1.0]: https://github.com/ku6-jp/explicit-sql-laravel/releases/tag/v0.1.0
