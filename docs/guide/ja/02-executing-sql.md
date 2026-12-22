# 2. SQL の実行

[English](../02-executing-sql.md) | 日本語

SQL を実行するのは `ExplicitSql\SqlExecutor` である。DAO の中では `$this->sql` として使う。DAO の自動実装も、生成したコードからこのクラスを使う。

## メソッド

メソッドは、SQL の種類ではなく、**返す結果の形**で分ける。

| メソッド | 返すもの | 結果が合わないとき |
|---|---|---|
| `fetchOne($class, $sql, $params)` | 1行をデータクラスにしたもの。0行なら null | 2行以上なら例外 |
| `fetchAll($class, $sql, $params)` | 全行をデータクラスにした list | |
| `fetchValue($type, $sql, $params)` | 1行1カラムの値 | 2行以上、2カラム以上なら例外。0行は下記 |
| `fetchColumn($type, $sql, $params)` | 1カラムの値の list | 2カラム以上なら例外 |
| `fetchIterator($class, $sql, $params)` | 1行ずつデータクラスにするジェネレータ | |
| `execute($sql, $params)` | 変更した行数 | |

```php
$user  = $this->sql->fetchOne(UserRow::class, 'SELECT id, name FROM users WHERE id = {{ $id }}', ['id' => $id]);
$count = $this->sql->fetchValue('int', 'SELECT COUNT(*) FROM users');
$max   = $this->sql->fetchValue('?int', 'SELECT MAX(price) FROM products');
$ids   = $this->sql->fetchColumn('int', 'SELECT id FROM users ORDER BY id');
$rows  = $this->sql->execute('DELETE FROM sessions WHERE expires_at < {{ $now }}', ['now' => $now]);
```

### fetchOne

- 0行なら null を返す。0行で例外を投げるメソッド(`firstOrFail` に当たるもの)はない。必要なら `?? throw ...` と書く。
- 2行以上なら例外になる。先頭の1行だけが欲しい場合は、SQL に `LIMIT 1` などを書く。

### fetchValue と fetchColumn の型

結果の型は、文字列で必ず書く。PHP の型の宣言と同じ書き方ができる(`'int'`、`'?int'`、`'int|null'`、`\DateTimeImmutable::class`、`'?' . \DateTimeImmutable::class` など)。

- `fetchValue` は、0行の場合と値が NULL の場合、型が nullable なら null を返し、そうでなければ例外を投げる。`MAX()` などは `'?int'` を指定する。
- nullable の型では、null が「行がない」のか「値が NULL」なのかを区別できない。区別したい場合は `fetchOne` を使う。
- 静的解析では、`fetchValue` と `fetchColumn` の戻り値は `mixed` になる(型を文字列で渡すため)。型を付けたい場合は、DAO の自動実装を使う。戻り値の型を宣言でき、生成時に照合される。

### fetchIterator

全行のデータクラスを同時にメモリに持たずに済ませるためのメソッドである。

```php
foreach ($this->sql->fetchIterator(OrderRow::class, 'SELECT ... FROM orders ORDER BY id') as $order) {
    // 1行ずつ処理する
}
```

- SQL は、メソッドを呼んだ時点で実行する(ジェネレータを回し始めた時点ではない)。
- 1回しか回せない。
- **DB のドライバは、結果全体をメモリに読み込む場合がある**(MySQL の PDO は、既定でバッファありのクエリになる)。減らせるのは、主にデータクラスのオブジェクトのメモリである。Laravel の `cursor()` にも同じ限界がある。
- 本当に大量のデータを扱う場合は、キーセット方式で分けて取得する。

  ```php
  $lastId = 0;
  do {
      $orders = $this->orders->after($lastId, 1000);   // WHERE id > {{ $lastId }} ORDER BY id LIMIT {{ $limit }}
      foreach ($orders as $order) {
          // ...
      }
      $lastId = $orders === [] ? $lastId : end($orders)->id;
  } while (count($orders) === 1000);
  ```

### execute

行を返さない SQL を実行し、変更した行数を返す。常に書き込み用の接続を使う。

## 書き込み用の接続(ForWrite)

Laravel の read / write の設定で接続を分けている場合、`fetch` 系のメソッドは読み込み用の接続(レプリカ)を使う。次の SQL は、書き込み用の接続で実行しなければならない。

