# 7. Deployment

English | [日本語](ja/07-deployment.md)

> [!NOTE]
> This English documentation is an AI translation (Claude Code) of the Japanese original and has not been reviewed by the author. If it differs from the [Japanese version](ja/07-deployment.md), the Japanese version is correct.

If you use auto-implemented DAOs, generate the implementation classes as part of the deployment in production.

## Steps

If your usual Laravel deployment runs `php artisan optimize`, that is enough. `optimize` also runs `explicit-sql:cache`.

```sh
php artisan optimize
```

To run it on its own:

```sh
php artisan explicit-sql:cache
```

The "Cache" section of `php artisan about` shows whether the generated files exist.

```
 Cache ..................................................
 Config ......................................... CACHED
 Events ......................................... CACHED
 Explicit SQL ................................... CACHED
 Routes ......................................... CACHED
 Views .......................................... CACHED
```

## Commands

| Command | Behavior |
|---|---|
| `explicit-sql:cache` | Finds all DAOs, generates their implementation classes, and writes out the scan result. Also run by `optimize` |
| `explicit-sql:clear` | Deletes the scan result, the generated classes, and the development environment's generated files. Also run by `optimize:clear` |

`explicit-sql:cache` does not connect to the database. It can be run where there is no database, such as when building a Docker image.

### When there are mistakes

If even one DAO has mistakes, `explicit-sql:cache` throws a `DaoGenerationException` with a message listing all the mistakes, and ends with exit code 1. In that case, existing generated files are not touched. A DAO with mistakes never reaches production. A directory listed in `scan_directories` that does not exist is also treated as a mistake.

```
 explicit-sql .............................................. FAIL

   ExplicitSql\Exceptions\DaoGenerationException

  Explicit SQL could not generate the DAO classes. Fix the following errors:
App\Dao\UserDao::find: Template syntax error on line 1: Unclosed tag. Expected "}}".
```

## Where generated files are placed

| Created by | Location | Contents |
|---|---|---|
| `explicit-sql:cache` | `bootstrap/cache/explicit-sql.php` (scan result)<br>`bootstrap/cache/explicit-sql/` (generated classes) | What production reads |
| Development environment boot | `storage/framework/explicit-sql/` | The scan result and the generated classes |

- This follows Laravel's conventions (`config:cache` uses `bootstrap/cache`, and compiled Blade views use `storage/framework`). Both are in the `.gitignore` of Laravel's skeleton.
- Even in setups that mount `storage/` as a volume at runtime, generated files created in `bootstrap/cache` when building the image are not hidden.
- The locations can be changed with `generated` in `config/explicit-sql.php`.

## How production and development are told apart

It is determined not by the environment name (`APP_ENV`) but by **whether the scan result file (`bootstrap/cache/explicit-sql.php`) exists**.

- If it exists: only that file and the generated classes are read. Changes to DAOs are not reflected. To reflect them, run `explicit-sql:cache` again.
- If it does not exist: DAOs are searched for at boot, and changed ones are generated in `storage/framework/explicit-sql/` (the development behavior).

If you run `php artisan optimize` in the development environment, you get the production behavior, and changes to DAOs are no longer reflected. Go back with `php artisan optimize:clear` or `php artisan explicit-sql:clear`.

## If you forget to generate

If you forget to run `explicit-sql:cache` in production, the behavior does not change (classes are generated at boot, as in development). However, there are the following problems:

- The first request writes the generated files, and every later request scans the directories and compares modification times. That makes requests slower.
- **On a read-only file system, generated files cannot be written.** In that case, resolving an auto-implemented DAO from the container throws an exception (`DaoGenerationException`) that tells you to run `explicit-sql:cache`. DAOs with only hand-written methods do not use generated files, so they keep working.

Check with `php artisan about` that it shows CACHED.

## When you update the library

The generated files record the version of the library that generated them.

- Development: when the library is updated, everything is regenerated.
- Production: if the version in the scan result differs from the installed library, resolving an auto-implemented DAO from the container throws an exception (`DaoGenerationException`) that tells you to run `explicit-sql:cache`, because old generated files could break the behavior.

If your steps run `php artisan optimize` after `composer install`, this problem does not occur.

## No exceptions at boot

Even with generation mistakes or a version mismatch, no exception is thrown when the application boots. It is thrown when that DAO is resolved from the container. This prevents a mistake in one DAO from breaking `php artisan migrate`, `explicit-sql:clear`, or even `explicit-sql:cache` itself.

As an exception, mistakes in the shape of the values in `config/explicit-sql.php` (a non-string in `scan_directories`, an empty location in `generated`, and so on) throw at boot.
