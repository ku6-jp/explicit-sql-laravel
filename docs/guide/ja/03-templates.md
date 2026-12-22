# 3. テンプレート

[English](../03-templates.md) | 日本語

SQL はテンプレートとして書く。ライブラリはテンプレートを解析し、SQL とバインド値に変換して実行する。

## 区切り

| 区切り | 用途 | 例 |
|---|---|---|
| `{{ }}` | 値の埋め込み | `WHERE id = {{ $id }}` |
| `{% %}` | 制御構文 | `{% if $name !== null %}` |
| `{# #}` | テンプレートのコメント(出力しない) | `{# 削除済みを除く #}` |

- 区切りの内側は、PHP の書き方に寄せている。変数には `$` を付け、`&&`、`||`、`!`、`=== null` を使う。
- 区切りの外側は、SQL としてそのまま出力する。テンプレートは SQL の構造(文字列リテラルやコメント)を認識しない。SQL のコメント(`--`、`/* */`)の中の `{{ }}` も、テンプレートとして解釈される。出力したくないコメントは `{# #}` で書く。
- 制御構文やコメントだけの行は、行ごと出力から取り除く。クエリログが読みやすくなる。

## Nowdoc で書く

テンプレートは、必ず Nowdoc(`<<<'SQL'`)かシングルクォートで書く。

```php
// よい
$this->sql->fetchOne(UserRow::class, <<<'SQL'
    SELECT id, name FROM users WHERE id = {{ $id }}
    SQL, ['id' => $id]);

// だめ: ヒアドキュメントとダブルクォートは、PHP が $id を展開する
$this->sql->fetchOne(UserRow::class, <<<SQL
    SELECT id, name FROM users WHERE id = {{ $id }}
    SQL, ['id' => $id]);
```

ヒアドキュメントで書くと、テンプレートは `{{ 1 }}` のように `$` のない形になる。テンプレートの変数には `$` が必須なので、多くの場合は構文エラーになって気づける。しかし、展開された値がたまたまテンプレートとして正しい文字列を含んでいると、構文エラーにならない。値が利用者の入力であれば、**SQL インジェクションになりうる**。

DAO の自動実装では、アトリビュートの引数に変数を展開するヒアドキュメントを書くと PHP のコンパイルエラーになるため、この問題は起きない。

## 値の埋め込み

```sql
WHERE u.id = {{ $id }}
```

値は、必ずプレースホルダ(`?`)とバインド値になる。文字列として SQL に埋め込むことはない。

### プロパティと配列の要素

```sql
INSERT INTO users (name, email) VALUES ({{ $user->name }}, {{ $user->email }})
UPDATE users SET name = {{ $row['name'] }} WHERE id = {{ $row['id'] }}
```

- つなげて書ける(`$order->customer->name`、`$row['address']['city']`)。
- 存在しないプロパティや要素は、例外になる。途中の値が null の場合も例外になる。null 安全な参照(`?->`)はない。
- 配列の要素の `[...]` に書けるのは、文字列と整数のリテラルだけである(`$row[$key]` は書けない)。
- プロパティは通常のプロパティアクセスで読む。`get` フックの仮想プロパティも参照できる。

### 値の変換

値の型によって、バインドする値に変換する(5. データクラスと型の変換)。

| PHP の値 | バインドする値 |
|---|---|
| int / string / null | そのまま |
| float | 値を正確に表す最短の表記の文字列(指数表記にしない) |
| bool | 1 / 0(Laravel の変換) |
| `DateTimeInterface` | アプリケーションのタイムゾーンの `Y-m-d H:i:s`(小数秒なし) |
| brick/date-time の型 | `LocalDate` は `Y-m-d`、`LocalTime` は `H:i:s`、`LocalDateTime` は `Y-m-d H:i:s`、`YearMonth` は整数の `YYYYMM` |
| BackedEnum | `->value` |
| `BcMath\Number` | 文字列 |
| `DatabaseValue` を実装した型 | `toDatabase()` の値 |
| それ以外のオブジェクト、配列 | 例外(`__toString()` があっても、暗黙に文字列にしない) |

