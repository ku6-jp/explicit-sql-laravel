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
- 定数がない、private である、文字列でも配列でもない、空白だけである場合は、実行時に `MigrationDefinitionException` になる。
- 接続を指定する場合は、Laravel と同じく `protected $connection = 'analytics';` と書く。

```sh
php artisan migrate
```

## 複数の文を書く

複数の文を書く場合は、定数 `SQL` を文字列の配列にする。要素を先頭から順に、1つずつ DB に送る。テーブルの定義とインデックスの作成を、1つのファイルにまとめて書ける。

```php
return new class extends SqlMigration
{
    protected const array SQL = [
        <<<'SQL'
            CREATE TABLE posts (
                id      bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
                user_id bigint NOT NULL
            )
            SQL,
        <<<'SQL'
            CREATE INDEX posts_user_id ON posts (user_id)
            SQL,
    ];
};
```

- **文字列1つ(配列の要素1つ)には、SQL を1文だけ書く。** ライブラリでは検査しない(規約である)。1つの文字列に2文以上を書いても実行されるが、途中で失敗したときにどこまで実行されたかが DB によって異なる。
- 配列は list(キーが 0 から順の整数)に限る。空の配列、文字列でない要素、空白だけの要素は `MigrationDefinitionException` になる。誤りは実行を始める前に検査するため、前の要素だけが実行されることはない。
- **途中の要素で失敗すると、それより前の要素は巻き戻らない**(トランザクションで包まない既定の場合)。そのマイグレーションは実行履歴に記録されないため、もう一度 `migrate` すると、先頭の要素から実行し直して失敗する。DB を手で直してから再実行する。巻き戻したい場合は、下記の `$withinTransaction` を指定する。
- SQL は prepare せずに、書いたとおりに DB に送る(Laravel の `unprepared()`)。そのため、PostgreSQL の jsonb の `?` 演算子を `??` と書く必要はない(テンプレートとは異なる)。

## トランザクション

Laravel は、PostgreSQL と SQL Server では、マイグレーションを1つずつトランザクションで包む。このライブラリのマイグレーションは、既定ではトランザクションで包まずに実行する。そのため、トランザクションの中では実行できない文を、そのまま書ける。

```php
return new class extends SqlMigration
{
    protected const string SQL = <<<'SQL'
        CREATE INDEX CONCURRENTLY users_email ON users (email)
        SQL;
};
```

- PostgreSQL の `CREATE INDEX CONCURRENTLY` が途中で失敗すると、使えない状態(INVALID)のインデックスが残る。もう一度実行する前に、`DROP INDEX` する(PostgreSQL の仕様)。

### 包む場合

配列で書いた複数の文を、途中で失敗したときにまとめて巻き戻したい場合は、Laravel のマイグレーションの `$withinTransaction` を true にする。

```php
return new class extends SqlMigration
{
    public $withinTransaction = true;

    protected const array SQL = [
        // ...
    ];
};
```

- **効くのは、PostgreSQL と SQL Server だけである。** MySQL、MariaDB、SQLite では、指定しても Laravel がトランザクションで包まないため、前の文は残る(MySQL と MariaDB は、DDL を実行すると暗黙にコミットするため、包んでも DDL は巻き戻らない)。
- 包んだマイグレーションには、`CREATE INDEX CONCURRENTLY` などのトランザクションの中で実行できない文は書けない。別のマイグレーションに分ける。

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
