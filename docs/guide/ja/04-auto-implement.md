# 4. DAO の自動実装

[English](../04-auto-implement.md) | 日本語

メソッドのアトリビュートに SQL を書き、実装クラスをライブラリに生成させる方式である。テンプレートの変数には、同じ名前のメソッドの引数が割り当てられる。名前と型は生成時に照合するため、手書きの実装より多くの誤りを実行前に見つけられる。

## 書き方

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

- クラスに `#[AutoImplement]` を付け、`ExplicitSql\Dao` を継承する。
- 自動実装するメソッドは `abstract` で宣言し、実行のアトリビュートを付ける。
- 部品(`#[Fragment]` の定数)と手書きのメソッドも、同じクラスに書ける。
- 生成されるクラスの名前は、`ExplicitSql\Generated\` に元の完全修飾名を続けたものである(`ExplicitSql\Generated\App\Dao\UserDao`)。例外のスタックトレースなどに現れる。
- 生成したクラスは、コンテナで元の型(`UserDao`)に紐付けられる。コンテナから取得するたびに、新しいインスタンスを作る。

### アトリビュート

| アトリビュート | 実行するメソッド | 戻り値の型 |
|---|---|---|
| `#[FetchOne(クラス, SQL)]` | `fetchOne` | nullable の型(`?UserRow`) |
| `#[FetchAll(クラス, SQL)]` | `fetchAll` | `array` |
| `#[FetchValue(型, SQL)]` | `fetchValue` | アトリビュートの型を代入できる型 |
| `#[FetchColumn(型, SQL)]` | `fetchColumn` | `array` |
| `#[FetchIterator(クラス, SQL)]` | `fetchIterator` | `iterable` / `Traversable` / `Iterator` / `Generator` |
| `#[Execute(SQL)]` | `execute` | `int`(変更した行数)か `void` |

それぞれに `ForWrite` 版がある(`#[FetchOneForWrite]` など。2. SQL の実行)。

- 結果のクラスと型は、常にアトリビュートに書く。戻り値の型からは決めない。`@return` の PHPDoc も読まない。
- 戻り値の型をインターフェースにして、アトリビュートにはそれを実装したクラスを書くこともできる。
- `#[FetchValue('?int', ...)]` で戻り値が `int` のように、型が食い違っていると、生成時のエラーになる。

### インターフェースで宣言する

```php
#[AutoImplement]
interface UserQueries
{
    #[FetchOne(UserRow::class, 'SELECT id, name, email FROM users WHERE id = {{ $id }}')]
    public function find(int $id): ?UserRow;
}
```

生成するクラスは `Dao` を継承し、インターフェースを実装する。インターフェースにも部品(public の定数になる)を書ける。

インターフェースで宣言した場合は、次の制限がある。いずれかが必要な場合は、抽象クラスで宣言する。

| 制限 | 理由 | 抽象クラスなら |
|---|---|---|
| 手書きのメソッドを書けない | インターフェースのメソッドは本体を持てず、`$this->sql` も使えない | 自動実装のメソッドと同じクラスに書ける |
| 独自のコンストラクタを書けない | 同上 | 書ける(`Dao` のコンストラクタに必要な引数を渡す) |
| 自動実装するメソッドは public だけになる | インターフェースのメソッドは public に限られる | protected の abstract メソッドも自動実装でき、手書きのメソッドから内部で呼べる |
| 部品は public の定数になる | インターフェースの定数は public に限られる | protected にして、外から見えないようにできる |
| トレイトを使えない | PHP の制限 | トレイトで部品を共有できる |
| 走査の範囲外にあるとき、設定を見直す案内が出ない | インターフェースは `Dao` の子ではないため(下記「走査の範囲外」) | 開発環境で案内が出る |

複数のインターフェースで部品を共有するには、部品を親のインターフェースに書き、`extends` で受け継ぐ。

```php
interface SoftDeleteFragments
{
    #[Fragment]
    const string NOT_DELETED = '{{ identifier($alias) }}.deleted_at IS NULL';
}

#[AutoImplement]
interface UserQueries extends SoftDeleteFragments { /* ... */ }
```

### 中間の親クラス

`#[AutoImplement]` を付けないクラスは、生成の対象にならない(エラーにもならない)。共通の部品をまとめた中間の親クラスを書ける。

```php
abstract class AppDao extends Dao
{
    #[Fragment]
    protected const string NOT_DELETED = '{{ identifier($alias) }}.deleted_at IS NULL';
}

#[AutoImplement]
abstract class UserDao extends AppDao { /* ... */ }
```

## 生成時の検査

次の誤りは、実装クラスを生成するときに見つかる。

### 引数と変数の対応

- テンプレートが参照する変数に対応する引数がない。
- 引数がテンプレートで使われていない。

### 引数の型と使い方

