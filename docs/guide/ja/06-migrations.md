# 6. マイグレーション

[English](../06-migrations.md) | 日本語

DDL も SQL で書く。実行の仕組み(`php artisan migrate`、実行履歴の `migrations` テーブル、テストの `RefreshDatabase`)は、Laravel のものをそのまま使う。ライブラリが提供するのは、マイグレーションの中身を SQL で書く手段だけである。

## ファイルを作る

```sh
php artisan explicit-sql:make-migration create_users
```

`database/migrations/2026_12_21_000000_create_users.php` のようなファイルができる。名前の扱いと日時の規則は、Laravel の `make:migration` と同じである。オプションは `--path` と `--realpath` だけで、意味は `make:migration` と同じである。

## 書き方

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

- SQL は、クラス定数 `SQL` に Nowdoc で書く。定数には変数を書けないため、実行時の値が DDL に入らない。
- 定数がない、private である、文字列でない、空白だけである場合は、実行時に `MigrationDefinitionException` になる。
- 接続を指定する場合は、Laravel と同じく `protected $connection = 'analytics';` と書く。

```sh
php artisan migrate
```

## 1ファイル1文

**1つのマイグレーションには、SQL を1文だけ書く。** ライブラリでは検査しない(規約である)。

- SQL は prepare せずに、書いたとおりに DB に送る(Laravel の `unprepared()`)。そのため、2文以上を書いても実行されるが、途中で失敗したときの状態がわかりにくくなる。
- 1文であれば、それだけで原子的に実行される。MySQL のように DDL をトランザクションで巻き戻せない DB でも、失敗したときの状態がファイルの単位で明確になる。
- prepare しないため、PostgreSQL の jsonb の `?` 演算子を `??` と書く必要はない(テンプレートとは異なる)。

## トランザクションで包まない

Laravel は、PostgreSQL と SQL Server では、マイグレーションを1つずつトランザクションで包む。このライブラリのマイグレーションは、トランザクションで包まずに実行する。そのため、トランザクションの中では実行できない文を、そのまま書ける。

```php
return new class extends SqlMigration
{
    protected const string SQL = <<<'SQL'
        CREATE INDEX CONCURRENTLY users_email ON users (email)
        SQL;
};
```

- PostgreSQL の `CREATE INDEX CONCURRENTLY` が途中で失敗すると、使えない状態(INVALID)のインデックスが残る。もう一度実行する前に、`DROP INDEX` する(PostgreSQL の仕様)。
- 複数の文を1つのトランザクションで実行したい場合や、`SET lock_timeout` などの設定と DDL を組み合わせたい場合は、このライブラリのマイグレーションでは書けない。Laravel 標準のマイグレーションを併用する(同じ仕組みで動くため、混ぜて使える)。

## ロールバックはない

マイグレーションは前に進めるだけである。戻す場合は、戻すためのマイグレーションを新しく書く。

| コマンド | 動作 |
|---|---|
| `migrate:rollback` | 例外(`RollbackNotSupportedException`) |
| `migrate:reset` | 例外 |
| `migrate:refresh` | 例外 |
| `migrate:fresh` | 動く(すべての表を消して作り直すため) |
| テストの `RefreshDatabase` | 動く |

- **開発中に `migrate:refresh` を使っていた場合は、`migrate:fresh` を使う。**
- 例外で止まるため、実行履歴の記録は消えない。何もせずに記録だけ消えて、次の `migrate` で同じ DDL が再実行されて失敗する、ということは起きない。
- Laravel 標準のマイグレーション(`down()` を持つもの)と同じバッチに混ざっている場合、ロールバックは新しいものから順に戻すため、途中まで戻ってから例外で止まることがある。

## クエリログと pretend

`unprepared()` も Laravel の共通の処理を通るため、クエリログ、`QueryExecuted` イベント、`php artisan migrate --pretend` はそのまま動く。
