# 8. Eloquent から移る

[English](../08-from-eloquent.md) | 日本語

Eloquent やクエリビルダーに慣れていると、戸惑う点が多いはずである。このページでは、違いとその理由、よくある処理の書き方を示す。

## 考え方の違い

Eloquent では、モデルのプロパティを読んだりメソッドを呼んだりすると、裏で SQL が発行される。どの時点で何本の SQL が発行されるかは、コードから読み取りにくい。

Explicit SQL では、**SQL が発行されるのは、SQL を実行するメソッドを呼んだときだけ**である。中小規模の Web アプリケーションでは、データベースがアプリケーションの本体であり、SQL はプログラマが注意を払って明示的に書くべきもの、と考えている。

| Eloquent | Explicit SQL |
|---|---|
| モデル(テーブルに対応するクラス)が SQL を発行する | データクラスは値を持つだけ。SQL を発行するのは DAO |
| クエリビルダーで SQL を組み立てる | SQL を手書きする |
| `save()` で INSERT / UPDATE を自動で組み立てる | INSERT / UPDATE も手書きする |
| リレーション、遅延ロード、Eager Loading | ない。JOIN や JSON で受け取るか、呼び出し側で組み立てる |
| スコープ | 部品(`#[Fragment]`) |
| キャスト | プロパティの型による変換、`DatabaseValue`、`#[Cast]` |
| `paginate()` | ない。2つの SQL の結果から組み立てる |

## モデルではなく、行の形ごとのクラス

テーブルに対応するクラスはない。**取得する行の形ごとに**データクラスを定義する。一覧画面用、詳細画面用、CSV 出力用でカラムが違えば、別のクラスにする。

```php
final class UserListRow      // 一覧
{
    public readonly int $id;
    public readonly string $name;
}

final class UserDetailRow    // 詳細(部署名を JOIN する)
{
    public readonly int $id;
    public readonly string $name;
    public readonly string $email;
    public readonly string $departmentName;
}
```

クラスの数は増えるが、持つデータが違えばクラスも違うものにする、と割り切っている。結果として、各画面が何のカラムを使っているかが、型から読み取れる。

## INSERT と UPDATE も手書きする

`$user->save()` に当たるものはない。単純な INSERT や主キーによる UPDATE も、SQL で書く。カラムを変えたときの手間は増えるが、変更の影響を SQL として確かめられることを重視している。

```php
#[Execute(<<<'SQL'
    UPDATE users SET name = {{ $user->name }}, email = {{ $user->email }}, updated_at = CURRENT_TIMESTAMP
    WHERE id = {{ $user->id }}
    SQL)]
abstract public function update(UserRow $user): int;
```

変更の追跡や自動保存の仕組みもない。データクラスのプロパティを書き換えても、DB は変わらない。書き込みの SQL を実行したときだけ、書き込まれる。

## INSERT で生成された ID を受け取る

**ID を取得するための専用の機能(`PDO::lastInsertId()` を呼ぶメソッドなど)はない。** DB の機能を使って、SQL で受け取る。書き込み用の接続で実行するため、`ForWrite` 版を使う。

### PostgreSQL、SQLite、MariaDB(RETURNING)

```php
#[FetchValueForWrite('int', <<<'SQL'
    INSERT INTO users (name, email) VALUES ({{ $name }}, {{ $email }}) RETURNING id
    SQL)]
abstract public function create(string $name, string $email): int;
```

行全体を受け取ることもできる。

```php
#[FetchOneForWrite(UserRow::class, <<<'SQL'
    INSERT INTO users (name, email) VALUES ({{ $name }}, {{ $email }})
    RETURNING id, name, email, created_at
    SQL)]
abstract public function create(string $name, string $email): ?UserRow;
```

### SQL Server(OUTPUT)

```php
#[FetchValueForWrite('int', <<<'SQL'
    INSERT INTO users (name, email) OUTPUT INSERTED.id VALUES ({{ $name }}, {{ $email }})
    SQL)]
abstract public function create(string $name, string $email): int;
```

