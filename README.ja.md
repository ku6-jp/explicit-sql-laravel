# Explicit SQL

[English](README.md) | 日本語

Laravel 用の、SQL を隠さないデータアクセスライブラリである。Eloquent の代わりに使う。

> **データベースがアプリケーションの本体である。したがって SQL は隠さない。**

Explicit SQL が明示的にするのは、**SQL の発行**である。SQL が発行されるのは、SQL を実行するメソッドを呼んだときだけであり、呼び出し箇所を見れば、どこで SQL が発行されるかがわかる。モデルのプロパティを読んだら裏で SQL が走る、ということは起きない。

一方で、SQL を安全に書くための補助は自動で行う。値は必ずバインドし、結果は型付きのクラスに変換する。DAO の実装クラスも、メソッドに書いた SQL から生成できる。

## 例

結果を受け取るクラス(データクラス)を、取得する行の形ごとに定義する。

```php
final class UserRow
{
    public readonly int $id;
    public readonly string $name;
    public readonly \DateTimeImmutable $createdAt;
}
```

DAO に、メソッドと SQL を並べる。抽象メソッドの実装は、ライブラリが生成する。

```php
use ExplicitSql\Attributes\{AutoImplement, Execute, FetchAll, FetchOne, Fragment};
use ExplicitSql\Dao;

#[AutoImplement]
abstract class UserDao extends Dao
{
    #[Fragment]
    protected const string VISIBLE = <<<'SQL'
        {{ identifier($alias) }}.deleted_at IS NULL
        SQL;

    #[FetchOne(UserRow::class, <<<'SQL'
        SELECT u.id, u.name, u.created_at
        FROM users u
        WHERE u.id = {{ $id }} AND {% include VISIBLE(alias: 'u') %}
        SQL)]
    abstract public function find(int $id): ?UserRow;

    /** @return list<UserRow> */
    #[FetchAll(UserRow::class, <<<'SQL'
        SELECT u.id, u.name, u.created_at
        FROM users u
        WHERE {% include VISIBLE(alias: 'u') %}
          {% if $name !== null %}
            AND u.name LIKE {{ contains($name) }}
          {% endif %}
        ORDER BY u.id
        SQL)]
    abstract public function search(?string $name = null): array;

    #[Execute(<<<'SQL'
        UPDATE users SET name = {{ $name }}, updated_at = CURRENT_TIMESTAMP WHERE id = {{ $id }}
        SQL)]
    abstract public function rename(int $id, string $name): int;
}
```

DAO は、コンテナから注入して使う。

```php
final class UserController
{
    public function __construct(private readonly UserDao $users) {}

    public function show(int $id): UserRow
    {
        return $this->users->find($id) ?? abort(404);
    }
}
```

テンプレートの変数(`$id`、`$name`)は、メソッドの引数から割り当てる。名前と型は、実装を生成するときに照合し、合わなければその時点でエラーになる。

## 特徴

- **SQL はすべて手書きする。** 単純な INSERT や主キーによる UPDATE も例外ではない。クエリビルダーはない。
- **テンプレートで、SQL を安全に組み立てる。** 値の埋め込み、条件分岐、IN 句の展開、LIKE のエスケープ、共通の条件(部品)の再利用ができる。値は必ずプレースホルダとバインド値になり、文字列として SQL に埋め込むことはない。
- **結果は型付きのクラスで受け取る。** 型の変換は、プロパティの型宣言で決まる。情報が失われる変換(`'12abc'` を int にするなど)は例外になる。
- **DAO の実装を生成する。** メソッドのアトリビュートに書いた SQL とメソッドの引数を照合し、誤りは実行する前に見つかる。手書きのメソッドと混ぜて書ける。
- **マイグレーションも SQL で書く。** 実行の仕組み(`php artisan migrate`)は Laravel のものを使う。
- **DB 固有の機能を妨げない。** `RETURNING`、ウィンドウ関数、JSON 型などをそのまま書ける。

## 動作環境

- PHP 8.6 以上
- Laravel 13 以上
- DB: PostgreSQL、MySQL、MariaDB、SQL Server、SQLite(Laravel が対応する DB)
- 日付だけ、時刻だけ、年月だけの値を扱う場合: [brick/date-time](https://github.com/brick/date-time) 0.10(任意)

## インストール

```sh
composer require explicit-sql/laravel
php artisan vendor:publish --tag=explicit-sql-config
```

サービスプロバイダは、パッケージの自動検出で登録される。続きは [導入](docs/guide/ja/01-getting-started.md) を参照する。

## ガイド

このリポジトリの main ブランチは開発版であり、README とガイドには未リリースの変更が含まれることがある。リリース版のドキュメントは、使っているバージョンのタグ(`v0.2.0` など)から参照する。

| ページ | 内容 |
|---|---|
| [1. 導入](docs/guide/ja/01-getting-started.md) | 設定と、最初の DAO |
| [2. SQL の実行](docs/guide/ja/02-executing-sql.md) | `SqlExecutor` のメソッド、手書きの DAO、トランザクション、接続 |
| [3. テンプレート](docs/guide/ja/03-templates.md) | テンプレートの構文 |
| [4. DAO の自動実装](docs/guide/ja/04-auto-implement.md) | アトリビュートで書く DAO と、生成時の検査 |
| [5. データクラスと型の変換](docs/guide/ja/05-data-classes.md) | 結果の受け取り方と、値の変換の規則 |
| [6. マイグレーション](docs/guide/ja/06-migrations.md) | SQL で書くマイグレーション |
| [7. デプロイ](docs/guide/ja/07-deployment.md) | 本番環境での生成物の作り方 |
| [8. Eloquent から移る](docs/guide/ja/08-from-eloquent.md) | Eloquent との違いと、よくある処理の書き方 |
| [9. DB ごとの注意](docs/guide/ja/09-databases.md) | PostgreSQL、MySQL、SQL Server などで気をつけること |

## 開発について

このライブラリのコードと文書の作成には、Claude Code(Anthropic の AI)を使用している。

- 仕様は作者が決め、決めた理由と採らなかった案とともに、[要件](docs/requirements.md)と[設計](docs/design.md)の文書に記録している。
- PostgreSQL、MySQL、MariaDB、SQL Server、SQLite での結合テストと、静的解析(Mago)を通している。
- 英語版のドキュメントは、日本語版を AI で翻訳したものである。作者が確認しているのは日本語版である。

## ライセンス

0BSD