引数の型が、テンプレートでの使い方に合うかを照合する。**宣言した型のすべての値が使い方に合わなければ、エラーになる**(「実行すると通るかもしれない」ものは許可しない)。

| テンプレートでの使い方 | 引数に求める型 |
|---|---|
| `{% if $x %}` | `bool` |
| `$x === null` / `$x !== null` | nullable の型 |
| `...$x` / `rows($x, ...)` | `array` |
| `contains($x)` など LIKE | `string` |
| `format($x, '書式')` | 日時の型(`DateTimeInterface` と brick/date-time の型) |
| `json($x)` | 配列、スカラー、バインドできるクラス、データクラス |
| `cast($x, 変換クラス)` | 型の宣言があればよい |
| `{% match $x %}` | case のラベルが整数なら `int`、文字列なら `string` |
| `$x->prop` | 宣言した型に、そのプロパティが宣言されている |
| `$x['key']` | `array`(要素から先は照合しない) |
| `{{ $x }}` | バインドできる型(3. テンプレートの「値の変換」) |

- 型の宣言のない引数は、エラーになる。`mixed` や `object` も、使い方に合わないためエラーになる。
- `{% if $x !== null %}` の内側では、`$x` を null を除いた型として照合する。「null は条件なし」の書き方が、`?string` の引数でそのまま書ける。

```php
#[FetchAll(UserRow::class, <<<'SQL'
    SELECT id, name, email FROM users
    WHERE 1 = 1
      {% if $name !== null %} AND name LIKE {{ contains($name) }} {% endif %}
    SQL)]
abstract public function search(?string $name = null): array;   // 通る
```

### 宣言の誤り

- 実行のアトリビュートのない abstract メソッドがある。
- 実行のアトリビュートが付いているのに、本体がある。
- 実行のアトリビュートが2つ以上ある。
- static メソッド、参照渡しの引数(`&$x`)、可変長引数(`...$ids`)。配列は `array $ids` で受け取る。
- `#[AutoImplement]` を具象クラスに付けた。抽象クラスが `Dao` を継承していない。
- 引数の既定値が定数式でない(`new Foo()` など)。スカラー、null、配列、enum の case、定数は使える。
- テンプレートの構文の誤り、部品が見つからない、データクラスの定義の誤り。

1つの DAO の誤りは、すべてまとめて1つの `DaoDefinitionException` になる。メッセージには `App\Dao\UserDao::find: ...` の形で1行ずつ並ぶ。

## いつ生成されるか

| 環境 | 生成する時点 |
|---|---|
| 開発環境 | アプリケーションの起動時。変更された DAO だけを生成し直す |
| 本番環境 | デプロイ時の `php artisan explicit-sql:cache`(または `php artisan optimize`) |

どちらの動作になるかは、環境名ではなく、**走査結果のファイル(`bootstrap/cache/explicit-sql.php`)があるかどうか**で決まる。Laravel の `route:cache` と同じ方式である。詳しくは 7. デプロイ。

### 開発環境

- 起動時に `scan_directories` のディレクトリを探し、`#[AutoImplement]` を付けたクラスとインターフェースの実装を、`storage/framework/explicit-sql/` に生成する。
- 2回目以降の起動では、DAO と、DAO が参照するファイル(親クラス、トレイト、インターフェース、引数の型のクラス、データクラス、変換クラスなど)の更新日時を比べ、変わったものだけを生成し直す。
- `vendor/` のクラスは比べない。Composer で入れたパッケージのクラスを変えた場合は、`php artisan explicit-sql:clear` で生成物を消す。
- 探すディレクトリにあっても、オートローダーで読み込めないクラス(PSR-4 の規則に合わない置き場所など)は読み飛ばす。

### 誤りが報告される時点

**アプリケーションの起動時には例外を投げない。** 誤りのある DAO は、コンテナから取得したときに例外を投げる。1つの DAO の誤りで、アプリケーション全体や `php artisan migrate` などのコマンドまで動かなくなることを避けるためである。誤りのない DAO は、そのまま使える。

### 走査の範囲外

`scan_directories` の外にある DAO や、設定を書き忘れた場合、その DAO を要求すると、走査の設定を見直すよう案内する例外(`DaoGenerationException`)になる。この案内は、開発環境で、抽象クラスで宣言した DAO の場合だけである。本番環境とインターフェースの場合は、Laravel のエラー(`Target [...] is not instantiable`)になる。

## 生成されたコード

生成されたクラスは、`storage/framework/explicit-sql/`(開発環境)か `bootstrap/cache/explicit-sql/`(本番環境)にある。中には、テンプレートの解析結果(配列の定数)と、元のテンプレートの文字列が書かれている。実行時にはテンプレートを解析せず、埋め込んだ解析結果を使う。値の展開は、手書きの実装と同じ処理で行う。

生成されたファイルは編集しない。