## オプション

値の埋め込みに、PHP の関数呼び出しの形でオプションを指定する。

| オプション | 用途 | 例 |
|---|---|---|
| `contains($v)` / `startsWith($v)` / `endsWith($v)` | LIKE の部分一致 / 前方一致 / 後方一致 | `name LIKE {{ contains($name) }}` |
| `format($v, '書式')` | 日時の書式 | `{{ format($at, 'Y-m-d H:i:s.u') }}` |
| `json($v)` | JSON にする | `settings = {{ json($settings) }}` |
| `cast($v, \完全修飾名::class)` | 変換クラスを使う | `{{ cast($price, \App\Casts\MoneyCaster::class) }}` |
| `identifier($v)` | 部品の中で、識別子の引数を埋め込む | 下記の「部品」 |
| `rows($rows, '項目', ...)` | 複数の行の展開 | 下記の「行の展開」 |

- オプションは入れ子にできない(`contains(cast(...))` は書けない)。
- 呼べるのは、上の名前だけである。任意の関数は呼べない。
- `cast()` のクラス名は、テンプレートの文字列の中に書くため `use` が効かない。先頭に `\` を付けた完全修飾名で書く。
- データクラスのプロパティに付けたアトリビュート(`#[Format]` など)よりも、テンプレートのオプションが優先される。

### LIKE

```sql
WHERE name LIKE {{ contains($name) }}
```

値に含まれる `%`、`_`、エスケープ文字(SQL Server では `[` も)をエスケープし、`%` を付けてバインドする。ESCAPE 句も出力する(`name LIKE ? ESCAPE '!'`)。ユーザーの入力に `%` が含まれていても、その文字そのものを探す。5つの DB と PostgreSQL の `ILIKE` で動く。

- 値が null の場合は例外になる。`LIKE NULL` は黙って0件になるためである。null なら条件を付けない場合は、`{% if $name !== null %}` で囲む。
- 値が文字列でない場合(int など)も例外になる。`DatabaseValue` などの値オブジェクトは、変換した結果が文字列なら使える。

## 配列の展開(IN 句)

```sql
WHERE id IN ({{ ...$ids }})
```

`[1, 2, 3]` は `IN (?, ?, ?)` になる。

- **空の配列は、空集合になる。** `IN` はどの行にも一致せず、`NOT IN` はすべての行に一致する。他の条件と `AND` / `OR` で組み合わせても正しく動く。
- null は例外になる。配列の要素に null がある場合も例外になる(`NOT IN (1, NULL)` は、すべての行を黙って除くため)。
- 配列以外の値も例外になる。逆に、通常の埋め込み(`{{ $ids }}`)に配列を渡しても例外になる。

### PostgreSQL では型を書く

PostgreSQL では、配列の展開に型を書く。書かないと例外になる。

```sql
WHERE id IN ({{ ...$ids<bigint> }})
WHERE code IN ({{ ...$codes<text> }})
```

空の配列は `SELECT CAST(NULL AS bigint) WHERE 1 = 0` に置き換える。PostgreSQL では、型のない NULL を列と比べられないためである。

- 型は、比べる列と比べられる型であればよい(integer の列に bigint は動く。uuid の列に text はエラーになる)。
- 配列が空でないときは、型を使わない。そのため、**型の書き間違いは、配列が空になるまで DB のエラーにならない。**
- PostgreSQL 以外の DB では、型を書くと例外になる。

### 「null は条件なし、空の配列は空集合」

絞り込まない場合は null を渡し、テンプレートで IN 句ごと出力しないようにする。

```sql
WHERE 1 = 1
  {% if $ids !== null %}
    AND id IN ({{ ...$ids }})
  {% endif %}
```

## 行の展開(一括 INSERT)

```php
$this->sql->execute(<<<'SQL'
    INSERT INTO users (id, name, created_at) VALUES {{ rows($users, 'id', 'name', 'createdAt') }}
    SQL, ['users' => $users]);
```

`(?, ?, ?), (?, ?, ?), ...` に展開する。

