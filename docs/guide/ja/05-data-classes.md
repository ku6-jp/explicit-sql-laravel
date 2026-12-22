# 5. データクラスと型の変換

[English](../05-data-classes.md) | 日本語

## データクラス

SQL の結果は、データクラスで受け取る。データクラスは、値を持つだけのクラスである。DB の接続を持たず、SQL を発行する手段も持たない。

```php
final class UserRow
{
    public readonly int $id;
    public readonly string $name;
    public readonly ?string $email;
    public readonly \DateTimeImmutable $createdAt;
}
```

- **取得する行の形ごとに、1つ定義する。** 取得するカラムが同じなら使い回してよい。カラムが違うなら、新しいクラスを定義する。テーブルに対応するクラス(Eloquent のモデル)という考え方はない。
- readonly を勧めるが、必須ではない。
- 値は、リフレクションで設定する。**コンストラクタは呼ばない**(コンストラクタがあっても呼ばない)。プロパティの既定値は適用される。
- データクラスを作るための仕組みは、ライブラリにはない。INSERT のためにデータクラスを作る場合は、コンストラクタを書く。
- 値を変えたコピーは、PHP の `clone with` で作れる。readonly のプロパティはクラスの外から書き換えられないため、クラスの中に `withXxx()` メソッドを書くか、プロパティを `public(set)` にする。

## カラムとプロパティの対応

カラム名をスネークケースからキャメルケースに変換して、プロパティに対応させる。

| カラム | プロパティ |
|---|---|
| `created_at` | `createdAt` |
| `address_line1` | `addressLine1` |
| `line_1` | `line1` |
| `UserId` | `UserId`(変換しない。`userId` には対応しない) |

- 大文字と小文字は区別する。
- 変換の規則に合わない名前は、`#[Column('UserId')]` で対応するカラムを明示する。
- **余分なカラム**(対応するプロパティがない)は無視する。
- **足りないカラム**(値を設定できないプロパティが残る)は例外になる。プロパティが nullable でも、既定値があっても例外になる。SQL の書き漏れに気づけるようにするためである。
- 同じ名前のカラムが複数ある結果(JOIN で `id` が重なるなど)は例外になる。`AS` で別名を付ける。
- 2つのカラムが同じプロパティに対応する場合(`user_id` と `userId`)も例外になる。

PostgreSQL では、引用符で囲まない別名は小文字になる。`AS createdAt` は `createdat` になり、足りないカラムとして例外になる。`AS created_at` と書く。

## 型の変換の基本

- **変換先は、プロパティの型宣言で決まる。** DB のカラムの型は見ない。
- **情報が失われる変換は、例外になる**(`'12abc'` → int、`1.5` → int、int の範囲を超える値 → int)。
- 型宣言のないプロパティは、定義の誤りになる。何でも受け取りたい場合は `mixed` と宣言する(変換しない)。
- ユニオン型(`int|string`)には対応しない。nullable(`?int`)には対応する。
- NULL を、nullable でないプロパティに入れようとすると、例外になる。

## 型ごとの規則

### int / float / string / bool

| 型 | 受け入れる値 | 例外になる値 |
|---|---|---|
| `int` | int、整数の形の文字列(`'42'`) | 小数を含む文字列、範囲外の値、bool |
| `float` | float、int、数値の形の文字列 | bool、数値でない文字列 |
| `string` | string、int | float、bool |
| `bool` | bool、`1` / `0`、`'1'` / `'0'`、`'t'` / `'f'`、`'true'` / `'false'` | それ以外(`2`、`'yes'` など) |

### DECIMAL

`string`、`BcMath\Number`、`float` のどれでも受け取れる。

- 金額など、正確さが要る値には、`BcMath\Number` か `string` を使う。
- `float` は精度が失われうる。`float` を選んだ時点で、精度は利用者が判断したものとみなす。
- `BcMath\Number` は、float の値を受け付けない(届いた時点で精度が失われているため)。

### 日時

`DateTimeImmutable`、`DateTimeInterface`(`DateTimeImmutable` を作る)、`Carbon\CarbonImmutable` と、可変の `DateTime`、`Carbon\Carbon`、`Illuminate\Support\Carbon` に対応する。