### MySQL(LAST_INSERT_ID)

MySQL には `RETURNING` がない。INSERT を実行した後、`LAST_INSERT_ID()` を実行する。1メソッド1SQL なので、メソッドは2つになる。

```php
#[Execute('INSERT INTO users (name, email) VALUES ({{ $name }}, {{ $email }})')]
abstract public function create(string $name, string $email): void;

#[FetchValueForWrite('int', 'SELECT LAST_INSERT_ID()')]
abstract public function lastInsertId(): int;
```

```php
$this->users->create($name, $email);
$id = $this->users->lastInsertId();
```

**`LAST_INSERT_ID()` は、INSERT と同じ接続(DB のセッション)で実行しなければならない。** 別の接続では、その接続で最後に INSERT した値(多くは 0)が返る。`ForWrite` 版を使えば、INSERT(`execute` は常に書き込み用の接続を使う)と同じ書き込み用の接続で実行される。読み込み用の接続(`fetchValue`)で実行すると、read / write を分けている環境では誤った値になる。

## リレーションはない

親子関係を組み立てる機能はない。多くの場面は、次のどれかで足りる。

### JOIN した平坦な行で受け取る

「親のカラムの一部を持つ子の一覧」で足りることが多い。

```sql
SELECT o.id, o.ordered_at, c.name AS customer_name
FROM orders o JOIN customers c ON c.id = o.customer_id
```

### DB で JSON に組み立てて受け取る

```php
final class OrderRow
{
    public readonly int $id;

    /** @var list<OrderLineRow> */
    #[JsonListOf(OrderLineRow::class)]
    public readonly array $lines;
}
```

```sql
SELECT o.id,
       (SELECT COALESCE(json_agg(json_build_object('product_id', l.product_id, 'quantity', l.quantity)), '[]')
        FROM order_lines l WHERE l.order_id = o.id) AS lines
FROM orders o
```

(PostgreSQL の例。DB ごとの JSON の関数は 9. DB ごとの注意)

### 2つの SQL を実行して、呼び出し側で組み立てる

```php
$orders = $this->orders->recent();
$lines = $this->orderLines->forOrders(array_map(fn(OrderRow $o) => $o->id, $orders));   // WHERE order_id IN ({{ ...$ids }})
$linesByOrder = [];
foreach ($lines as $line) {
    $linesByOrder[$line->orderId][] = $line;
}
```

N+1 問題は、呼び出し側の責任になる。ただし、ループの中で DAO を呼べば、SQL の発行がコードの上に現れる。遅延ロードのように、気づかないうちに N+1 になることはない。

## ページネーション

`paginate()` に当たる機能はない。データを取得する SQL と、件数を数える SQL を書き、1つ上のレイヤーで Laravel の `LengthAwarePaginator` を組み立てる。共通の条件は部品にする。

```php
#[AutoImplement]
abstract class ProductDao extends Dao
{
    #[Fragment]
    protected const string FILTER = <<<'SQL'
        WHERE 1 = 1
          {% if $name !== null %} AND name LIKE {{ contains($name) }} {% endif %}
        SQL;

    /** @return list<ProductRow> */
    #[FetchAll(ProductRow::class, <<<'SQL'
        SELECT id, name, price FROM products
        {% include FILTER(name: $name) %}
        ORDER BY id LIMIT {{ $limit }} OFFSET {{ $offset }}
        SQL)]
    abstract public function search(?string $name, int $limit, int $offset): array;

    #[FetchValue('int', <<<'SQL'
        SELECT COUNT(*) FROM products {% include FILTER(name: $name) %}
        SQL)]
    abstract public function count(?string $name): int;
}
```

```php
use Illuminate\Pagination\LengthAwarePaginator;

$perPage = 20;
$page = max(1, (int) $request->query('page', '1'));
$name = $request->query('name');

$paginator = new LengthAwarePaginator(
    $this->products->search($name, $perPage, ($page - 1) * $perPage),
    $this->products->count($name),
    $perPage,
    $page,
    ['path' => $request->url(), 'query' => $request->query()],
);
```

