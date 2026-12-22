# 1. 導入

[English](../01-getting-started.md) | 日本語

## インストール

```sh
composer require explicit-sql/laravel
```

サービスプロバイダ(`ExplicitSql\ExplicitSqlServiceProvider`)は、パッケージの自動検出で登録される。

日付だけ、時刻だけ、年月だけの値を扱う場合は、brick/date-time も入れる(任意)。

```sh
composer require brick/date-time:^0.10
```

## 設定

設定ファイルを公開する。

```sh
php artisan vendor:publish --tag=explicit-sql-config
```

`config/explicit-sql.php` ができる。DAO の自動実装を使う場合は、DAO を置くディレクトリを `scan_directories` に書く。既定値はなく、書かなければどこも探さない。

```php
return [
    'scan_directories' => [
        app_path('Dao'),
    ],

    // 生成物の置き場所。通常は変えなくてよい(7. デプロイ)
    'generated' => [
        'manifest' => base_path('bootstrap/cache/explicit-sql.php'),
        'classes' => base_path('bootstrap/cache/explicit-sql'),
        'development' => storage_path('framework/explicit-sql'),
    ],
];
```

- サブディレクトリも探す。複数のディレクトリを書ける。
- ディレクトリ名は自由である。`app/Dao` でなくてもよい。

DB の接続は、Laravel の `config/database.php` をそのまま使う。

## 最初の DAO

### 表を作る

マイグレーションも SQL で書ける(6. マイグレーション)。

```sh
php artisan explicit-sql:make-migration create_products
```

```php
<?php

use ExplicitSql\SqlMigration;

return new class extends SqlMigration
{
    protected const string SQL = <<<'SQL'
        CREATE TABLE products (
            id         bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
            name       text NOT NULL,
            price      integer,
            created_at timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP
        )
        SQL;
};
```

```sh
php artisan migrate
```

この例は PostgreSQL の SQL である。ほかの DB では、その DB の SQL で書く。

### データクラスを書く

結果の1行を受け取るクラスを書く。カラム名は、スネークケースからキャメルケースに変換してプロパティに対応させる(`created_at` → `createdAt`)。

```php
namespace App\Rows;

final class ProductRow
{
    public readonly int $id;
    public readonly string $name;
    public readonly ?int $price;
    public readonly \DateTimeImmutable $createdAt;
}
```

- 値はリフレクションで設定する。コンストラクタは呼ばない。
- プロパティの型で、値の変換が決まる(5. データクラスと型の変換)。

### DAO を書く

```php
namespace App\Dao;

use App\Rows\ProductRow;
use ExplicitSql\Attributes\{AutoImplement, FetchAll, FetchOne, FetchValueForWrite};
use ExplicitSql\Dao;

#[AutoImplement]
abstract class ProductDao extends Dao
{
    #[FetchOne(ProductRow::class, <<<'SQL'
        SELECT id, name, price, created_at FROM products WHERE id = {{ $id }}
        SQL)]
    abstract public function find(int $id): ?ProductRow;

    /** @return list<ProductRow> */
    #[FetchAll(ProductRow::class, <<<'SQL'
        SELECT id, name, price, created_at
        FROM products
        WHERE 1 = 1
          {% if $name !== null %}
            AND name LIKE {{ contains($name) }}
          {% endif %}
        ORDER BY id
        SQL)]
    abstract public function search(?string $name = null): array;

    #[FetchValueForWrite('int', <<<'SQL'
        INSERT INTO products (name, price) VALUES ({{ $name }}, {{ $price }}) RETURNING id
        SQL)]
    abstract public function create(string $name, ?int $price): int;
}
```

- `#[AutoImplement]` は、実装クラスを生成する目印である。抽象クラスは `ExplicitSql\Dao` を継承する。
- テンプレートは Nowdoc(`<<<'SQL'`)で書く。ダブルクォートやヒアドキュメント(`<<<SQL`)は、PHP が `$name` を展開してしまうため使わない(3. テンプレート)。
- テンプレートの `{{ $id }}` などは、同じ名前のメソッドの引数から値を受け取る。

### 使う

DAO は、コンテナから注入して使う。生成した実装クラスは、コンテナで元の型(`ProductDao`)に紐付けられている。

```php
use App\Dao\ProductDao;

final class ProductController
{
    public function __construct(private readonly ProductDao $products) {}

    public function index(Request $request): array
    {
        return $this->products->search($request->query('name'));
    }
}
```

開発環境では、DAO を書き換えると、次のリクエストで実装クラスが生成し直される。本番環境では、デプロイの手順で生成しておく(7. デプロイ)。

## 手書きの DAO

アトリビュートを使わず、`$this->sql` で SQL を実行するメソッドを書くこともできる(2. SQL の実行)。自動実装のメソッドと、同じクラスに混ぜて書ける。

```php
#[AutoImplement]
abstract class ProductDao extends Dao
{
    // 自動実装のメソッド(上と同じ)...

    /** @return list<ProductRow> */
    public function cheaperThan(int $price): array
    {
        return $this->sql->fetchAll(ProductRow::class, <<<'SQL'
            SELECT id, name, price, created_at FROM products WHERE price < {{ $price }} ORDER BY price
            SQL, ['price' => $price]);
    }
}
```

手書きのメソッドだけの DAO は、`#[AutoImplement]` を付けずに、`Dao` を継承した具象クラスとして書く。Laravel の通常の自動解決で注入される。

## 次に読むもの

- [2. SQL の実行](02-executing-sql.md)
- [3. テンプレート](03-templates.md)
- [8. Eloquent から移る](08-from-eloquent.md)(Eloquent を使ってきた場合)