- **不変のクラスを勧める。** 可変のクラスでは、readonly のプロパティでも `$row->createdAt->modify(...)` で中身が書き換えられる。
- **受け入れる書式は、DB ごとに、その DB が実際に出力する形に限る。** `'tomorrow'` のような日時でない文字列や、存在しない日付(`2026-02-30`、`0000-00-00 00:00:00`)は例外になる。
- **日付だけの値(`'2026-12-10'`)は、そのままでは受け入れない。** `date` のカラムは brick/date-time の `LocalDate` で受け取る。日時のクラスで受け取る場合は、`#[Format('Y-m-d')]` を付ける。
- 時刻だけの値(`TIME` 型)は、日時のクラスにしない。brick/date-time の `LocalTime` か `string` で受け取る。

#### タイムゾーン

- **オフセットのない値は、アプリケーションのタイムゾーン(`config/app.php` の `timezone`)の時刻として読む。** DB は、アプリケーションのタイムゾーンで日時を保存していることが前提である。Eloquent と同じ解釈である。
- オフセットのある値(PostgreSQL の `timestamptz`、SQL Server の `datetimeoffset`)は、その時刻として読んだうえで、アプリケーションのタイムゾーンに変換する。
- **ライブラリが返す日時は、常にアプリケーションのタイムゾーンになる。**
- 書き込みでは、アプリケーションのタイムゾーンに変換したうえで、オフセットなしの `Y-m-d H:i:s` にする。

#### 小数秒と書式

- 書き込みの既定の書式は `Y-m-d H:i:s` で、**小数秒は出力しない**(Laravel の既定と同じ)。小数秒を持たないカラムで、DB が四捨五入して `10:00:00.6` が `10:00:01` になることを避けるためである。
- 小数秒が要るカラムは、`#[Format('Y-m-d H:i:s.u')]` を付けるか、テンプレートで `{{ format($at, 'Y-m-d H:i:s.u') }}` と書く。
- **小数秒を持つカラムを、書式を指定せずに一致で検索すると(`WHERE created_at = {{ $t }}`)、小数秒が失われて一致しない。**
- 読み込みでは、DB が出力する小数秒を受け入れる。SQL Server の `datetime2` の7桁目は、日時のクラスでは切り捨てる(PHP の日時は6桁まで)。brick/date-time の型では切り捨てない。
- `#[Format]` を付けたプロパティは、その書式だけを受け入れる(既定の書式に戻って試すことはしない)。書き込みにも同じ書式を使う。

```php
final class EventRow
{
    #[Format('Y-m-d H:i:s.u')]
    public readonly \DateTimeImmutable $occurredAt;

    #[Format('Y-m-d')]
    public readonly \DateTimeImmutable $eventDate;   // 日付だけのカラムを日時のクラスで受け取る

    #[Format('Ymd')]
    public readonly \DateTimeImmutable $legacyDate;   // '20261210' の形で保存されている
}
```

### 日付だけ、時刻だけ、年月だけ(brick/date-time)

brick/date-time を入れると、次の型を使える。プロパティの型だけで変換が決まる(アトリビュートは不要)。

| 型 | 読み込む値 | 書き込む値 |
|---|---|---|
| `LocalDate` | `2026-12-10` | `2026-12-10` |
| `LocalTime` | `10:00:00`(小数秒は任意) | `10:00:00`(小数秒なし) |
| `LocalDateTime` | 日時のクラスと同じ規則。オフセットのある値は、アプリケーションのタイムゾーンに変換してから除く | `2026-12-10 10:00:00`(小数秒なし) |
| `YearMonth` | 整数の `YYYYMM`(`202612`) | 整数の `YYYYMM` |

- タイムゾーンを持たない型なので、「オフセットのない値は変換しない」という規則に自然に合う。日付のカラムには `LocalDate` を勧める。
- `YearMonth` は、1000年1月〜9999年12月の範囲だけを扱う。月が 1〜12 でない値(`202613`)は例外になる。`'2026-12'` などの形で保存している場合は `#[Format('Y-m')]` を付ける。
- `#[Format]` は、日時のクラスと同じ PHP の書式で書く。読み込んだ値のうち、その型が持たない部分が初期値でなければ例外になる(`LocalDate` で時刻が 0 時でない、`YearMonth` で日が1日でないなど)。
- MySQL の `TIME` 型の、負の値や24時以降の値(`-838:59:59` など)は、`LocalTime` で表せないため例外になる。