- `INSERT ... RETURNING` など、書き込みと同時に結果を返す SQL
- `SELECT ... FOR UPDATE`

そのため、各メソッドに `ForWrite` 版がある(`fetchOneForWrite`、`fetchAllForWrite`、`fetchValueForWrite`、`fetchColumnForWrite`、`fetchIteratorForWrite`)。

```php
$id = $this->sql->fetchValueForWrite('int', <<<'SQL'
    INSERT INTO users (name) VALUES ({{ $name }}) RETURNING id
    SQL, ['name' => $name]);
```

ForWrite 版は、実行した後に、書き込みがあったことを Laravel の接続に知らせる。`sticky` の設定がある場合、同じリクエストのその後の読み込みは、書き込み用の接続で行われる。

**read / write の接続を分けていない場合も、書き込みを伴う SQL と `SELECT ... FOR UPDATE` には、ForWrite 版を使う。**

- 後から接続を分けても、コードを変えずに正しく動く。
- 接続を分けていなければ、ForWrite のない版(`fetchValue` など)でも `INSERT ... RETURNING` は実行できてしまう。しかし、そう書くことは勧めない。ForWrite 版があるのに、ないほうで書き込んでいると、読む人が意図を取り違える。
- ライブラリは SQL を解析しないため、この使い分けは検査しない。

## パラメータ

手書きの実装では、パラメータを連想配列で渡す。キーはテンプレートの変数名(`$` を除いたもの)である。

```php
$this->sql->fetchAll(UserRow::class, <<<'SQL'
    SELECT id, name FROM users WHERE status = {{ $status }} LIMIT {{ $limit }}
    SQL, ['status' => $status, 'limit' => $limit]);
```

名前を2回書く手間は、PHP の `compact()` で減らせる。

```php
$this->sql->fetchAll(UserRow::class, '...', compact('status', 'limit'));
```

パラメータは、実行時に厳格に検査する。

- テンプレートが参照する変数が配列にない場合は、例外になる。値が null であることと、キーがないことは区別する。
- 配列に渡したパラメータが、テンプレートで1度も使われない場合も、例外になる。
- 検査は、テンプレート全体を対象にする。実行されなかった `{% if %}` の分岐の中の参照も、配列になければ例外になる。テストで通らなかった分岐の書き間違いも見つかる。

存在しない変数を「偽」とみなすと、`WHERE` の条件が消えて全件を対象にした SQL が黙って実行されうるため、このように厳しくしている。

手書きの実装では、パラメータの名前と型を静的に検査する手段はない。型の安全性を重視する場合は、DAO の自動実装を使う(4. DAO の自動実装)。

## SQL を実行せずに確かめる(render)

テンプレートを、SQL とバインド値に変換した結果を得る。DB には接続しない。テンプレートの単体テストやデバッグに使う。

```php
$rendered = $this->sql->render('SELECT * FROM users WHERE id IN ({{ ...$ids }})', ['ids' => [1, 2]]);
$rendered->sql;       // 'SELECT * FROM users WHERE id IN (?, ?)'
$rendered->bindings;  // [1, 2]
```

バインド値は、型の変換(日時の書式など)を済ませた後の、実際に DB に渡す値である。

## 手書きの DAO

`ExplicitSql\Dao` を継承し、`$this->sql` を使うメソッドを書く。

```php
use ExplicitSql\Dao;

final class ReportDao extends Dao
{
    /** @return list<SalesRow> */
    public function monthlySales(\Brick\DateTime\YearMonth $month): array
    {
        return $this->sql->fetchAll(SalesRow::class, <<<'SQL'
            SELECT product_id, SUM(amount) AS total
            FROM sales
            WHERE sold_month = {{ $month }}
            GROUP BY product_id
            SQL, ['month' => $month]);
    }
}
```

- `Dao` のコンストラクタは `SqlExecutor` を受け取る。DAO を Laravel のコンテナから取得すれば、既定の接続の `SqlExecutor` が注入される。
- 独自のコンストラクタを書く場合は、`parent::__construct($sql)` を呼ぶ。
- メソッドの名前や形は自由である。ライブラリはメソッドの名前に依存しない。
- 想定する使い方は「1メソッド1SQL」である(ライブラリでは強制しない)。

コンテナを使わない場面では、`new SqlExecutor($connection, $databaseManager, $timezone)` で作れる(Laravel の接続、`DatabaseManager`、アプリケーションのタイムゾーン)。