ウィンドウ関数で、1回の SQL で件数も受け取る方法もある。

```sql
SELECT id, name, price, COUNT(*) OVER () AS total
FROM products
WHERE ...
ORDER BY id LIMIT {{ $limit }} OFFSET {{ $offset }}
```

(データクラスに `public readonly int $total;` を持たせる。0行のときは件数も取れないため、ページの範囲外の扱いに注意する)

ライブラリが利用者の SQL を包んで件数の SQL や LIMIT 句を作ると、実行される SQL がテンプレートと異なることになる。また、適した書き方は DB や要件によって違う。そのため、ページネーションは利用者が書く。

## 一括 INSERT

`rows()` で、複数の行を1つの INSERT にする(3. テンプレート)。

```php
/** @param list<UserRow> $users */
#[Execute(<<<'SQL'
    INSERT INTO users (id, name, email) VALUES {{ rows($users, 'id', 'name', 'email') }}
    SQL)]
abstract public function insertMany(array $users): int;
```

- **空の配列は例外になる。** 呼び出し側で `if ($users !== [])` と確かめる。
- プレースホルダの数には、DB ごとの上限がある(SQL Server は 2,099 個まで、PostgreSQL、MySQL、MariaDB は 65,535 個まで)。1行の項目の数 × 行の数が上限を超えないように、`array_chunk()` で分ける。SQL Server で3項目なら、1回に 699 行までである。

## トランザクション

DAO より1つ上のレイヤーで、Laravel の `transaction()` を使う(2. SQL の実行)。**`#[Connection]` を指定した DAO は、既定の接続のトランザクションに含まれない。**

## テスト

テストのための機能(配列のデータで INSERT する、結果を配列で受け取るなど)は、ライブラリにはない。次のどちらかを選ぶ。

- **Laravel の機能を使う。** データの準備には `DB::table('users')->insert([...])`、確かめるには `assertDatabaseHas()` / `assertDatabaseCount()` を使う。テストのコードでクエリビルダーを使っても、アプリケーションの品質には影響しない。「SQL を明示的に書く」のは、アプリケーションのコードの話である。
- **テスト用の DAO を作る。** プロジェクトからクエリビルダーを締め出したい場合は、テストのディレクトリに、データを準備するための DAO を書く。

テンプレートの組み立てだけを確かめたい場合は、`render()` で SQL とバインド値を得られる(2. SQL の実行)。

`RefreshDatabase` は、このライブラリのマイグレーションでもそのまま動く(6. マイグレーション)。

## 日付のカラム

`date` のカラムは、brick/date-time の `LocalDate` で受け取ることを勧める。`DateTimeImmutable` などの日時のクラスで受け取る場合は、`#[Format('Y-m-d')]` が必須である(5. データクラスと型の変換)。Eloquent の `date` キャストのように、時刻を 0 時で埋めた日時として扱うことは、暗黙にはしない。

## ほかにないもの

| Eloquent の機能 | 代わり |
|---|---|
| `firstOrFail()` | `$dao->find($id) ?? throw new ...` |
| `chunk()` / `lazy()` | `fetchIterator`、キーセット方式(2. SQL の実行) |
| ソフトデリート | 部品で `deleted_at IS NULL` を共有する。条件の書き忘れを DB の側で防ぐ場合は、`deleted_at IS NULL` で絞り込んだビューを作り、通常はビューから読む |
| タイムスタンプの自動更新 | SQL に `updated_at = CURRENT_TIMESTAMP` と書く |
| モデルのイベント、オブザーバー | サービスのレイヤーで処理する。SQL の実行は Laravel の `QueryExecuted` イベントで捕まえられる |
| アクセサ / ミューテタ | 値オブジェクト(`DatabaseValue`)、プロパティフック |