### BackedEnum

`from()` で変換する。該当する case がない値は例外になる。値を持たない enum(pure enum)には対応しない(case の名前で保存すると、名前を変えたときに既存のデータと合わなくなるため)。

### JSON

JSON の文字列を解析するには、アトリビュートを付ける。DB から届くのは文字列であり、型だけでは JSON として解析すべきかを判断できないためである。

```php
use ExplicitSql\Attributes\{Json, JsonListOf};

final class PostRow
{
    public readonly int $id;

    /** @var array<string, mixed> */
    #[Json]
    public readonly array $settings;          // 配列にする

    #[Json]
    public readonly AuthorRow $author;        // データクラスにする

    /** @var list<CommentRow> */
    #[JsonListOf(CommentRow::class)]
    public readonly array $comments;          // データクラスの list にする
}
```

DB の関数で組み立てた親子構造を、そのまま受け取れる。

```sql
SELECT p.id, p.settings,
       json_build_object('id', a.id, 'name', a.name) AS author,
       (SELECT COALESCE(json_agg(json_build_object('id', c.id, 'body', c.body) ORDER BY c.id), '[]')
        FROM comments c WHERE c.post_id = p.id) AS comments
FROM posts p JOIN authors a ON a.id = p.author_id
```

- データクラスへの変換には、結果のマッピングと同じ規則を使う(キー名の変換、足りないキーは例外、余分なキーは無視)。
- JSON の値の `null` は、SQL の NULL と同じ規則になる(nullable なら null、そうでなければ例外)。
- JSON の中の日時は、DB によらず共通の形を受け入れる(区切りは空白か `T`、小数秒は1〜7桁、オフセットはなし / `Z` / `+09` / `+09:00`)。
- int の範囲を超える整数は、精度を失わないように解析する。`#[Json] array` では数字の文字列になる。
- **JSON の中の小数は、`BcMath\Number` のプロパティでは例外になる。** `json_decode()` が小数を float にするためである。JSON の中で DECIMAL を扱う場合は、SQL で文字列にしてから入れる(`price::text` など)。
- 入れ子の `#[Json]` のプロパティは、JSON の配列かオブジェクトだけを受け入れる。JSON の中に JSON の文字列が入っている場合(text のカラムを `json_build_object` に入れた場合など)は、SQL で `settings::json` と変換してから入れる。
- **JSON のオブジェクトと配列は、PHP の配列では区別できない。** `{}` と `[]` は、どちらも `[]` になる。`#[Json] array` に `{}` を読んで書き戻すと `[]` になる。JSON のオブジェクトであることを保ちたい値は、データクラス(`#[Json] SettingsRow`)で受け取る。

書き込みでは、`#[Json]` のプロパティや `json()` のオプションの値を、`JSON_UNESCAPED_UNICODE` と `JSON_UNESCAPED_SLASHES` を付けて JSON にする。値の中のデータクラスは、JSON のオブジェクトになる。キーは、`#[Column]` があればその名前、なければプロパティ名をスネークケースにしたもの(`createdAt` → `created_at`)である。値の中の日時、BackedEnum、`DatabaseValue` などは、バインドと同じ規則で変換する。

JSON の中の float の表記は、php.ini の `serialize_precision` に従う(既定値の `-1` では、値を正確に表す最短の表記)。厳密な値が必要なら、float ではなく `BcMath\Number` を使う(JSON の中では文字列になる)。

## 独自の型

### 型に変換を実装する(DatabaseValue)

自分で書いた値オブジェクトは、`ExplicitSql\DatabaseValue` を実装する。アトリビュートなしで、どのデータクラスでも使える。テンプレートの値としても、そのまま渡せる。