## DB の接続を指定する

既定の接続以外を使う DAO には、`#[Connection]` を付ける。名前は `config/database.php` の接続名である。

```php
use ExplicitSql\Attributes\Connection;

#[Connection('analytics')]
final class EventDao extends Dao
{
    // ...
}
```

- 手書きの DAO、自動実装の DAO、インターフェースで宣言した DAO のいずれにも使える。
- 親クラスとインターフェースに付けたものも読む。異なる接続名が2つ以上見つかった場合は、例外(`DaoDefinitionException`)になる。
- Laravel の `Illuminate\Database\Connection` と名前が同じである。同じファイルで両方を使う場合は、`use ... as ...` で別名を付ける。

## トランザクション

ライブラリにはトランザクションの機能がない。DAO より1つ上のレイヤー(サービスなど)で、Laravel の接続の `transaction()` を使う。入れ子(セーブポイント)、デッドロック時のやり直し、`afterCommit` もそのまま使える。

```php
final class OrderService
{
    public function __construct(
        private readonly \Illuminate\Database\ConnectionInterface $db,
        private readonly OrderDao $orders,
        private readonly StockDao $stocks,
    ) {}

    public function place(Order $order): int
    {
        return $this->db->transaction(function () use ($order): int {
            $this->stocks->reserve($order->productId, $order->quantity);

            return $this->orders->create($order);
        });
    }
}
```

**`#[Connection]` を指定した DAO は、既定の接続のトランザクションに含まれない。** 既定の接続で `transaction()` を始めても、`#[Connection('analytics')]` の DAO の SQL はトランザクションの外で実行される。その DAO と同じ接続で、トランザクションを始める。

## Laravel の機能との関係

SQL は、Laravel の接続の `select()` / `cursor()` / `affectingStatement()` で実行する。そのため、次の機能がそのまま動く。

- クエリログ(`DB::enableQueryLog()`)、`DB::listen()`、`QueryExecuted` イベント(Telescope、Debugbar、Pulse など)
- `DB::whenQueryingForLongerThan()`
- 接続が切れた場合の再接続(トランザクションの外の場合)
- read / write の接続の切り替えと `sticky`

Laravel の例外(`QueryException`、`UniqueConstraintViolationException` など)は、包まずにそのまま投げる。一意制約の違反を捕まえる既存のコードは、そのまま使える。

### pretend()

`DB::pretend()` の中では SQL が実行されず、結果は空になる。そのため、null を許さない `fetchValue` などは例外になる。`fetchIterator` は PHP の `Error` になる(Laravel の `cursor()` と同じ)。DAO の SQL を確かめたい場合は、`pretend()` ではなく、クエリログや `DB::listen()` を使う。

## 例外

ライブラリが投げる例外は、すべて `ExplicitSql\Exceptions\ExplicitSqlException` を実装している。`catch (ExplicitSqlException $e)` でまとめて捕まえられる。

| 例外 | 継承 | 起きる場面 |
|---|---|---|
| `SqlTemplateSyntaxException` | `LogicException` | テンプレートの構文の誤り。部品が見つからないなども含む |
| `SqlTemplateParameterException` | `InvalidArgumentException` | パラメータの過不足、LIKE や IN に null を渡した、変換できない値を渡したなど |
| `DataClassDefinitionException` | `LogicException` | データクラスの定義の誤り(型の宣言がない、ユニオン型など)。`fetchValue` の型の文字列の誤りも含む |
| `ResultMappingException` | `UnexpectedValueException` | 結果が合わない(足りないカラム、同じ名前のカラム、変換できない値、NULL を nullable でないプロパティに入れる、`fetchOne` で2行以上など) |
| `DaoDefinitionException` | `LogicException` | DAO の定義の誤り。自動実装の生成時の誤りも含む |
| `DaoGenerationException` | `RuntimeException` | DAO の生成物を用意できない(7. デプロイ) |
| `MigrationDefinitionException` | `LogicException` | マイグレーションの定義の誤り |
| `RollbackNotSupportedException` | `LogicException` | マイグレーションのロールバックを実行した |
| `InternalErrorException` | `LogicException` | ライブラリの不具合 |

例外のメッセージは英語である。テンプレートの誤りでは、行番号と、部品の中なら部品の名前がメッセージに入る。
