# Explicit SQL 設計

> ステータス: 確定(2026-12-14。実装を通じて見直す。❓ の項目は実装時に決める)
> 凡例: ✅ 確定 / 🔶 暫定(要確認) / ❓ 未決

この文書には、利用者から見えない内部の作り方(解析器の構造、キャッシュの持ち方、生成するコードの中身など)を記載する。利用者から見える振る舞いとその理由は、[requirements.md](requirements.md) に記載する。設計を決める中で利用者から見える振る舞いが決まった場合は、その部分を requirements.md に記載する。

## 1. 全体の構成

### 1.1 部品の分け方とディレクトリ構成

- ✅ **内部実装(`Internal\`)を、役割ごとに7つの部品に分ける。**
  - 経緯: 当初は6つとしていた。`SqlExecutor` を実装するときに、実行の流れを生成したコードと共有するため、Execution を加えた(2026-12-19。4.6)。

```
src/
  Dao.php, SqlExecutor.php, RenderedSql.php, SqlMigration.php,
  DatabaseValue.php, Caster.php                            公開 API
  ExplicitSqlServiceProvider.php                           サービスプロバイダ(1.3)
  Attributes/      AutoImplement, FetchOne などの実行系とその ForWrite 版, Fragment, Connection,
                   Column, Ignore, Json, JsonListOf, Embedded, Cast, Format
  Exceptions/      ライブラリ独自の例外
  Internal/
    Template/      字句解析、構文解析、構文木、値の展開、解析結果のキャッシュ、部品の解決
    Hydration/     データクラスへの変換(読み込み方向)、データクラスの情報のキャッシュ
    Binding/       バインド値への変換(書き込み方向)
    Types/         型ごとの変換(スカラー、bool、日時、brick/date-time、BackedEnum、JSON、
                   DatabaseValue、Cast)
    Execution/     SqlExecutor の内部の実行の流れ、プロセスで共有する部品、DAO の接続の解決、
                   ドライバとの照合
    Generation/    走査、型の照合、コード生成、走査結果、生成したクラスの読み込み
    Console/       Artisan コマンド(explicit-sql:cache / explicit-sql:clear /
                   explicit-sql:make-migration)
```

| 部品 | 責務 |
|---|---|
| Template | テンプレートの文字列を解析して構文木にし、構文木とパラメータから SQL とバインド値を作る |
| Binding | PHP の値を、型の規則(requirements.md 4.2 の逆方向の変換)に従ってバインド値に変換する |
| Hydration | 取得した行を、データクラスや指定した型の値に変換する |
| Types | 型ごとに、読み込みと書き込みの両方向の変換をまとめる |
| Execution | テンプレートから実行と変換までの流れをつなぐ。`SqlExecutor` と生成したコードの両方が使う(4.6) |
| Generation | DAO を走査し、型を照合し、実装クラスのコードを生成して読み込む |
| Console | Artisan コマンド。処理は Generation に任せる |

- Artisan コマンドは、利用者がコマンド名(`php artisan explicit-sql:cache`)で使うものであり、クラスを直接参照しないため、`Internal\Console\` に置く。

### 1.2 依存の方向

- ✅ **部品どうしの依存は、一方向にする。**

```
SqlExecutor ─→ Execution ─→ Template(SQL とバインド値を作る)
                         ─→ Binding ─→ Types
                                    ─→ Hydration(データクラスを JSON にするときに、計画を使う)
                         ─→ Laravel の Connection(実行)
                         ─→ Hydration ─→ Types
Generation ─→ Template(解析と型の照合) ─→ 生成したコード ─→ SqlExecutor(internal())─→ Execution
           ─→ Execution(ドライバとの照合)
```

- ✅ **Template は、Laravel にも DB にも依存しない、純粋な文字列処理とする。**
  - 理由: 単体でテストしやすく、DB に接続しない生成時にも使えるようにするため。
- ✅ **Types は、読み込みと書き込みの両方向の変換を、型ごとに1か所にまとめる。**
  - 理由: requirements.md 4.2 の規則は、読み込みと書き込みを対で定めているため。片方だけを直して食い違うことを防ぐ。

### 1.3 利用者が直接触るものの名前

設計の中で決めた、利用者の目に触れる名前。requirements.md にも記載する。

- ✅ **サービスプロバイダは `ExplicitSql\ExplicitSqlServiceProvider` とする。** Laravel のパッケージ自動検出(composer.json の `extra.laravel.providers`)で登録するため、利用者が登録を書く必要はない。
- ✅ **設定ファイルは `config/explicit-sql.php` とする。** キーは 6.1 を参照。

## 2. テンプレートエンジン

`Internal\Template\` の設計。構文(利用者から見える書き方)は requirements.md 3.2 と 3.4 で定める。

### 2.1 処理の流れ

- ✅ **5つの段階に分ける。**

| 段階 | 入力 → 出力 | 主な仕事 |
|---|---|---|
| ① 字句解析 | 文字列 → トークン列 | SQL の部分と `{{ }}` / `{% %}` / `{# #}` を切り分ける。verbatim の中は解析しない。制御構文とコメントだけの行を取り除く。行番号を記録する |
| ② 構文解析 | トークン列 → 構文木 | 手書きの再帰下降で解析する。`&&` と `||` の括弧なしの混在、使えないリテラル、終了タグの対応などを検査する |
| ③ 解析時の集計 | 構文木 → 解析結果 | 参照する変数、include する部品とその引数、`identifier()` として使う変数を集め、解析結果に持たせる |
| ④ 部品の解決 | 解析結果とクラス → 部品の対応 | 部品の存在、`#[Fragment]` の有無、private でないこと、引数の種類(識別子か値か)の一致を検査し、循環を検出する |
| ⑤ 展開 | 構文木とパラメータ → SQL とバインド値 | 分岐を評価し、値を集める。参照と未使用の検査は、③の集計とパラメータのキーを比べるだけで行う |

- ①〜③の結果が、解析結果のキャッシュ(3章)の①に、④の結果が②に当たる。
- 自動実装では、①〜④を生成時に行い、結果を生成するコードに埋め込む。実行時は⑤だけを行う。
- テンプレート全体を対象とする検査(requirements.md 3.1、3.2)は、③と④で行う。実行時に通った分岐に左右されない。

### 2.2 構文木の表現

- ✅ **構文木は PHP の配列で表し、ノードの種類は int の定数で区別する。** オブジェクトは使わない。
  - 理由: 生成するコードには、解析結果をクラス定数として埋め込む(requirements.md 3.3)。クラス定数には `new` を書けない(PHP 8.6.0 で `New expressions are not supported in this context` となることを確認、2026-12-13)。実行時だけオブジェクトにすると、表現が2つになり変換の処理も要るため、配列の1つにまとめる。
  - 配列は型が緩いため、PHPStan の array shape で各ノードの形を定義して補う。
  - enum も定数式に書けるが、int の定数とする。配列にオブジェクトが含まれないようにし、opcache が変更不可の配列として共有メモリに置けるようにするため。
- ✅ **各ノードに、テンプレートの行番号を持たせる。**(2.4)
- ✅ **ノードは、文字列をキーとする配列とする**(`['type' => Node::TEXT, 'line' => 3, 'text' => '...']`)。番号で並べた配列(`[0, 3, '...']`)より少し大きくなるが、生成するコードに埋め込んだ状態でも読めるようにするため。
- ✅ **ノードの種類の定数と、ノードの形の型の別名(`@phpstan-type`)は、`Internal\Template\Node` にまとめる。**
- ✅ **ノードの種類**(`type` と `line` は全ノードに共通):

  | ノード | 持つ値 | 構文 |
  |---|---|---|
  | TEXT | `text`: SQL の部分 | SQL の部分(verbatim の中身を含む) |
  | OUTPUT | `value`: 値、`option`: オプションの種類(なしは null)、`argument`: オプションの引数(`format` の書式、`cast` のクラス名。なしは null) | `{{ $v }}`、`{{ contains($v) }}`、`{{ format($v, 'Y-m-d') }}`、`{{ cast($v, \X::class) }}` など |
  | SPREAD | `value`: 値、`sqlType`: 空配列のときに使う型(なしは null) | `{{ ...$ids }}`、`{{ ...$ids<bigint> }}` |
  | ROWS | `value`: 値、`fields`: 項目名のリスト | `{{ rows($users, 'id', 'name') }}` |
  | IDENTIFIER | `name`: 変数名 | `{{ identifier($alias) }}` |
  | IF | `condition`: 条件、`then`: ノードのリスト、`else`: ノードのリスト(else がなければ null) | `{% if %}` ... `{% else %}` ... `{% endif %}` |
  | MATCH | `subject`: 値、`arms`: 分岐(`values`: 値のリスト、`body`: ノードのリスト)のリスト、`default`: ノードのリスト(なければ null) | `{% match %}` ... `{% endmatch %}` |
  | INCLUDE | `name`: 部品名、`arguments`: 引数名をキーとする引数(文字列リテラル、または値) | `{% include X(a: 'u', b: $v) %}` |

  - **値**: 変数名(`name`)と、たどる経路(`path`。プロパティか要素かの区別と、名前またはキーのリスト)。`$row['user']->name` は、`name: 'row'`、`path: [要素 'user', プロパティ 'name']` となる。
  - **条件**: BOOL(`$active`)、IS_NULL(`=== null` / `!== null`。`negated` で区別)、NOT、AND、OR。`$a && $b && $c` は、入れ子にせず1つの AND(`operands` に3つ)とする。
  - OUTPUT のオプションごとにノードを分けない。オプションは7種類あるが、展開の処理はほぼ同じであるため。
- ✅ **型の別名で、子のノードのリストは緩い型(`list<array<string, mixed>>`)とする。** 子のリストを処理に渡す箇所で、`@var` で型を指定し直す。
  - 理由: Mago は、自分自身を参照する型の別名を1段しか展開せず、2段目以降が未解決の型として残る。そのため、子のリストを同じ処理に渡す正しいコードがエラーになる(2026-12-15、Mago 1.66.3 で確認。`@psalm-type` でも同じ)。
  - 影響: 静的解析で形を検査できるのは、各ノードの1段目だけである。子の形は、`@var` で指定した型を信じることになる。構文木を作るのは Parser だけであり、テストで補う。
  - 採らなかった案: 型の別名を再帰させたまま、誤検知を `@mago-expect analysis:規則名` で行ごとに抑える。抑えるコメントが、子を持つノードを作る箇所(Parser の多く)と子をたどる箇所のすべてに要るうえ、その行の本物の誤りも見逃す。2段目以降が未解決なのは同じであり、検査できる範囲は広がらない。どちらの案でも、実行するコードは同じである。
  - Mago が自分自身を参照する型の別名を解決できるようになったら、子のリストを `list<AnyNode>` に戻し、`@var` を取り除く。
- ✅ **解析の途中でだけ使う値(トークン、字句解析のセグメント)は、クラスと enum で表す。**
  - 理由: 生成するコードに埋め込まないため、上記の配列にする理由が当てはまらない。メソッドの間で受け渡す値は、PHP の型宣言で形を守るほうが確実である。解析の結果はキャッシュする(3章)ため、オブジェクトにすることによる実行時の負荷は問題にならない。

### 2.2.1 解析結果の形(③の結果)

- ✅ **解析結果は、構文木と集計を1つの配列にまとめる。** 解析結果のキャッシュ(3章)と、生成するコードへの埋め込み(5.2)の単位をこの1つにするため。

  ```php
  array{
      tree: list<AnyNode>,                    // 構文木(②の結果)
      variables: array<string, int>,          // 参照する変数名 => 最初に参照した行
      identifiers: array<string, int>,        // identifier() で使う変数名 => 最初に使った行(variables にも含む)
      includes: array<string, list<array{     // 部品名 => 埋め込んだ回ごと(出現順)
          line: int,
          arguments: array<string, LiteralArgument|ValueArgument>,
      }>>,
      spreads: array{                         // 配列の展開の行(出現順)
          typed: list<int>,                   // 型を指定したもの
          untyped: list<int>,                 // 型を指定していないもの
      },
      casts: array<string, int>,              // cast() のクラス名(先頭の \ を除く)=> 最初に使った行
  }
  ```

- ✅ **集計は、名前をキーとする。** 名前の並びは初出の順とする(エラーを報告する順番を決まったものにするため)。
  - `variables`: ⑤の参照と未使用の検査は、パラメータのキーと配列のキーどうしで比べる(`array_diff_key`)。行番号は、エラーのメッセージに使う(2.4)。
  - `casts`: ④は、クラスの存在と `Caster` の実装をクラスごとに1回確かめる(2026-12-17。4.4)。
  - `includes`: ④は、部品の存在、`#[Fragment]` の有無、private でないことの確認と循環の検出を名前ごとに1回行い、引数の検査を回ごとに行う。⑤は、構文木の INCLUDE のノードの部品名で、④の結果を引く。
    - 当初は include の回ごとのリストとしたが、④が名前ごとにまとめ直す処理が要るため、名前をキーとした。
- ✅ **`variables` に数えるもの**: 値の参照の根の変数(`$user->name` は `user`。未使用の検査はキーの単位であるため。requirements.md 3.2)、`identifier()` の変数、include の値の引数。include の文字列リテラルの引数は数えない。
- ✅ 部品のテンプレートでは、`identifiers` が識別子の引数、`variables` から `identifiers` を除いたものが値の引数となる。
- ✅ **③で検出する誤り**: `identifier()` の変数を、それ以外の使い方にも使った場合(requirements.md 3.4)。部品ではないテンプレートで `identifier()` を使った誤りは、③では検出しない(`identifiers` が空でなければ、実行時または生成時にエラーとする)。
- ✅ **配列の展開の型の指定(requirements.md 3.2)は、③では集計だけを行い、DB のドライバとの照合は Template の外で行う。**
  - ドライバが PostgreSQL なら `spreads.untyped` が空であること、それ以外なら `spreads.typed` が空であることを確かめる。空でなければ、最初の行番号を示して構文エラーとする。
  - 照合する時点: 自動実装では生成時に Generation が行う。ドライバ名は、DAO の接続名から Laravel の設定(`database.connections.接続名.driver`)を引いて得る。設定を読むだけで、DB には接続しない(requirements.md 3.3)。手書きの実装では、実行時に `SqlExecutor` が `Context` のドライバ名(4.4)で行う。
  - 理由: ③にドライバを渡すと、解析結果がテンプレートの文字列だけで決まらなくなり、キャッシュ(3章)のキーにドライバが要る。また、Template が DB の種類を知ることになり、DB に依存しないという方針(1.2)が崩れる。照合は配列が空かどうかを確かめるだけであり、実行時の負荷はほとんどない。
  - 型の指定が必要なドライバの一覧(現在は `pgsql` だけ)は1か所にまとめ、Generation と `SqlExecutor` の両方から使う。
    - ✅ 一覧と照合の処理は、`Internal\Execution\SpreadTyping` に置く(2026-12-19)。照合は、テンプレート自身と、解決したすべての部品の `spreads` を対象とする。Template に置かない理由は上記のとおり(DB に依存しない方針)。
- ✅ 集計の処理は `Internal\Template\Analyzer`、型の別名は `Internal\Template\Node` に置く。

### 2.2.2 部品の解決の結果の形(④の結果)

- ✅ **④の結果は、配列で表す**(2026-12-16)。自動実装では、④の結果も生成するコードに定数として埋め込むため(2.1、2.2)。

  ```php
  array{
      analysis: Analysis,                     // テンプレート自身の解析結果(③の結果)
      includes: array<string, string>,        // include の部品名 => 部品の ID
      fragments: array<string, array{         // 部品の ID => 部品
          analysis: Analysis,                 // 部品のテンプレートの解析結果
          includes: array<string, string>,    // 部品の中の include の部品名 => 部品の ID
      }>,
  }
  ```

- ✅ **部品は入れ子にせず、平らな表にする。**
  - 理由: 入れ子にすると自分自身を参照する型になり、Mago が解決できない(2.2)。平らな表なら、同じ部品を何度 include しても1つで済む。
- ✅ **部品の ID は、定数を宣言したクラスの名前と定数名をつないだもの(`App\Dao\SoftDeleteDao::VISIBLE`)とする。** エラーのメッセージにも、部品の名前としてこれを使う。
  - 部品の中の include も、結び付けたクラスから探す(requirements.md 3.2)。そのため、同じ部品名でも、子クラスが上書きしていれば別の ID になる(3.3 の例)。
- ✅ **④で検査する誤り**(いずれも `SqlTemplateSyntaxException`。requirements.md 3.5)。行番号は include を書いた行とし、部品の中の include であれば部品の名前を付ける。
  - 結び付けたクラスがない。部品の定数がない。`#[Fragment]` がない。private である。値が文字列でない。
  - 部品の引数の過不足(部品の中で使う変数と、include の引数名が一致しない)。
  - 識別子の引数に変数を渡した。識別子の引数のリテラルが `[A-Za-z_][A-Za-z0-9_]*` に合わない。値の引数に文字列リテラルを渡した。
  - include の循環。
  - 部品ではないテンプレートでの `identifier()`(③の `identifiers` が空でない。2.2.1)。
  - `cast()` のクラスが存在しない、`ExplicitSql\Caster` を実装していない、または引数なしで生成できない(③の `casts`。行番号は最初に使った行。2026-12-17)。
  - 部品のテンプレート自体の構文の誤り(部品の名前と、部品の中の行番号を付ける)。
- ✅ **部品のテンプレートの解析(①〜③)は、`Internal\Template\TemplateParser` に任せる。** ④の処理(`Internal\Template\FragmentResolver`)はこれをコンストラクタで受け取る。解析結果のキャッシュ(3章)は、`SqlExecutor` を作るときに `TemplateParser` の側に加える(上限の値と捨て方は、そのときに決める)。
- 配列の展開の型の照合(2.2.1)は、テンプレート自身と、すべての部品の `spreads` を対象にする。

### 2.3 展開の方式

- ✅ **展開(⑤)では、実行のたびに構文木をたどる。**
  - テンプレートは小さいため、平らな命令の列に変換するなどの最適化は、計測して必要になった場合に検討する。
- ✅ **プレースホルダは位置指定の `?` とする。** 名前付き(`:name`)は使わない。
  - 理由: `...$ids` や `rows()` でプレースホルダの数が変わるため、位置指定の方が単純である。Laravel の `select()` などもこの形で受け取る。
  - バインド値は、出現の順に1つのリストに集める。
- ✅ **空配列の展開は、型の指定があれば `SELECT CAST(NULL AS 型) WHERE 1 = 0`、なければ `SELECT NULL WHERE 1 = 0` を出力する**(requirements.md 3.2)。⑤ではドライバによる分岐をしない。どちらを書くべきかは、2.2.1 の照合で済ませているため。
- ✅ **SQL の部分は、テンプレートに書かれたまま出力する。** `?` の置き換えなどの補正はしない(PostgreSQL の jsonb の `?` は requirements.md 11章)。
- ✅ **⑤の結果は、クラスで表す**(2026-12-16)。生成するコードに埋め込まない、実行時だけの値であるため(2.2 の「解析の途中でだけ使う値」と同じ考え方)。
  - `Internal\Template\Expansion`(readonly): `sql`(`?` を含む SQL)と `values`(`list<BoundValue>`。`?` の順)。
  - `Internal\Template\BoundValue`(readonly): バインドする値1つ(4.1 の「バインドする値の一覧」の1件)。
    - `value`: PHP の値(まだ変換していない)。
    - `option`: オプションの種類(Node の `OPTION_*`。なしは null)、`argument`: オプションの引数(`format` の書式、`cast` のクラス名。なしは null)。
    - `property`: 値を取り出したプロパティ(`[クラス名, プロパティ名]`。プロパティから取り出していなければ null)。`#[Json]` などを②が読むため(4.1)。
    - `line`: テンプレートの行番号(②のエラーのメッセージに使う)。
    - `fragment`: 値を埋め込んだ部品の名前(`宣言したクラス::定数名`。部品の外なら null)。②のエラーのメッセージに使う。`line` は部品の中の行番号であるため、部品の名前がないと位置がわからない(2026-12-18 に追加。⑤の例外と同じく、入れ子の部品では最も内側の部品とする)。
  - 展開の処理は `Internal\Template\Expander` に置く。
- ✅ **⑤と、4.1 の②(Binding)の分担**: ⑤は、SQL の形を決める検査と、構文木の位置(行番号)が要る検査を行う。②は、値の型の変換と、DB のドライバによって異なる処理を行う(②はドライバ名を持つ `Context` を受け取るため。4.4)。

  | 処理 | 担当 |
  |---|---|
  | パラメータの過不足の検査(③の `variables` とパラメータのキーを比べる) | ⑤ |
  | プロパティや要素の参照(存在しない、途中が null など) | ⑤ |
  | `{% if %}` の bool の判定に bool 以外 | ⑤ |
  | `{% match %}` の値の型、一致する分岐がない | ⑤ |
  | `...$x` の null、配列以外、要素の null、空配列の置き換え | ⑤ |
  | `{{ $x }}`(オプションなし)と LIKE に配列 | ⑤ |
  | `rows()` の null、配列以外、空、行の null、項目がない | ⑤ |
  | LIKE の値の null | ⑤ |
  | LIKE の ESCAPE 句の出力(`? ESCAPE '!'`) | ⑤(どの DB でも同じ文字列のため) |
  | LIKE の値のエスケープと `%` の付加 | ②(SQL Server だけ `[` もエスケープするため、ドライバ名が要る) |
  | 値の型の変換(日時、enum、JSON、cast など。requirements.md 4.2) | ② |
  | `rows()` で `#[Embedded]` のプロパティを指定した場合のエラー | ②(プロパティのアトリビュートを読むため) |

- ✅ **⑤の誤りは `SqlTemplateParameterException` とする**(requirements.md 3.5)。部品ではないテンプレートでの `identifier()` は、テンプレートの誤りなので④で検査する(2.2.2)。
- ✅ **プロパティの参照は、`property_exists()` で存在を確かめ、通常のプロパティアクセス(`$object->{$name}`)で読む**(requirements.md 3.2。`get` フックを通すため)。
  - public でないプロパティと static のプロパティは、エラーとする。public かどうかは `ReflectionProperty` で確かめ、クラスとプロパティ名ごとに結果をキャッシュする。`property_exists()` は private や static のプロパティでも true を返すため(2026-12-16、PHP 8.6.0 で確認。get フックの仮想プロパティ、`stdClass` の動的プロパティ、enum の `value` / `name` も true を返し、public である)。
  - `__get()` には頼らない。DAO の自動実装の型の照合(T2)でも認めない使い方であるため。
  - 初期化されていない readonly のプロパティを読んだ場合は、PHP の `Error` のままとする(requirements.md 3.5 の対象外)。
- ✅ **配列の要素の参照(`[...]`)は、配列だけを対象とする。** `ArrayAccess` を実装したオブジェクトには対応しない。存在は `array_key_exists()` で確かめる(値が null の要素も「ある」とみなす)。
- ✅ **条件の `&&` と `||` は、PHP と同じく短絡評価する。** `{% if $filter !== null && $filter->active %}` のように、左辺で null を除いてから右辺でプロパティを参照する書き方ができるようにするため。
- ✅ **⑤は、④の結果を受け取る。** include は、④で対応付けた部品を、新しい範囲(部品の引数だけを変数とする)で展開する(2026-12-16)。
  - 識別子の引数は、include に書いたリテラルをそのまま SQL に出力する(使える文字は④で検査済み)。
  - 値の引数は、外側の範囲で値を読み、部品の中の変数とする。値を取り出したプロパティの情報も引き継ぎ、部品の中でその変数を使った `BoundValue` の `property` にする(requirements.md 3.2)。
  - 部品の引数の過不足は④で検査済みなので、部品の中では検査しない。
  - 部品の中で起きた誤りは、部品の名前を付けて投げ直す。行番号は部品の中の行のままとする(2.4)。入れ子の部品では、最も内側の部品の名前を付ける。

### 2.4 エラーの位置の表示

- ✅ **エラーには、テンプレートの行番号を付ける。** 解析時のエラーだけでなく、実行時のエラー(LIKE に null を渡した、など)にも付ける。
  - 自動実装では、加えて `クラス名::メソッド名` を付ける。
  - 部品の中で起きたエラーは、部品の名前と、部品の中の行番号を付ける。

### 2.5 部品の結び付け

- ✅ **部品を探すためのクラスの結び付けは、公開 API にしない。** 基底クラスの `Dao` がコンストラクタで行う(requirements.md 3.3)。利用者が呼ぶ場面はないため。方法は 4.6 を参照する。

### 2.6 公開する入口

- ✅ **変換結果の確認(requirements.md 3.2)は、`SqlExecutor::render()` で行い、`RenderedSql`(readonly。`sql` と `bindings`)を返す。** ⑤の結果に、Binding による型の変換を適用した値を返す。

## 3. テンプレートの解析結果のキャッシュ

### 3.1 対象

- ✅ **対象は、手書きの実装のテンプレートである。**
  - 例: `$this->sql->fetchOne(UserRow::class, <<<'SQL' ... SQL, compact('id'))` のように、メソッドの中で渡すテンプレート。
  - 手書きの DAO の部品(`#[Fragment]` を付けた定数)のテンプレートも、同じ仕組みでキャッシュする。
  - DAO の自動実装は、生成時に解析した結果を生成するコードに埋め込むため、対象外である(requirements.md 3.3)。

### 3.2 方式

- ✅ **同じプロセスの中だけで、メモリにキャッシュする。ファイルにはキャッシュしない。**
  - テンプレートの文字列そのものをキーとし、解析結果を配列に保存する。
  - 解析は入力だけで結果が決まる処理であるため、キャッシュしても結果は変わらない。
  - 効果は実行環境によって異なる。
    - PHP-FPM: キャッシュはリクエストごとに消える。効くのは、同じリクエストの中で同じテンプレートを繰り返し実行する場合だけである。
    - Octane など、プロセスが続く環境: プロセスが続くかぎりキャッシュが残るため、ほぼすべての解析を省ける。
- ✅ **ファイルへのキャッシュは行わない。**
  - 理由1: 手書きの実装のテンプレートは、メソッドの中の文字列であり、`explicit-sql:cache` の実行時には集められない。ファイルにキャッシュするには実行時にファイルを書き込むことになり、読み取り専用のファイルシステムで使えなくなる。
  - 理由2: 解析にかかる時間は、DB との往復と比べて小さいと見込まれる(3.4)。実装後に実測し、必要になった場合に追加を検討する。
- ✅ **キャッシュの件数に上限を設け、上限に達したら古いものから捨てる。**
  - 理由: テンプレートを文字列の連結で動的に組み立てると、プロセスが続く環境では、キャッシュが際限なく増えるため。生の SQL の埋め込み機能がないので、通常はテンプレートの種類は有限であるが、念のため上限を設ける。
  - ✅ **上限は1000件とし、上限に達したら登録した順に捨てる**(2026-12-19)。
    - 1件あたりのメモリの量(2026-12-19、PHP 8.6.0 で計測。キーの文字列を含む): 47 bytes の1行の SELECT で約3 KB、306 bytes のテンプレート(JOIN、include、配列の展開、if、LIKE を含む11行)で約12 KB、1,728 bytes のテンプレート(40カラム、if が20個)で約64 KB。構文木を PHP の配列で表すため、テンプレートの文字列の約40倍になる。
    - 1000件あれば、通常のアプリケーションの SQL は全部載る。上限に達しても、中くらいのテンプレートで約12 MB、大きなテンプレートばかりでも約64 MB に収まる。
    - 登録順とする理由: 上限に達するのは、テンプレートを動的に組み立てる場合などに限られ、捨てる順序の差はほとんど出ない。最後に使った順(LRU)は、ヒットするたびに要素を配列の末尾へ移し直す処理が加わるため採らない。
    - 採らなかった案: 上限を設けない。単純だが、テンプレートを動的に組み立てるコードがプロセスの続く環境で動くと、メモリが際限なく増える。
  - ✅ キャッシュは `Internal\Template\TemplateParser` が持つ。部品のテンプレートも同じ `TemplateParser` で解析するため、同じキャッシュに入る。

### 3.3 解析結果と部品の解決の関係

- ✅ **テンプレートの文字列だけで決まる「解析」と、結び付けたクラスによって結果が変わる「部品の解決」を、2段階に分け、1つにまとめてキャッシュしない。**

  | 段階 | キー | 保存するもの | クラスによって変わるか |
  |---|---|---|---|
  | ① 解析 | テンプレートの文字列 | 構文木。include は「部品名と引数」の記録だけを持ち、部品の中身は持たない | 変わらない |
  | ② 部品の解決 | クラスとテンプレートの文字列の組 | include の名前ごとに、どの部品(定数)を使うかの対応 | 変わる |

  - 部品のテンプレート自体の解析結果は、部品の文字列をキーにして①に保存する。
  - 理由: 部品を探す範囲は「結び付けたオブジェクトのクラス」であるため、同じテンプレートの文字列でも、クラスによって埋め込まれる部品が異なる。文字列だけをキーにして部品を埋め込み済みの結果を保存すると、別のクラスから呼んだときに誤った部品が使われる。部品が存在するかの検査も、すり抜けてしまう。
- ✅ **②はキャッシュしない。①だけをキャッシュする**(2026-12-19)。②の処理は、定数の存在、`#[Fragment]` の有無、private でないことの確認であり、アトリビュートの確認にリフレクションを使う。
  - 計測(2026-12-19、PHP 8.6.0): ②は、include がなければ約0.3 µs、include が2つで約25 µs であった。このうち約19 µs は部品のテンプレートの解析であり、①のキャッシュで省ける。残りは include 1つあたり約3.5 µs である(参考: 同じ条件で①は約11〜32 µs、⑤は約2 µs)。
  - 理由: DB との往復(数百 µs 以上)と比べて十分に小さい。キャッシュすると、キー(クラスとテンプレートの文字列の組)と上限を持つキャッシュを、もう1つ管理することになる。必要になれば、後から加えられる。

#### 例: 親クラスの手書きのメソッドを、子クラスが受け継ぐ場合

```php
abstract class SoftDeleteDao extends Dao
{
    #[Fragment]
    protected const VISIBLE = <<<'SQL'
        {{ identifier($alias) }}.deleted_at IS NULL
        SQL;

    // 手書きのメソッド。テンプレートの文字列は、どの子クラスでも同じ
    public function countVisible(): int
    {
        return $this->sql->fetchValue('int', <<<'SQL'
            SELECT COUNT(*) FROM users u WHERE {% include VISIBLE(alias: 'u') %}
            SQL);
    }
}

final class UserDao extends SoftDeleteDao {}   // 親の VISIBLE をそのまま使う

final class AdminUserDao extends SoftDeleteDao
{
    // 部品を上書きする: 停止中の利用者も除外する
    #[Fragment]
    protected const VISIBLE = <<<'SQL'
        {{ identifier($alias) }}.deleted_at IS NULL AND {{ identifier($alias) }}.suspended = false
        SQL;
}
```

```
UserDao::countVisible()      → ... WHERE u.deleted_at IS NULL
AdminUserDao::countVisible() → ... WHERE u.deleted_at IS NULL AND u.suspended = false
```

- 文字列だけをキーにして部品を埋め込み済みの結果をキャッシュすると、先に `UserDao::countVisible()` が呼ばれた後、`AdminUserDao::countVisible()` にもその結果が使われる。停止中の利用者も数えてしまい、エラーにならずに誤った結果を返す。
- 2段階に分けた場合、①の構文木は両者で共有し、②(毎回行う)で `UserDao` には親の `VISIBLE`、`AdminUserDao` には子の `VISIBLE` を対応させる。2つの `VISIBLE` は文字列が異なるため、①にも別々に保存される。

### 3.4 判断の根拠となった見積もり

- 区切りの分割と字句解析だけを行う試作で、535バイトのテンプレートの解析に約 9 µs かかった(2026-12-13、PHP 8.5.13 と 8.6.0 で同程度)。
- 構文木を組み立てる本番の解析器はこの数倍かかると見込み、1回あたり 50〜100 µs 程度と見積もる。
- DB との1往復(0.3 ms〜数 ms)と比べて小さいが、1リクエストで20本の SQL を発行すると 1〜2 ms になる。そのため、キャッシュは設けるが、ファイルへのキャッシュまでは行わない。

## 4. 実行とハイドレーション

`SqlExecutor`、`Internal\Execution\`、`Internal\Binding\`、`Internal\Hydration\`、`Internal\Types\` の設計。

### 4.1 1回の実行の流れ

- ✅ **4つの段階に分ける。**

```
SqlExecutor::fetchAll(UserRow::class, $template, $params)
  ① Template   解析(キャッシュ)→ 部品の解決 → 展開
               → SQL と「バインドする値の一覧」(値、オプション、値を取り出したプロパティ)
  ② Binding    一覧の値を1つずつバインド値に変換する(Types を使う)
  ③ Connection select($sql, $bindings, $useReadPdo, [PDO::FETCH_NAMED])
  ④ Hydration  行ごとにデータクラスを生成する(Types を使う)
```

- ✅ **①と②の例外は、すべて SQL を実行する前に投げる。** テンプレート、パラメータ、バインド値の誤りでは、DB に何も送らない。
- ✅ **①の展開結果には、値だけでなく、値を取り出したプロパティを持たせる。**
  - 理由: `{{ $user->settings }}` のように参照したプロパティの `#[Json]` / `#[JsonListOf]` / `#[Cast]` / `#[Format]` によって、②の変換が変わるため(requirements.md 4.2「逆方向の変換」)。
- ✅ **`render()`(2.6)は①と②を行い、③の前で止める。**

### 4.2 Laravel の接続とのつなぎ方

| メソッド | 呼ぶ API | 補足 |
|---|---|---|
| fetchOne / fetchAll / fetchValue / fetchColumn | `select(..., $useReadPdo, [PDO::FETCH_NAMED])` | 行数とカラム数の検査は、受け取った後で行う |
| fetchIterator | `cursor(..., $useReadPdo, [PDO::FETCH_NAMED])` | 最初の1行をメソッドの中で取り出す。残りはジェネレータで1行ずつ変換して返す |
| execute | `affectingStatement()` | |
| 各 ForWrite 版 | `$useReadPdo` を false にする | 実行後に `recordsHaveBeenModified()` を呼ぶ |

- ✅ **取り出し方は、`select()` / `cursor()` の引数 `$fetchUsing` で `PDO::FETCH_NAMED` を指定する。** 接続の設定は変えない(`illuminate/database` v13.46.0 の Connection.php で、両メソッドが `array $fetchUsing` を受け取ることを確認、2026-12-13)。
- ✅ **FETCH_NAMED は、すべての取得系のメソッドで使う。** fetchValue / fetchColumn でも、カラム名の重複を同じ方法で検出するため。
- ✅ **`SqlExecutor` は、具象クラスの `Illuminate\Database\Connection` に依存する。** `$fetchUsing` 引数と `recordsHaveBeenModified()` は、`ConnectionInterface` にないため。

### 4.3 データクラスの情報(マッピング計画)

- ✅ **データクラスごとに、初めて使ったときに「マッピング計画」を1回だけ組み立てる。**

```
UserRow の計画:
  id          ← カラム id          IntType
  createdAt   ← カラム created_at  DateTimeType(Format なし、nullable でない)
  address     ← Embedded(接頭辞なし) → Address の計画を入れ子で持つ
  settings    ← カラム settings    JsonType(配列)
```

- ✅ **データクラスの構造だけで判定できる誤りは、計画を組み立てるときにすべて検出する。** 型の宣言がない、ユニオン型、同じカラムに複数のプロパティが対応する、Embedded の循環、`#[Ignore]` とほかのアトリビュートの併用、親クラスの private プロパティとの名前の重なりなど。
- ✅ **計画は、同じプロセスの中のメモリにだけキャッシュする。キーはクラス名(JSON の中のクラスの計画は、クラス名と「JSON の中」であること。下記)とし、件数の上限は設けない。**
  - 生成時にファイルへ書き出すことはしない。データクラスは走査の範囲になく、手書きの実装ではどのクラスが使われるかが生成時にわからないため。
  - 上限を設けない理由: クラスの数は有限であり、テンプレートの文字列(3.2)のように動的に増えないため。
- ✅ **計画は、クラスごとの項目の並びとする**(2026-12-18)。項目は2種類ある。
  - 値の項目: プロパティ、変換(TypeHandler。`mixed` なら変換なし)、nullable かどうか、カラムの探し方。
  - 埋め込みの項目(`#[Embedded]`): プロパティ、nullable かどうか、埋め込んだクラスの計画(接頭辞を付けたもの)。
  - カラムの探し方: `#[Column]` があれば、接頭辞を付けた名前と完全に一致するカラム。なければ、接頭辞で始まり、残りをプロパティ名に変換すると一致するカラム。
  - 同じクラスでも、接頭辞が違えば別の計画になる。計画のキャッシュのキーは、外側のクラス名とする(埋め込んだクラスの計画は、外側の計画の一部として持つ)。
- ✅ **結果ごとに、最初の行のカラム名から「対応表」(値の項目ごとのカラム名)を作り、残りの行で使い回す**(2026-12-18。requirements.md 4.2「カラム名とプロパティ名の対応」)。
  - 対応表を作るときに行うこと: 値が配列のカラムがないか(カラム名の重複)を確かめる。すべてのカラム名を、接頭辞ごとにプロパティ名に変換して値の項目に対応付ける。1つのカラムが2つの項目に対応する場合、2つのカラムが1つの項目に対応する場合、カラムが見つからない項目がある場合は、例外とする。
  - 結果のカラムの並びは、行によって変わらないため、対応表は1回作れば足りる。`fetchIterator` でも、最初の行で作る。
  - 経緯: 当初は「各行で、計画の各項目のカラムを探し、余分なカラムは見ない」としていた。しかし、カラム名からプロパティ名への変換は逆にたどれず(`address_line1` も `address_line_1` も `addressLine1` になる)、項目からカラム名を決められないため、結果のカラム名の側から対応を決める形に改めた。
- ✅ **各行で行う処理は、次だけとする。**
  1. 計画の各項目について、対応表のカラムの値を取り出し、変換し、設定する。
  2. nullable の埋め込みの項目は、対応するカラムがすべて NULL なら null を設定する。
  3. 余分なカラムは見ない。
- ✅ **クラス**(2026-12-18): `Internal\Hydration\` に置く。
  - `PlanBuilder`: 計画を組み立ててキャッシュする。型から変換を選ぶ処理(`TypeResolver`)は、データクラスのプロパティと、`fetchValue` / `fetchColumn` の型の文字列で共有する。
  - `ResultMapper`: 計画と対応表から作り、1行をデータクラスに変換する。
  - `Hydrator`: SqlExecutor が使う入り口。結果の全行、1行ずつ、型の文字列の値の変換を行う。
- ✅ **例外**(2026-12-18。requirements.md 3.5): 計画を組み立てるときの誤りは `DataClassDefinitionException`、対応表を作るときと各行の変換の誤りは `ResultMappingException` とする。`ConversionFailure` は、クラス名、プロパティ名、カラム名を付けて `ResultMappingException` に包む。プロパティへの設定で起きた `TypeError` は包まない。
- ✅ **JSON のデータクラスへの変換**(2026-12-19。requirements.md 4.2「JSON」)
  - 変換のクラス(`JsonObjectType`。TypeHandler を実装する)は `Internal\Hydration\` に置き、PlanBuilder が選ぶ。Types は Hydration を知らず、依存の向きは Hydration → Types のままとなる。
  - JSON の中のクラスの計画は、カラムの計画とは別に作る(キャッシュのキーはクラス名と「JSON の中」であること)。違いは、入れ子の `#[Json]` / `#[JsonListOf]` が解析済みの値を受け取ることと、同じ名前のカラムの検査(値が配列かどうか)をしないことだけである。
  - JSON の中のクラスの計画は、外側の計画を組み立て終えてから、順に組み立てる(組み立て中の状態を入れ子にしないため)。自分自身を `#[Json]` / `#[JsonListOf]` で含むクラス(コメントの返信の木など)も、組み立て済みの計画を使い回すので、終わる。定義の誤りは、外側の計画を組み立てるときにすべて見つかる。`JsonObjectType` は、計画を使うときに PlanBuilder から受け取る。
  - JSON の中のオブジェクトの対応表(キー → 値の項目)は、キーの並びをキーにしてキャッシュする。JSON のオブジェクトごとにキーの並びは変わりうるが、同じ形のオブジェクトが繰り返されることが多いため。
  - JSON の中の日時は、ドライバ名の代わりに `Context::JSON_DRIVER`(`json`)を持つ `Context` で変換し、DatabaseDateTime がこの名前に共通の形(requirements.md 4.2)を割り当てる。
  - 経緯: 4a(2026-12-18)では、JSON のデータクラスへの変換を後に回し、`#[Json]` をクラスの型などに付けた場合は定義の誤りとしていた。
- ✅ **値の設定には `ReflectionProperty::setValue()` を使う。** 通常の代入と同じく、`set` フックを通す(requirements.md 4.2「継承、トレイト、プロパティフック」)。インスタンスは `newInstanceWithoutConstructor()` で生成する。
  - 計測(2026-12-13、PHP 8.6.0、10個のプロパティを持つクラス、1行あたり): `newInstanceWithoutConstructor()` 0.04 µs、`setValue()` 0.40 µs、`setRawValue()` 0.48 µs、スコープに結び付けたクロージャ 0.26〜0.39 µs。方式による差は1行あたり 0.2 µs 程度で、選択の決め手にはならない。
- ✅ `fetchValue('?int', ...)` などの型の文字列も、型の文字列をキーにして変換の計画をキャッシュする。

### 4.4 型ごとの変換(Types)

- ✅ **型の系統ごとに1つのクラスとし、読み込みと書き込みの両方向の変換を持たせる。**

```php
/** @internal */
interface TypeHandler
{
    public function fromDatabase(mixed $value, Context $ctx): mixed;                  // 読み込み
    public function toDatabase(mixed $value, Context $ctx): int|string|bool|null;   // 書き込み
}
```

| クラス | 対象 |
|---|---|
| IntType / FloatType / StringType / BoolType | プリミティブ型 |
| DateTimeType | `DateTimeImmutable`、`DateTime`、Carbon の各クラス |
| LocalDateType など | brick/date-time の4つの型 |
| DecimalType | `BcMath\Number` |
| BackedEnumType | BackedEnum |
| JsonType | `#[Json] array`(カラムの値。JSON の文字列を解析する) |
| DecodedJsonType | JSON の中の `#[Json] array`(外側の JSON を解析した結果の配列を受け取る) |
| JsonObjectType(`Internal\Hydration\`) | `#[Json]` のデータクラス、`#[JsonListOf]` のデータクラスの配列 |
| DatabaseValueType / CastType | 利用者が定義した変換 |
| MixedType | `mixed`(変換しない) |

- ✅ **`Context` には、DB のドライバ名とアプリケーションのタイムゾーンを持たせ、`SqlExecutor` が接続ごとに持つ。**
  - 理由: 日時の受け入れる書式は DB のドライバごとに異なる(requirements.md 4.2)。マッピング計画をドライバごとに分けず、実行時に `Context` で切り替える。
- ✅ **どの TypeHandler を使うかは、1回だけ決めて保存する。**
  - 読み込み: マッピング計画を組み立てるときに、宣言された型とアトリビュートから決める。
  - 書き込み: 値の実際の型から決める(requirements.md 4.2 の表)。プロパティから取り出した値は、そのプロパティの `#[Json]` / `#[JsonListOf]` / `#[Cast]` / `#[Format]` を優先し、プロパティごとにキャッシュする。
    - クラス全体のマッピング計画は使わない。パラメータに渡すオブジェクトはデータクラスとは限らず(検索条件のクラスなど)、データクラスとしての検査(型の宣言がないなど)を適用すべきでないため。
- 計測(2026-12-18、PHP 8.6.0、1つの値あたり): 日時の読み込みで、小数秒とオフセットの有無を見分けて書式を選ぶ処理の負荷。存在しない日付を例外にするための `getLastErrors()` の確認は、どの場合も含む。
  - 基準(`createFromFormat('!Y-m-d H:i:s')` だけで読む): 約 0.79 µs。参考: `ReflectionProperty::setValue()` は約 0.03 µs。
  - 正規表現で形を確かめてから書式を選ぶ場合: +31%(小数秒もオフセットもない値)〜 +79%(両方ある値)。
  - 19文字なら固定の書式で読み、それ以外は20文字目以降の文字で見分ける場合(正規表現を使わない): 小数秒もオフセットもない値で +11%。小数秒やオフセットのある値では、その書式で直接読む場合に比べて +17〜26%(1つの値あたり 0.08〜0.27 µs)。
  - 固定の書式だけで読む方式は、現実には選べない。PostgreSQL は同じカラムでも行によって小数秒の桁数が変わり、カラムの精度もライブラリにはわからないため。
  - 結論: 正規表現を使わない方式で実装する。
  - 解析そのものを安くする方法も試したが、速くならなかった。時間の大部分は日時のオブジェクトを作ること(約 0.39 µs)にかかる。文字列を位置で切り出して `setDate()` / `setTime()` で組み立てると +38%、`sscanf()` で読むと +43%、brick/date-time の `LocalDateTime::of()` は約 0.86 µs だった。`new DateTimeImmutable($v)` は -12% だが、`'tomorrow'` なども受け入れるため使えない(requirements.md 4.2)。
  - ✅ **日時の書式を、ライブラリの設定(グローバルな書式)で固定する機能は設けない**(2026-12-18)。
    - 理由: 削れるのは見分ける処理(よくある値で約 0.08 µs、約10%)だけで、効果が小さい。PostgreSQL の小数秒を持つカラムには使えない。設定と `#[Format]` の優先順位など、ルールが増える。
- ✅ **TypeHandler には null を渡さない。** null の扱い(nullable なら null、そうでなければ例外。書き込みではそのままバインドする)は、呼び出し側(Hydration、Binding)が行う(2026-12-17。requirements.md 4.2 の `DatabaseValue` と `Caster` と同じ規則)。
  - 例外: JSON のカラムの変換(JsonType、JsonObjectType)は、値が JSON の `null`(文字列 `'null'`)なら null を返す(2026-12-19。requirements.md 4.2「JSON」)。解析するまで null かどうかがわからないため、変換の中で判断する。nullable の判定は、SQL の NULL と同じく呼び出し側(ResultMapper)が、変換の結果が null かどうかで行う。
    - 採らなかった案: 呼び出し側が、変換の前に文字列 `'null'` かどうかを調べる。空白を含む `' null '` なども JSON の `null` であり、解析の規則を変換の外に重ねることになる。
- ✅ **TypeHandler は、変換の失敗を内部の例外 `Internal\Types\ConversionFailure` で伝える。** 呼び出し側が受け止め、位置の情報を付けて公開の例外に包み直す(2026-12-17)。
  - Binding は `SqlTemplateParameterException`(テンプレートの行番号と、値を取り出したプロパティを付ける。requirements.md 3.5)に包む。Hydration は `ResultMappingException`(カラム名とプロパティを付ける。4.3)に包む。
  - 理由: 型の変換は、どこから呼ばれたかを知らない。行番号やカラム名は、呼び出し側だけが持つため。
  - `ConversionFailure` は外に出ない前提だが、ほかの例外と同じく `ExplicitSqlException` を実装する(requirements.md 3.5)。
- ✅ **JsonType は、配列への変換だけを持つ。** データクラス(とその配列)への変換は、マッピング計画を使うため、Hydration に置く(2026-12-19。4.3)。
  - 採らなかった案: Types の JsonType が計画を受け取って変換する。配置は素直だが、Types が Hydration に依存し、1.2 の依存の方向と逆になる。
- ✅ **変換クラス(`Caster`)のインスタンスは、クラスごとに1つだけ生成して使い回す。** 変換クラスは状態を持たないクラスに限るため(requirements.md 4.2)。
- ✅ **`cast()` のクラスの検査(存在と、`Caster` の実装。requirements.md 4.2)は、④の部品の解決で行う**(2026-12-17)。③でクラスと行番号を集め、④でリフレクションを使って確かめる。部品の存在の確認と同じく、PHP のクラスを調べる処理を④にまとめるため。

### 4.5 バインド値への変換(Binding)

- ✅ **`Internal\Binding\Binder` が、⑤の `BoundValue` の一覧を、バインド値の一覧(`list<int|string|bool|null>`)に変換する**(2026-12-18)。`SqlExecutor` が接続ごとに1つ持ち、`Context` は呼び出しのたびに渡す。
- ✅ **1つの値の変換の順序**
  1. 値を取り出したプロパティがあれば、そのアトリビュート(`#[Json]` / `#[JsonListOf]` / `#[Cast]` / `#[Format]` / `#[Embedded]`)を読む。2つ以上あれば例外とする(オプションがあっても検査する。プロパティの定義の誤りであるため)。
  2. 変換のオプション(`format()` / `json()` / `cast()`)があれば、それで変換し、プロパティのアトリビュートは使わない(requirements.md 4.2)。
  3. なければ、プロパティのアトリビュートで変換する。アトリビュートもなければ、値の実際の型で変換する(requirements.md 4.2 の表)。
  4. LIKE のオプションでは、3. の結果が文字列であることを確かめ、エスケープして `%` を付ける。
  - null は、TypeHandler に渡さずに、そのままバインドする(4.4)。`#[Embedded]` のプロパティは、値が null でも例外とする(中のプロパティを参照すべきことに変わりはないため)。
- ✅ **値の実際の型による選択**: int / string / bool はそのまま返す(TypeHandler を通さない。最も多い値で、変換が要らないため)。float は FloatType で文字列にする。オブジェクトは、クラスごとに選んだ TypeHandler を保存して使い回す(`DatabaseValue` を実装していれば DatabaseValueType、BackedEnum なら BackedEnumType、日時なら DateTimeType など)。対応しないクラスも、例外にすることを保存する。
  - 配列(`...$ids` の要素や `rows()` の項目に入れた配列)、値を持たない enum、リソースなどは例外とする。
- ✅ **プロパティのアトリビュートは、プロパティごと(`クラス名::プロパティ名`)に1回だけ読み、保存する。** 宣言されていないプロパティ(`stdClass` の動的なプロパティなど)は、アトリビュートなしとして扱う。
  - 読むのはアトリビュートだけで、プロパティの型は見ない(4.4。パラメータに渡すオブジェクトは、データクラスとは限らないため)。
- ✅ **書式ごとの TypeHandler(`format()` と `#[Format]`)は、日時の種類と書式の組ごとに保存する。** 変換クラスの CastType は、クラスごとに保存する(4.4)。
- ✅ **LIKE のエスケープは、`%`、`_`、`!` の前に `!` を付ける。ドライバが `sqlsrv` の場合は `[` にも付ける**(requirements.md 3.2)。`strtr()` で1回で置き換える。
- ✅ **JSON への変換は、`Internal\Binding\JsonEncoder` が、値をたどって JSON にできる値に置き換えてから `json_encode()` する**(2026-12-19。requirements.md 4.2)。バインドできる型のオブジェクトは Binder と同じ変換を使い、それ以外のオブジェクトは、Hydration の計画(JSON の中の計画)に従ってデータクラスとして変換する。
  - Binder は、コンストラクタで PlanBuilder を受け取り(省略すれば作る。Hydrator と共有すれば計画のキャッシュも共有できる)、JsonEncoder を作る。クラスごとの変換の選択とそのキャッシュは Binder が持ち、JsonEncoder にはその選択の処理(`Closure`)を渡して共有する。
    - 採らなかった案: 選択とキャッシュを別のクラス(`ObjectConverter` など)に分ける。1つのメソッドとキャッシュのために、クラスを増やすほどではないため。
  - 値を持たない enum は、データクラスでもないため、バインドと同じメッセージで例外とする。`stdClass` などデータクラスとして使えないクラスは、読み込みと同じ `DataClassDefinitionException` とする。
  - データクラスのプロパティの値は、型が int / float / string / bool ならそのまま、mixed と入れ子の `#[Json]` / `#[JsonListOf]` なら値をたどって置き換え、それ以外はプロパティの TypeHandler の `toDatabase()` で変換する(コンテキストは、バインドと同じ接続のもの)。
  - 経緯: 当初(2026-12-18)は、データクラスの書き込みを作るまでの暫定として、値の中のオブジェクトを `array_walk_recursive()` で探して例外にしていた。
- ✅ **変換の失敗(`ConversionFailure`)は、`SqlTemplateParameterException` に包み直す。** 行番号と部品の名前は `BoundValue` から、メッセージの主語は値を取り出したプロパティ(`App\UserRow::$settings`)から作る(4.4)。

### 4.6 SqlExecutor の内部の構成(Execution)

2026-12-19 に決めた。

- ✅ **公開の `SqlExecutor` は薄い入口とし、実行の流れ(4.1)は `Internal\Execution\Executor` に置く。** `SqlExecutor::internal()` は、この `Executor` を返す(5.2)。
  - `Executor` の実行系のメソッドは、テンプレートの文字列ではなく、④の結果(2.2.2)を受け取る。`SqlExecutor` は、テンプレートの文字列を①〜③(キャッシュ)、④、ドライバとの照合(2.2.1)にかけてから渡す。生成したコードは、生成時に解決と照合を済ませた結果を渡す。
  - 理由: 手書きの実装と自動実装が、③の実行と④の変換を同じ処理で行うため(requirements.md 3.3)。生成したコードから渡す値の形(エラーの表示用のメソッド名など。5.2)は、Generation を実装するときに合わせる。
- ✅ **キャッシュを持つ部品は、プロセスで1つの `Internal\Execution\Engine` にまとめ、`Engine::shared()` で得る。** 対象は、`TemplateParser`(解析結果のキャッシュ。3章)、`FragmentResolver`、`Expander`、`Binder` と `Hydrator`(計画のキャッシュを共有する。4.5)、`#[Connection]` の読み取り結果のキャッシュ(下記)。
  - 理由: DAO は取得するたびに作り直す(requirements.md 3.3)ため、`SqlExecutor` のインスタンスごとにキャッシュを持つと効かない。キャッシュの内容は入力(テンプレートの文字列、クラスの定義)だけで決まるため、共有しても結果は変わらない。コンテナのない場面でも `new SqlExecutor(...)` だけで使え、公開のコンストラクタに内部のクラスが現れない。
  - 採らなかった案: 内部のオブジェクトをコンテナのシングルトンとして登録し、`SqlExecutor` のコンストラクタで受け取る。依存は明示的になるが、公開のコンストラクタに `@internal` のクラスが現れ、コンテナのない場面では利用者がそれを作って渡す必要がある。
  - これはコンテナへのアクセスではなく、ライブラリの内部の状態であるため、「依存はコンストラクタで注入する」という規約(.claude/rules/php.md)の対象外とする。静的なアクセスは `Engine::shared()` の1か所に限る。
- ✅ **`SqlExecutor` のコンストラクタは、`(Connection $connection, DatabaseManager $databases, \DateTimeZone $timezone)` とする**(6.2)。`Context`(4.4)は、接続のドライバ名(`getDriverName()`。設定を読むだけで、DB には接続しない)とタイムゾーンから作る。
- ✅ **DAO への結び付け(2.5)は、`Dao` のコンストラクタが `SqlExecutor::forDao(static::class)` を呼び、返った `SqlExecutor` を `$this->sql` に入れる。** `forDao()` には `@internal` を付ける。
  - `forDao()` は、`#[Connection]` を読み、指定があって今の接続名と異なれば、`DatabaseManager` でその接続を得る。そのうえで、部品を探すクラスを結び付けた、新しい `SqlExecutor` を返す。元の `SqlExecutor` は変えない。
  - `#[Connection]` は、クラス自身、親クラス、すべてのインターフェースから探す(requirements.md 3.3)。異なる接続名が2つ以上あれば `DaoDefinitionException` とする。結果(接続名または null)は、`Engine` にクラスごとにキャッシュする。
  - 結び付けを `SqlExecutor` のメソッドとする理由: 公開のコンストラクタは内部の `Executor` を受け取らないため、別の接続と結び付けを持つ `SqlExecutor` を作れるのは `SqlExecutor` 自身だけである。
- ✅ **fetchIterator は、`cursor()` のジェネレータから最初の1行を取り出してから、残りを1行ずつ変換するジェネレータを返す。** 0行でも、データクラスの定義の誤りは検出する(fetchAll と同じ)。
- ✅ **ForWrite 版は、SQL を実行した直後(結果を変換する前)に `recordsHaveBeenModified()` を呼ぶ。** 変換で例外になっても、書き込み用の接続で SQL を実行したことは変わらないため。fetchIteratorForWrite では、最初の1行を取り出した後に呼ぶ。
  - execute は、Laravel の `affectingStatement()` が、影響を受けた行が1行以上あれば `recordsHaveBeenModified()` を呼ぶ(`illuminate/database` v13.48.0 で確認、2026-12-19)。ライブラリでは呼ばない。

## 5. DAO の生成

`Internal\Generation\` の設計。利用者から見える振る舞いは requirements.md 3.3 で定める。

### 5.1 処理の流れ

- ✅ **5つの段階に分ける。**

```
① 走査     設定したディレクトリの PHP ファイルを列挙し、トークンの解析でクラス名を得る
② 読み込み  候補のクラスをオートローダーで読み込み、リフレクションで #[AutoImplement] を確かめる
③ 検査     宣言の検査、テンプレートの解析、部品の解決、型の照合(T2)
④ 生成     実装クラスのコードを書き出す
⑤ 走査結果  DAO の一覧、生成したファイル、依存するファイル、ライブラリのバージョンを書き出す
```

- ✅ **①の走査では、ファイルを実行しない。** `PhpToken::tokenize()` で `namespace` と `class` / `interface` の宣言を読み、クラス名を得る。
  - 理由: ファイル名や PSR-4 の規則からクラス名を推測すると、規則に従わない配置で誤るため。
  - 前段の絞り込みとして、文字列 `ExplicitSql` を含まないファイルは読み飛ばす。DAO は必ず `ExplicitSql\` の名前を `use` するか完全修飾名で書くため、取りこぼさない。
- ✅ **②で読み込めないクラスは、読み飛ばす**(requirements.md 3.3。2026-12-20)。`class_exists()` などがオートローダーで読み込めなければ、DAO ではないものとして扱う。

### 5.2 生成するコードの形

```php
<?php
declare(strict_types=1);
// 生成: explicit-sql v1.0.0@44f8c01… / 元: App\Dao\UserDao。編集しないこと
namespace ExplicitSql\Generated\App\Dao;

/** @internal */
final class UserDao extends \App\Dao\UserDao
{
    #[\Override]
    public function findById(int $id): ?\App\Rows\UserRow
    {
        return $this->sql->internal()->fetchOne(\App\Rows\UserRow::class, self::EXPLICIT_SQL['findById']['resolution'], ['id' => $id], false, self::EXPLICIT_SQL['findById']['method']);
    }

    private const array EXPLICIT_SQL = [
        'findById' => [
            'method' => 'App\\Dao\\UserDao::findById',   // エラーの表示用(2.4)
            'source' => <<<'SQL'
                SELECT u.id, u.name FROM users u
                WHERE {% include VISIBLE(alias: 'u') %} AND u.id = {{ $id }}
                SQL,
            'resolution' => [ /* ④の結果。部品の解析結果も含む */ ],
        ],
    ];
}
```

- 🔶 **生成するコードは、読めることを優先して整える**(2026-12-20)。解析結果は、短い配列の構文で字下げして書き、配列を含まない配列は1行にまとめる(`var_export()` の出力は `array (` と深い字下げで読みにくいため)。メソッドの本体は1行の呼び出しとする。
  - 先頭のコメントには、ライブラリのバージョン(5.6)と、元のクラス名を書く(例: `// 生成: explicit-sql v1.0.0@44f8c01… / 元: App\Dao\UserDao。編集しないこと`)。元のファイルのパスは書かない(当初の例では書いていた)。絶対パスは環境(開発者の PC、Docker のビルド)ごとに変わり、生成物の差分が出るため。

- ✅ **生成するクラスの名前は、`ExplicitSql\Generated\` に元の完全修飾名を続けたものとする。** クラスは `final` とする。
  - 理由: 元のクラスとの対応がわかるため。また、`ExplicitSql\` の下に置くことで、`@internal` の API を同じ名前空間の根から使う形になり、PHPStan に指摘されない。
  - インターフェースで宣言した場合は、`final class ... extends \ExplicitSql\Dao implements \App\Dao\UserDao` とする。
- ✅ **ファイルの先頭には、常に `declare(strict_types=1);` を入れる。** 理由は requirements.md 3.3。
- ✅ **解析結果とテンプレートの文字列は、1つのクラス定数 `EXPLICIT_SQL` にまとめる。**
  - メソッドごとに定数を作らない理由: 親クラスの部品(`VISIBLE` など)と名前が衝突しうるため。親クラスやインターフェースに `EXPLICIT_SQL` という定数がある場合は、生成時にエラーとする。
  - テンプレートの文字列は Nowdoc で書く。コメント(`//` / `/* */`)で書くと、テンプレートの中の `?>` や `*/` でコードが壊れるため。Nowdoc の終端の記号は、テンプレートに現れないものを選ぶ。
- ✅ **部品は、生成時に解決して構文木に埋め込む。** 生成したクラスは `final` で、部品を探すクラスが固定されるため、結果は生成時に決まる。
  - ✅ 埋め込むのは④の結果(2.2.2。テンプレートの解析結果、include の対応、解決した部品の解析結果)をそのままとする(2026-12-20)。`Executor` の実行系のメソッドが受け取る形と同じにし、手書きの実装と同じ処理を通すため(4.6)。当初の例では、部品を構文木に直接埋め込んだ `tree` としていたが、展開(⑤)の処理を2通りにしないため改めた。
  - 部品を探すクラスは、`#[AutoImplement]` を付けたクラス(またはインターフェース)とする。生成するクラスはそれを継承(または実装)し、部品を上書きしないため、結果は同じである。親クラスで宣言した抽象メソッドでも同じとする(部品を探す範囲は、結び付けたオブジェクトのクラスであるため。2.5)。
- ✅ **実行時の誤りには、メソッド名を付ける**(2.4)。生成したコードは、`Executor` の実行系のメソッドに `元のクラス名::メソッド名` を渡す。`Executor` は、`SqlTemplateParameterException` を、メソッド名を付けて投げ直す(2026-12-20)。
- ✅ **生成時の配列の展開とドライバの照合**(2.2.1)では、DAO の接続名(`#[Connection]`。なければ既定の接続)からドライバ名を得る。Generation は、接続名からドライバ名を返す処理(`\Closure(?string): string`)を受け取る。設定から引く処理は、サービスプロバイダが渡す(6章)。
- ✅ **メソッドの宣言は、リフレクションから書き写す。** 引数の型、既定値(定数式だけ。requirements.md 3.3)、戻り値の型を書く。型のクラス名は完全修飾名(先頭に `\`)とし、`self` / `parent` は宣言したクラスの名前に置き換える。
- ✅ **解析結果を受け取る API は、`$this->sql->internal()` が返す `Internal\` のクラスとする。** `internal()` には `@internal` を付ける(requirements.md 3.3)。

### 5.3 型の照合(T2)

- ✅ **構文木をたどりながら、変数ごとの「その位置での型」を持って照合する。**
  - `{% if $x !== null %}` の内側、`=== null` の `else` の側、`&&` の右辺では、`$x` の型から null を除く。
- ✅ **型は、`ReflectionType` から作る内部の型の表現(名前、nullable、ユニオン)で扱う。** プロパティの参照(`$x->prop`)は、宣言した型のクラスをリフレクションで調べる。
- ✅ 部品に値の引数を渡す場合は、渡す変数の型を、部品の中の照合の初期状態とする。
- ✅ **null の判定による絞り込みは、値の参照(変数とその経路。`$filter->name` など)ごとに持つ**(2026-12-20)。`{% if $filter->name !== null %}` の内側では、`$filter->name` を null を除いた型として照合する。
  - 絞り込みの規則: `!== null` は真の側、`=== null` は偽の側で絞り込む。`!` は真偽を入れ替える。`&&` は、真の側で両方の絞り込みを合わせ、右辺は左辺の真の側で照合する。`||` は、偽の側で両方の絞り込みを合わせ、右辺は左辺の偽の側で照合する。
- ✅ **配列の要素の参照(`$x['key']`)から先は、型を「不明」として照合しない**(requirements.md 3.3)。
- ✅ **戻り値の型の検査は、requirements.md 3.3 の規則のとおりに行う**(FetchOne は nullable でクラスを代入できる、FetchAll / FetchColumn は `array`、FetchIterator は `iterable` / `Traversable` / `Iterator` / `Generator`、FetchValue は指定した型を代入できる、Execute は `int` か `void`)。FetchValue の「代入できる」は PHP の規則に従う(同じ型、親クラスやインターフェース、`mixed`、int から float)。

### 5.3.1 Generation の部品(2026-12-20)

| クラス | 役割 |
|---|---|
| `Internal\Generation\DaoGenerator` | 1つの DAO の検査と生成の入口。生成したコードか、誤りの一覧を返す |
| `Internal\Generation\MethodSpec` | 自動実装するメソッドの情報(実行の種類、クラスや型、テンプレート、引数) |
| `Internal\Generation\TypeChecker` | 型の照合(T2)。④の結果を、引数の型を持ってたどる |
| `Internal\Generation\DeclaredType` | 宣言した型の内部の表現(型の名前の集合と nullable) |
| `Internal\Generation\CodeWriter` | 生成するコードの組み立て |
| `Internal\Generation\ClassScanner` | ①② ファイルの列挙、トークンの解析、`#[AutoImplement]` の確認 |
| `Internal\Generation\DependencyCollector` | 依存するファイルの収集(5.5) |
| `Internal\Generation\DevelopmentBuild` | 開発環境の、起動時の走査と差分の生成(5.5) |
| `Internal\Generation\CacheBuild` | `explicit-sql:cache` の走査と生成(6.3) |
| `Internal\Generation\DaoRegistry` | 起動時に、走査結果のファイルを読むか、開発環境の生成を行うかを決める |
| `Internal\Generation\DaoEntries` | 走査と生成の結果(DAO ごとの生成物のファイルか誤り)。サービスプロバイダが紐付けに使う |
| `Internal\Generation\BuildSettings` | 走査と生成の設定(設定ファイル、ライブラリのバージョン、接続名からドライバ名を返す処理) |
| `Internal\Generation\FileWriter` | 生成物のファイルの書き込み(一時ファイルと `rename()`) |

- 🔶 **走査結果のファイルの形**(2026-12-20)。いずれも、PHP の配列を返すファイル(`return [...];`)とし、`require` で読む(opcache に載る)。
  - 本番環境(`generated.manifest`): `['version' => バージョン, 'daos' => [DAO のクラス => 生成したクラスのファイル(generated.classes からの相対パス)]]`。誤りのある DAO は、`explicit-sql:cache` が失敗するため含まない。
  - 開発環境(`generated.development` の `manifest.php`): バージョン、走査するディレクトリ、走査したファイルごとの更新日時と DAO の一覧、DAO ごとの生成したクラスのファイル(または定義の誤り)と依存するファイルの更新日時。生成したクラスは、同じディレクトリの `classes/` に置く。
  - 生成したクラスのファイルは、元の DAO のクラス名の名前空間をディレクトリにしたパスとする(`App/Dao/UserDao.php`)。
- 🔶 **開発環境で生成物を書き込めない場合**は、書く前に、ディレクトリに書き込めるかを確かめる(2026-12-20)。Laravel は PHP の警告を例外に変えるため、書いてから失敗を知る方法では、起動時に例外が出てしまう。書き込めない DAO は、取得したときに `DaoGenerationException` を投げる。開発環境の走査結果のファイルを書けない場合は、誤りにしない(次の起動で走査し直すだけのため)。
- 確認(2026-12-20、testbench-core v11.8.0): testbench は、パッケージのサービスプロバイダを登録した後で `defineEnvironment()` を呼ぶ。実際の Laravel では設定の読み込みがサービスプロバイダより先であるため、テストでは `resolveApplicationConfiguration()` で設定を入れる。

### 5.4 生成したクラスの読み込みとコンテナへの紐付け

- ✅ **`spl_autoload_register()` で、走査結果のクラスの対応表を使うオートローダーを登録する。**
  - 理由: 生成物の置き場所は Composer の設定の外にあるため。オートローダーにすれば、`instanceof` やリフレクションからも通常のクラスとして扱える。
- ✅ **DAO は、`bind()`(解決のたびに新しいインスタンスを作る)で紐付ける。** `singleton` にはしない。
  - 理由: DAO は状態を持たず、生成の負荷は小さい。Octane などプロセスが続く環境で、古い接続を持ち続けるおそれもない。
- ✅ **`#[Connection]` の接続は、紐付けでは扱わない。** 基底クラス `Dao` のコンストラクタが、部品を探すための結び付け(2.5)と同時に、クラス自身、親クラス、インターフェースの `#[Connection]` を読んで接続を切り替える(requirements.md 3.3)。読み取った結果はクラスごとにキャッシュする。
  - 当初はコンテキストに応じた紐付け(`when(生成したクラス)->needs(SqlExecutor::class)`)で注入する案だったが、手書きだけの具象クラスの DAO で指定が無視されるため、改めた。
- ✅ **走査の範囲外の DAO を要求された場合の案内(requirements.md 3.3)は、走査結果のファイルがないとき(開発環境)だけ、`beforeResolving(Dao::class, ...)` で行う。**
  - コールバックの中では、紐付けがあれば何もせずに戻る。紐付けがなく、`#[AutoImplement]` が付いている場合に、走査の設定を案内する例外を投げる。
  - 計測(2026-12-13、`illuminate/container` v13.46.0、PHP 8.6.0): 型を指定したコールバックを1つ登録すると、コンテナの解決1回あたり約 0.19 µs 増えた(1.17 µs → 1.36 µs)。Laravel は、型を指定したコールバックがあると、すべての解決で `is_subclass_of()` を呼ぶため。
  - 本番環境で登録しない理由: 負荷は小さいが、利用頻度の高いコンテナの解決すべてに処理が加わることは避けたい。走査の設定の誤りは、ほぼ開発中に気づけるため。
  - 対象は抽象クラスの DAO だけとなる。インターフェースは `Dao` の子ではないため、Laravel のエラーのままとなる。

### 5.5 開発環境での再生成

- ✅ **起動のたびに、走査するディレクトリのファイルの一覧と更新日時を、前回の走査結果と比べる。** 追加、変更、削除されたファイルだけ、トークンの解析をやり直す。
- ✅ **同じ秒の変更を見逃さないように、走査を始めた時刻(秒)を走査結果に記録する**(2026-12-30。requirements.md 3.3)。記録した更新日時が、前回の走査を始めた時刻以上のファイルは、更新日時が同じでも変更されたものとみなす。走査するファイルの一覧と、DAO の依存するファイルの両方に適用する。
  - 正しさ: ファイルの更新日時は、その値を読んだ時点(走査を始めた後)より前の秒である。記録した更新日時が走査を始めた時刻より前の秒なら、読んだ後に変更されると、更新日時は必ず変わる。同じ秒(以上)の場合だけ、更新日時が変わらない変更がありうる。
  - 記録する時刻は、解析や生成をやり直したときだけ、その起動で走査を始めた時刻に改める。何も変わらなければ前回の時刻のままとし、走査結果を書き直さない(起動のたびに書き込まないため)。前回のまま使ったファイルは、記録した更新日時が前回の時刻より前であり、新しい時刻よりも前であるため、判定は変わらない。
  - ファイルを変更した秒の中の起動では、そのファイルについて解析や生成をやり直し続ける。次の秒になれば落ち着く。
  - 時刻は PHP の `time()` で取る。ファイルシステムの時計が PHP の時計より1秒以上遅れている環境では、同じ秒の変更を見逃しうる。進んでいる場合は、生成し直す回数が増えるだけである。
  - 採らなかった案: 生成物や走査結果のファイルの更新日時と比べる(Blade の方式)。ファイルシステムの時計どうしで比べられるが、何も変わらない起動では走査結果を書き直さないため、同じ秒のファイルを毎回やり直し続ける。また、書いた時刻はファイルを読んだ時刻より後になるため、読んだ直後の同じ秒の変更を見逃しうる。
  - 採らなかった案: 内容のハッシュ、ファイルの大きさを比べる(requirements.md 3.3)。
- ✅ **依存するファイルには、生成中に参照したクラスのファイルをすべて含める。** 親クラス、トレイト、インターフェースに加え、引数の型のクラス、結果のデータクラス、`cast()` の変換クラスなど。
  - 理由: 型の照合(T2)では、引数のクラスのプロパティや結果のデータクラスも調べる。これらが変わったときに照合し直さないと、生成時に検出するはずの誤りが実行時まで見逃されるため。
  - ✅ **依存するクラスは、DAO からリフレクションでたどって集める**(2026-12-20)。たどるものは次のとおりとし、見つけたクラスからも同じようにたどる。
    - 親クラス、トレイト、インターフェース
    - メソッドの引数と戻り値の型のクラス、プロパティの型のクラス
    - クラス、メソッド、プロパティのアトリビュートのクラスと、その引数に書いたクラス名(`#[FetchOne(UserRow::class, ...)]` の `UserRow`、`#[Cast(MoneyCaster::class)]` の `MoneyCaster` など)
    - テンプレートと部品の `cast()` に書いた変換クラス
  - PHP の組み込みのクラス(ファイルがないもの)と、`vendor/` の下のクラスは、たどらない(requirements.md 3.3)。`vendor/` の場所は、Composer のオートローダーのクラス(`Composer\Autoload\ClassLoader`)のファイルの場所から求める。
  - 採らなかった案: DAO の継承の範囲(親クラス、トレイト、インターフェース)だけを見る。単純だが、引数のクラスやデータクラスを変えても照合し直さず、requirements.md の決定と食い違う。
- ✅ **ファイルは、一時ファイルに書いてから `rename()` で置き換える。** 同時に来たリクエストが、書きかけのファイルを読まないようにするため。
- ✅ 削除された DAO の生成物は削除する。

### 5.6 ライブラリの更新への対応

- ✅ **走査結果に、生成したライブラリのバージョンを記録する。** 生成したコードは `Internal\` の API を呼ぶため、ライブラリの更新後は動かなくなるおそれがある。
  - ✅ **バージョンは、Composer の `InstalledVersions` の pretty version とコミットの参照を `@` でつないだ文字列とする**(例: `v1.0.0@44f8c01…`。2026-12-20)。
    - pretty version は、タグから入れた場合はタグ名(`v13.48.0`)、ブランチから入れた場合は `dev-main` などになる。参照は、インストールしたソースのコミットのハッシュである。ブランチから入れた場合、pretty version は更新しても変わらないため、参照も含める。
    - `InstalledVersions` は、Composer が `vendor/composer/installed.php` に書き込んだ値を読むだけであり、起動のたびに比べても負荷はほぼない。
    - 値が変わるのは `composer install` / `update` を実行したときである。このライブラリ自身の開発中はコミットしても変わらないため、生成物を作り直すときは `explicit-sql:clear` で消す。利用者のアプリケーションでは、ライブラリは Composer で入れ替わるため、この問題は起きない。
    - 確認(2026-12-20、Composer 2.11.3、PHP 8.6.0): `brick/date-time` は `0.10.4` と `44f8c016…`、`laravel/framework` は `v13.48.0` と `f0d2a18f…`、このリポジトリ自身は `dev-main` と、`composer install` した時点のコミット(最新のコミットではない)が返った。
    - 採らなかった案: ライブラリの `src` の内容のハッシュ(開発中の変更にも追従するが、起動のたびに計算すると重い)。手で上げる定数(負荷はないが、上げ忘れると古い生成物で動く)。
  - 開発環境: バージョンが異なれば、すべて生成し直す。
  - 走査結果のファイルがある場合(本番環境): バージョンが異なれば、`php artisan explicit-sql:cache` の実行を案内する例外を投げる(投げる時点は 5.7)。
    - 「作り忘れても動作は変えない」(requirements.md 3.3)とは状況が異なる。古い生成物が残っており、動作が壊れうるため、例外とする。

### 5.7 誤りを報告する時点

- ✅ **起動時には例外を投げない。** 生成の誤り、バージョンの食い違い、生成物を書き込めないこと(読み取り専用のファイルシステムなど)は、その DAO に「取得したら、記録した誤りを例外として投げる」紐付けをしておき、コンテナから取得したときに投げる(requirements.md 3.3)。
  - 開発環境では、誤りのない DAO は通常どおり生成して紐付ける。
  - `explicit-sql:cache` は、すべての誤りを一覧にしたメッセージで `DaoGenerationException` を投げる。既存の生成物には触れない。終了コードではなく例外とする理由は requirements.md 3.3(`optimize` が終了コードによる失敗を表示しないため)。

## 6. Laravel との統合

サービスプロバイダ、設定ファイル、Artisan コマンドの設計。Laravel 13(v13.46.0)のソースで、`ServiceProvider::optimizes()` と `AboutCommand::add()` があること、`about` の「Cache」の欄に Config / Events / Routes / Views が並ぶことを確認した(2026-12-14)。

### 6.1 設定ファイル `config/explicit-sql.php`

```php
return [
    // 走査するディレクトリ。既定値はなし(requirements.md 3.3)
    'scan_directories' => [
        // app_path('Dao'),
    ],

    // 生成物の置き場所。既定値は Laravel の慣習に合わせる(requirements.md 3.3)
    'generated' => [
        'manifest'    => base_path('bootstrap/cache/explicit-sql.php'),  // 走査結果(本番環境の目印)
        'classes'     => base_path('bootstrap/cache/explicit-sql'),      // 生成したクラス(本番環境)
        'development' => storage_path('framework/explicit-sql'),         // 開発環境の生成物
    ],
];
```

- ✅ **キーは `scan_directories` と `generated` の2つとする。**
  - `scan_directories`: 走査の対象であることを名前に含める。`directories` だけでは何のディレクトリかわからないため。Laravel の設定のキーの慣習に合わせ、スネークケースとする。
  - `generated`: 生成物の置き場所であることを示す。要件で使っている「生成物」と一致させる。
  - 検討した他の名前:
    - `paths`: Laravel の `config/view.php` では、`paths` は入力(テンプレートを探すディレクトリ)を意味し、出力は `compiled` である。出力先の意味で使うと取り違えやすい。
    - `output`: 範囲が広く、何の出力かわからない。
    - `cache`: Laravel の慣習(`config:cache`、`bootstrap/cache`)には一致するが、本番環境では「なくても動く一時的なもの」と読まれやすい。
    - `compiled`: 走査結果(DAO の一覧)はコンパイルの結果とは言いにくい。`build` は、開発環境では実行時に作るため合わない。
  - `generated` の中の `classes` は、中身が生成したクラスであることを示す。
- ✅ 設定ファイルは `php artisan vendor:publish --tag=explicit-sql-config` で公開する。ライブラリの既定値は `mergeConfigFrom()` で合わせる。

### 6.2 サービスプロバイダ `ExplicitSql\ExplicitSqlServiceProvider`

- ✅ **register() で行うこと**
  1. 設定を読み込む(`mergeConfigFrom()`)。
  2. `SqlExecutor` の作り方を登録する。既定の接続、接続を切り替えるための `DatabaseManager`、アプリケーションのタイムゾーンを注入する。
  3. 走査結果を用意する。`generated.manifest` があれば読み込む(本番環境)。なければ、走査と差分の生成を行う(開発環境。5.5)。
  4. 生成したクラスのオートローダーを登録し、DAO ごとに `bind()` で紐付ける(5.4)。誤りのある DAO には、取得したら例外を投げる紐付けをする(5.7)。
  5. 開発環境だけ、`beforeResolving(Dao::class, ...)` で走査の範囲外の案内を登録する(5.4)。
- ✅ **boot() で行うこと**
  1. Artisan のコマンドを登録する(コンソールで実行している場合だけ)。
  2. `optimizes('explicit-sql:cache', 'explicit-sql:clear')` で、`php artisan optimize` / `optimize:clear` に組み込む。
  3. `AboutCommand::add('Cache', 'Explicit SQL', ...)` で、走査結果のファイルの有無を CACHED / NOT CACHED と表示する(Laravel の表示に合わせる)。

### 6.3 Artisan コマンド

| コマンド | 動作 |
|---|---|
| `explicit-sql:cache` | すべてを走査して生成する。誤りがあれば、一覧をメッセージにした `DaoGenerationException` を投げる(終了コードは 1)。その場合、既存の生成物には触れない。成功した場合は、生成したクラスを書き終えてから、最後に走査結果を書き出す |
| `explicit-sql:clear` | 走査結果、生成したクラス、開発環境の生成物を削除する |
| `explicit-sql:make-migration` | SQL で書くマイグレーションのファイルを作る(7.2) |

- ✅ **走査結果は最後に書き出す。** 走査結果のファイルがあれば生成したクラスが揃っている、という状態を保つため。走査結果のファイルの有無で本番環境かどうかを判定するため(requirements.md 3.3)、書きかけの状態を本番環境と取り違えないようにする。

### 6.4 実際のアプリケーションでの確認

testbench では、パッケージの自動検出、`optimize`、`about`、HTTP のリクエストでの動作を確かめられないため、実際の Laravel のアプリケーションに入れて確かめた(2026-12-20、laravel/laravel の雛形、laravel/framework v13.48.0、PHP 8.6.0、PostgreSQL 17)。ライブラリは Composer の path リポジトリで入れた。

| 項目 | 結果 |
|---|---|
| パッケージの自動検出 | `package:discover` の一覧と `bootstrap/cache/packages.php` に載った |
| 設定の公開 | `vendor:publish --tag=explicit-sql-config` で `config/explicit-sql.php` ができた |
| マイグレーション | `explicit-sql:make-migration` で作ったファイルを `migrate` で実行し、テーブルができた |
| 開発環境の生成 | Artisan のコマンドと HTTP のリクエスト(`php artisan serve`)の両方で、`storage/framework/explicit-sql` に生成物ができた。依存するファイルは DAO と行のクラスだけで、vendor とライブラリは除かれていた |
| 開発環境の再生成 | DAO のテンプレートを書き換えると、次の実行で反映された |
| 走査の範囲外の案内 | 範囲外の DAO を要求すると、案内の例外になった |
| `about` | 生成物がなければ NOT CACHED、`optimize` の後は CACHED と表示された |
| `optimize` | explicit-sql の行が DONE になり、本番環境の動作になった(テンプレートを書き換えても反映されない) |
| `optimize:clear` | 生成物が消え、開発環境の動作に戻った |
| `config:cache` との併用 | `optimize` の中で設定をキャッシュした状態でも動いた |
| 誤りのある DAO での `optimize` | explicit-sql の行が FAIL になり、誤りの一覧が出て、終了コード 1 になった。既存の生成物は残った。終了コードで失敗を返していたときは DONE と表示され、終了コード 0 になったため、例外に改めた(requirements.md 3.3) |
| バージョンの食い違い | 走査結果のバージョンを書き換えると、DAO を取得したとき(Artisan のコマンドと HTTP の両方)に `DaoGenerationException` になった。ほかの Artisan のコマンドは動き、案内どおり `explicit-sql:cache` を実行すると直った |

## 7. マイグレーション

`ExplicitSql\SqlMigration` の設計。利用者から見える書き方は requirements.md 6章で定める。Laravel 13(v13.46.0)の `Migrator` で、次を確認した(2026-12-14)。
- マイグレーションのファイルが返したオブジェクトを複製(`clone`)して使い、接続(`getConnection()`)、`$withinTransaction`、`up()` をオブジェクトから読む。
- 対象は `*_*.php` のファイルだけである(`.sql` のファイルは、Laravel の仕組みに手を入れないと読めない)。

### 7.1 基底クラス

```php
abstract class SqlMigration extends \Illuminate\Database\Migrations\Migration
{
    public $withinTransaction = false;   // requirements.md 6章。利用者が true にできる

    public function up(): void
    {
        // static::SQL がない、private、文字列でも配列でもない、空白だけなら MigrationDefinitionException
        // 配列なら、空、list でない、要素が文字列でないか空白だけでも MigrationDefinitionException
        // (すべての要素を検査してから、実行を始める)

        // Laravel の Migrator は、マイグレーションを無名クラスのインスタンスとして読み込み、
        // up() を引数なしで呼ぶため、コンストラクタでもメソッドでも注入できない。
        // そのため、コンテナから取得する(requirements.md 2章)。
        $connection = Container::getInstance()
            ->make(ConnectionResolverInterface::class)
            ->connection($this->getConnection());

        foreach ($statements as $sql) {   // 文字列なら1つだけ。配列なら先頭から順に
            $connection->unprepared($sql);
        }
    }

    public function down(): never
    {
        throw new RollbackNotSupportedException(...);   // requirements.md 6章、3.5
    }
}
```

- ✅ **SQL は `unprepared()`(`PDO::exec()`)で実行する。**
  - PostgreSQL 17 での確認(2026-12-14、Laravel の既定の `EMULATE_PREPARES => false`):

    | | `statement()`(prepare して実行) | `unprepared()`(`PDO::exec`) |
    |---|---|---|
    | `CREATE INDEX CONCURRENTLY`、`VACUUM` | 動く | 動く |
    | 2文を書いた場合 | DB のエラー | 動く(検出できない) |
    | CHECK 制約の中の jsonb の `?` | エラー(`??` と書く必要がある) | 動く |

- ✅ **`$withinTransaction` を false にして、トランザクションで包まない**(requirements.md 6章)。PostgreSQL 17.12 で、`artisan migrate` から `CREATE INDEX CONCURRENTLY` のマイグレーションが動き、同じ文をトランザクションで包むと `cannot run inside a transaction block` になることを確認した(2026-12-19、Laravel v13.48.0)。
- ✅ **配列の要素は、1つずつ `unprepared()` に渡す**(2026-12-27)。要素を連結して1回で送ることはしない。
  - 理由: 1回で送ると、途中で失敗したときにどこまでが実行されたかが DB によって異なり(PostgreSQL だけは暗黙に1つのトランザクションになる。requirements.md 6章)、クエリログにも1つの文字列としてしか残らないため。要素ごとに送れば、どの DB でも、失敗した要素より前は実行済み(包まない場合)となり、クエリログで失敗した要素がわかる。
  - ✅ 定義の誤りは、実行を始める前にすべての要素について検査する。途中の要素の誤りで、前の要素だけが実行された状態にならないようにするため。
- ✅ **定数 `SQL` は、リフレクション(`getReflectionConstant()`)で読み、検査する**(2026-12-19)。private であることを見分けて、利用者に伝わるメッセージにするため(`static::SQL` では、private の定数は「ない」と区別できない)。
  - Laravel の `unprepared()` の引数は `literal-string` と宣言されている。定数の値は利用者がソースコードに書いたものであるため、`@var literal-string` として渡す。
- ✅ **接続は、`up()` の中で `Container::getInstance()->make(ConnectionResolverInterface::class)` から取得する。** コンストラクタで注入できないため、requirements.md 2章で許容する場合に当たる。理由をコードのコメントに書く。
  - 採らなかった案: ファサード(`DB::`)は、2章で使わないとしている。サービスプロバイダが静的なプロパティに接続の解決役を渡す方式(Eloquent の `Model::setConnectionResolver()`)は、コンテナの中身を全体で共有する状態として持つことになるため採らない。

### 7.2 ファイルを作るコマンド

- ✅ `explicit-sql:make-migration` は、Laravel の `MigrationCreator` を使い、雛形だけを差し替える。
  - ✅ コマンドのクラスは `Internal\Console\MakeMigrationCommand` とし、Laravel の `Illuminate\Console\Command` を継承する(2026-12-19)。Laravel の `MigrateMakeCommand` は継承しない。`--create` / `--table` などの不要なオプションと、表の名前の推測(`TableGuesser`)まで受け継ぐため。
  - ✅ 雛形は、ライブラリの `stubs/migration.stub` に置く。`MigrationCreator` は、コンストラクタで受け取ったディレクトリに `migration.stub` があればそれを使う(`illuminate/database` v13.48.0 で確認、2026-12-19)。そのため、コマンドの中で、ライブラリの `stubs` ディレクトリを渡した `MigrationCreator` を作る。
    - コンテナに登録された `migration.creator` は使わない。アプリケーションの `stubs` ディレクトリを見るため、利用者が `stub:publish` で公開した Schema Builder の雛形が使われてしまう。
  - 名前の扱いと、置き場所(`--path` / `--realpath`。既定は `database/migrations`)は、Laravel の `make:migration` と同じにする(名前は `Str::snake(trim(名前))`)。
  - コマンドの登録は、サービスプロバイダ(6.2)で行う。

## 8. ライブラリのテスト

### 8.1 単体テストと結合テスト(2026-12-21)

- ✅ **テストを2つのスイートに分ける。**

  | スイート | 置き場所 | 実行 | DB |
  |---|---|---|---|
  | default | `tests/`(`tests/Integration/` を除く) | `composer test` | SQLite のメモリ上の DB だけ |
  | integration | `tests/Integration/` | `composer test:integration` | 5つの DB(PostgreSQL、MySQL、MariaDB、SQL Server、SQLite) |

  - 理由: `composer test` は変更のたびに実行するため、DB のコンテナがなくても速く通るようにする。結合テストも、変更した後に通すものに含める(CLAUDE.md)。
  - 採らなかった案: `composer test` に含める(DB が立っていないと失敗し、遅くなる)。接続できない DB をスキップする(黙って飛ばされ、通ったように見える)。
- ✅ **結合テストでは、DB によって変わる点を確かめる。** requirements.md で「確認した」と書いた振る舞いを、回帰テストとして残す。
  - ライブラリが SQL を生成する箇所: LIKE の ESCAPE 句、空の配列の IN 句の置き換え、`rows()` による一括 INSERT。
  - ドライバの出力に依存する箇所: 日時の型の読み込みと書き込み、JSON の中の日時、bool、数値(int、float、decimal)、同じ名前のカラムの検出(`PDO::FETCH_NAMED`)、`fetchIterator`、ForWrite 版、`execute` の行数。
  - 生成した ID の取得(`RETURNING` / `OUTPUT` / `LAST_INSERT_ID()`)。ドキュメントに載せる書き方が動くことを確かめる(requirements.md 11章)。
  - マイグレーション: `unprepared()` で複数の文を実行できること、トランザクションで包まないこと(PostgreSQL の `CREATE INDEX CONCURRENTLY`)、配列の定数の要素を順に実行すること、途中の要素で失敗したときに前の要素が残るか(既定と `$withinTransaction = true` の場合。DB によって異なる)。
  - DB によらない振る舞い(テンプレートの構文、データクラスの定義の誤りなど)は、単体テストで確かめ、結合テストでは繰り返さない。
- ✅ **接続先は、phpunit.xml.dist の環境変数で指定する。** 既定値は devcontainer の値とし、環境変数で上書きできる(`force="false"`)。
  - テスト用の DB(`explicit_sql_test`)がなければ、テストの初めに作る。表はテストごとに作り直す。
- 1つのテストのメソッドを、データプロバイダで5つの DB について実行する。期待する値が DB によって異なる場合は、テストの中で DB ごとに書き分ける。