```php
use ExplicitSql\DatabaseValue;

final readonly class Email implements DatabaseValue
{
    private function __construct(public string $value) {}

    public static function fromDatabase(mixed $value): static
    {
        return new static(strtolower((string) $value));
    }

    public function toDatabase(): mixed
    {
        return $this->value;
    }
}

final class UserRow
{
    public readonly Email $email;
}
```

### 変換クラスを指定する(Cast)

自分で書き換えられない型(外部のライブラリの `Money` など)や、同じ型をカラムによって別の形で保存する場合は、変換クラスを書いて `#[Cast]` で指定する。

```php
use ExplicitSql\Caster;

/** @implements Caster<Money> */
final class MoneyCaster implements Caster
{
    public function fromDatabase(mixed $value): mixed
    {
        return Money::ofMinor((int) $value, 'JPY');
    }

    public function toDatabase(mixed $value): mixed
    {
        return $value->getMinorAmount()->toInt();
    }
}

final class OrderRow
{
    #[Cast(MoneyCaster::class)]
    public readonly Money $total;
}
```

- 変換クラスは、引数のないコンストラクタで作れる、状態を持たないクラスに限る。
- `#[Cast]` は、型の `DatabaseValue` より優先される。
- テンプレートの値には `{{ cast($total, \App\Casts\MoneyCaster::class) }}` と書く。
- どちらの方式でも、変換のメソッドに null は渡されない。null はライブラリが扱う。
- `toDatabase()` が返せるのは、int / string / float / bool / null だけである。

## 複数のカラムを1つのクラスにまとめる(Embedded)

```php
use ExplicitSql\Attributes\Embedded;

final class Address
{
    public readonly string $postalCode;
    public readonly string $prefecture;
    public readonly string $city;
}

final class CustomerRow
{
    public readonly int $id;

    #[Embedded]
    public readonly Address $address;                // postal_code, prefecture, city

    #[Embedded(prefix: 'shipping_')]
    public readonly ?Address $shippingAddress;       // shipping_postal_code, ...
}
```

- 中のプロパティにも、結果のマッピングと同じ規則を使う。入れ子にもできる(接頭辞は外側から順につなげる)。
- 同じクラスを2つ以上持つ場合は、`prefix` で区別する。同じカラムに複数のプロパティが対応すると、例外になる。
- 対応するカラムがすべて NULL で、プロパティが nullable なら、null になる(`LEFT JOIN` で該当がない場合など)。
- 書き込みでは、`{{ $customer->address->postalCode }}` のように、中のプロパティを参照する。nullable の場合は `{% if $customer->shippingAddress !== null %}` で書き分ける。

## マッピングしないプロパティ(Ignore)

`#[Ignore]` を付けたプロパティには、ライブラリは何もしない。処理の途中で一時的に値を持たせたい場合のための、勧めない逃げ道である。

readonly のプロパティに付けると、未初期化のまま残る(readonly は既定値を持てないため)。一時的な値には、readonly でないプロパティを使う。

## 継承とプロパティフック

- 親クラスとトレイトのプロパティも、マッピングの対象になる(親の private プロパティも含む)。static プロパティは対象外である。
- 読み込みでは `set` フックを通し、テンプレートでの参照では `get` フックを通す。`set` フックで値を正規化すると、オブジェクトの値は DB の値と異なりうる。`set` フックで検証すると、DB のデータが検証に合わない場合は例外になる。
- `get` フックだけの仮想プロパティは、値を設定できないため、マッピングの対象外である。

## アトリビュートの一覧

| アトリビュート | 意味 |
|---|---|
| `#[Column('名前')]` | 対応するカラム名を明示する |
| `#[Format('書式')]` | 日時の書式 |
| `#[Json]` | JSON を配列かデータクラスにする |
| `#[JsonListOf(クラス)]` | JSON をデータクラスの list にする |
| `#[Cast(クラス)]` | 変換クラスを使う |
| `#[Embedded(prefix: '...')]` | 複数のカラムを1つのクラスにまとめる |
| `#[Ignore]` | マッピングしない |

`#[Json]`、`#[JsonListOf]`、`#[Cast]`、`#[Format]`、`#[Embedded]` は、1つのプロパティに1つだけ付けられる。