- 項目の名前は必ず書く。書いた順に、各行の値を並べる。INSERT の列の並びと目で照らし合わせられるようにするためである。
- 名前は PHP 側の名前である。行がオブジェクトなら公開プロパティの名前(`createdAt`)、配列ならキー。
- 書いていないプロパティやキーは無視する。データクラスをそのまま渡せる。
- **空の配列は例外になる。** 空になりうる場合は、呼び出し側で `if ($users !== [])` と確かめる。
- 行の中の値の null は、NULL としてバインドする。配列そのものや行が null の場合は例外になる。
- 行がデータクラスなら、プロパティのアトリビュート(`#[Format]`、`#[Json]` など)も使う。
- **プレースホルダの数には、DB ごとに上限がある**(SQL Server は 2,099 個まで、PostgreSQL、MySQL、MariaDB は 65,535 個まで)。ライブラリは検査しない。行が多くなりうる場合は、分けて実行する。

  ```php
  foreach (array_chunk($users, 500) as $chunk) {
      $this->users->insertMany($chunk);
  }
  ```

1行ずつ INSERT するより、大幅に速い。`FROM (VALUES ...) AS v(...)` を使った一括 UPDATE にも使える。

## 条件分岐

```sql
{% if $name !== null %}
  AND name LIKE {{ contains($name) }}
{% endif %}

{% if $includeDeleted %}
  ...
{% else %}
  AND deleted_at IS NULL
{% endif %}
```

条件に書けるのは、次のものだけである。

- bool の変数(`{% if $active %}`)。値が bool でなければ例外になる。PHP の truthy / falsy(`'0'` や `0` を偽とみなす)は使わない。
- null の判定(`$x === null` / `$x !== null`)。null は右に書く。
- `!`、`&&`、`||`、括弧。`&&` と `||` を混ぜる場合は、括弧が必須である。`!` の直後に null の判定を書く場合も、括弧が必須である(`!($x === null)`)。

比較演算や関数呼び出しは書けない。必要な判定は、PHP の側で bool に計算してから渡す。`else if` はない。`if` を入れ子にする。

## 候補からの選択(match)

ソートの列や向きなど、バインドできない識別子やキーワードを切り替える。

```sql
ORDER BY
  {% match $sort %}
    {% case 'name', 'title' %} u.name
    {% case 'created' %}       u.created_at
    {% default %}              u.id
  {% endmatch %}
  {% match $direction %}
    {% case 'asc' %}  ASC
    {% case 'desc' %} DESC
  {% endmatch %}
```

- 値は、どの候補を選ぶかの判定にだけ使い、SQL には入れない。SQL に入るのは、テンプレートに書いた候補だけである。
- PHP の `match` 式と同じく、厳密な比較(`===`)で、フォールスルーはない。どれにも一致せず `{% default %}` もなければ例外になる。
- `case` は、PHP の `match` 式にはないキーワードである。分岐の中身が SQL の断片なので、分岐の始まりを示すために書く。
- case のラベルは、シングルクォートの文字列か整数で書く。1つの match の中で、文字列と整数を混ぜられない。
- 値は int / string / null に限る。null はどの case にも一致しない(`{% default %}` があればそこに進む)。
- 値の型は、case のラベルの型と同じでなければならない(ラベルが文字列なら string)。違えば、`{% default %}` があっても例外になる。渡す値の誤りに気づけるようにするためである。enum で選ぶ場合は `{% match $sort->value %}` と書く。

識別子をバインドしても(`ORDER BY ?`)、定数として扱われてエラーにならずに並べ替えが無視される。生の SQL を埋め込む機能もない。動的に変えたい断片は、この構文で候補から選ぶ。

## 部品(include)

複数の SQL で共通する条件は、部品にして埋め込む。Eloquent のスコープに当たる。

```php
use ExplicitSql\Attributes\Fragment;

abstract class UserDao extends Dao
{
    #[Fragment]
    protected const string VISIBLE = <<<'SQL'
        {{ identifier($alias) }}.deleted_at IS NULL
          AND {{ identifier($alias) }}.created_at >= {{ $since }}
        SQL;

    // ...
}
```

```sql
SELECT u.id, u.name
FROM users u
WHERE {% include VISIBLE(alias: 'u', since: $since) %}
```

- 部品は、DAO のクラス定数に `#[Fragment]` を付けて書く。private にはできない(protected か public)。
- 定数には変数も関数の呼び出しも書けないため、実行時の値が SQL に入る余地はない。
- 部品の名前は定数名である。大文字と小文字を区別する。
- 部品を探すのは、DAO のクラス、親クラス、トレイト、インターフェースである。複数の DAO で使う部品は、トレイトに書く(インターフェースで宣言した DAO ではトレイトを使えないため、親のインターフェースに書く。4. DAO の自動実装)。
- 引数は名前付きで渡す。引数のない部品は、括弧を書かない(`{% include VISIBLE %}`)。
- 部品の中からは、引数で渡されたものしか参照できない。外側のテンプレートの変数は見えない。
- 部品の中から、別の部品を埋め込める。循環すると例外になる。
- 部品を組み合わせたい場合は、定数の連結(`self::A . ' AND ...'`)ではなく、部品の中で `{% include %}` を使う。連結も禁止はしない(値はコンパイル時に決まり、実行時の値は入らないため)。

### 識別子の引数と値の引数

| 種類 | 部品の中での使い方 | 渡せるもの |
|---|---|---|
| 識別子の引数 | `{{ identifier($alias) }}` | テンプレートに書いた文字列リテラル(`alias: 'u'`)。使える文字は `[A-Za-z_][A-Za-z0-9_]*` |
| 値の引数 | `{{ $since }}` など | 変数(`since: $since`、`since: $filter->since`) |

どちらになるかは、部品の中での使い方で決まる。識別子の引数に変数は渡せない。実行時の値が識別子として SQL に入ると、生の SQL の埋め込みと同じ穴になるためである。

## エスケープ(verbatim)

テンプレートの記号を、SQL にそのまま書きたい場合に使う。

```sql
SELECT {% verbatim %}'{{1,2},{3,4}}'{% endverbatim %}::int[][]
```

- `{% verbatim %}` から `{% endverbatim %}` までは解析せず、そのまま出力する。
- 閉じる区切り(`}}`、`%}`、`#}`)が、開く区切りなしに SQL に現れると、構文エラーになる。PostgreSQL の2次元配列のリテラルや、入れ子の JSON のリテラルは、verbatim で囲む。

## 自動で直さない

余った `AND` / `OR`、空の `WHERE`、余ったカンマを、ライブラリが取り除くことはない。どの分岐の組み合わせでも正しい SQL になるように書く。

```sql
WHERE 1 = 1
  {% if $name !== null %} AND name LIKE {{ contains($name) }} {% endif %}
  {% if $status !== null %} AND status = {{ $status }} {% endif %}
```

動的な UPDATE の SET 句は、常に更新する列(`updated_at` など)を先頭に置く。

```sql
UPDATE users
SET updated_at = CURRENT_TIMESTAMP
  {% if $name !== null %}, name = {{ $name }}{% endif %}
  {% if $email !== null %}, email = {{ $email }}{% endif %}
WHERE id = {{ $id }}
```

## リテラルと細かい規則

- 区切りの内側で使えるリテラルは、シングルクォートの文字列(エスケープは `\'` と `\\`)、整数、`null` だけである。
- キーワード(`if`、`match` など)とオプションの名前(`contains` など)は、大文字と小文字を区別する。
- カンマで区切るリストの末尾に、カンマは書けない。
- 終了タグは `{% endif %}`、`{% endmatch %}`、`{% endverbatim %}` である。

## PostgreSQL の jsonb の `?` 演算子

PDO は `?` をプレースホルダとみなす。PostgreSQL の jsonb の演算子 `?`、`?|`、`?&` は、テンプレートでは `??`、`??|`、`??&` と書く(PDO の仕様)。

```sql
WHERE settings ?? 'theme'
```

または、`jsonb_exists()` などの関数を使う。書き忘れると、DB のエラーになる。ライブラリは置き換えない。マイグレーションでは、prepare せずに送るため、`?` のまま書く。
