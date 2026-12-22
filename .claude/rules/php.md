---
paths:
  - "**/*.php"
---

# PHP のコーディングの規約

このプロジェクトの PHP のコーディングの規約は、このファイルにまとめる(人も読む。CONTRIBUTING.md から案内している)。

- すべての PHP ファイルに `declare(strict_types=1);` を書く。
- 文字コード、改行、インデントなどは .editorconfig に従う(UTF-8、LF、スペース4個)。
- 内部実装は `ExplicitSql\Internal\` に置き、`@internal` を付ける(requirements.md 3.5)。
- 依存はコンストラクタで注入する。コンテナに直接アクセスしない。
  - 注入できない場合だけ `Container::getInstance()->make(...)` を許容し、注入しない理由をコメントに書く。
  - ファサード(`DB::` など)と、コンテナにアクセスするヘルパー関数(`app()` / `resolve()` など)は使わない。
  - 詳細は requirements.md 2章。
- 公開 API の PHPDoc は、利用者側の PHPStan / Psalm / IDE が標準で解釈できる書き方にする(ジェネリクスなど。requirements.md 3.1、8章)。
- `extends` と `implements` に書くクラスとインターフェースは、完全修飾名で書く(`extends \LogicException`、`implements \ExplicitSql\Exceptions\ExplicitSqlException`)。同じ名前空間のものも同じとする。そのための `use` は書かない。
  - それ以外の箇所でも、ファイルの中で1回しか出てこないクラスは、`use` せずに完全修飾名で書くことを推奨する(Doc コメントの型も1回と数える)。
  - 理由: `use` はある意味で別名を付けることになり、読む人は「この名前は何を指すか」を先頭の `use` と対応させる必要がある。1回しか出てこないなら、その場に完全修飾名を書くほうが認知の負荷が低い。
  - ツールでは検査しない(Mago に該当する規則がない。mago.toml を参照)。
- コメントと Doc コメントは、基本的に日本語で書く(コードを管理するのは1人の想定のため)。例外のメッセージは英語で書く(requirements.md 3.5)。
  - 例外: `config/explicit-sql.php` のコメントは英語で書く。`vendor:publish` で利用者のアプリケーションにコピーされ、利用者が読むファイルであるため。配布物に含まれない文書(requirements.md など)は参照せず、ガイド(英語版)の URL を書く(2026-12-22)。
- null を許す型は、型が1つなら `?T`、複数の型なら `T|S|null`(null を最後に置く)と書く。PHP のコードと Doc コメントの両方で同じとする。
  - 例: `?string`、`?class-string`、`?array{class-string, string}`、`array<string, ?int>`、`int|string|null`。
  - 理由: 複数の型を組み合わせる場面は少なく、`?T` のほうが見た目が簡潔で、PHP で長く使われてきた書き方であるため。`T|null` に統一すれば複数の型の場合と書き方がそろうが、少ない場面のために多い場面を冗長にしない。
  - PHP のコードでは、Mago の整形がこの形に直す(mago.toml の `null-type-hint`。`string|null` は `?string` に、`null|int|string` は `int|string|null` になる)。Doc コメントの中は整形の対象外のため、規約として守る。Mago の静的解析は、Doc コメントの `?T` も解釈する(2026-12-17、Mago 1.66.3 で確認)。
- 定数、プロパティ、メソッドの引数、メソッドの戻り値には、Doc コメントを書く。識別子の名前でわかるものも省略しない(どれを省略するかの判断をなくすため)。
  - メソッドには、概要の1行を必ず書く。`@param` はすべての引数に説明つきで書く。`@return` は `void` / `never` とコンストラクタを除いて説明つきで書く。テストのメソッドも同じとする。
  - Mago の `missing-docs` で、定数、プロパティ、メソッド、関数、enum のケースに Doc コメントがあることを検査する(warning)。引数ごとの `@param`、`@return` の有無までは検査しないため、そこは規約として守る。
  - アトリビュートを付けたクラス定数(`#[Fragment]` の部品など)では、Doc コメントの前に `// @mago-expect lint:missing-docs` を書く。
    ```php
    // @mago-expect lint:missing-docs
    /** 削除されていないことの条件 */
    #[\ExplicitSql\Attributes\Fragment]
    protected const string ACTIVE = '...';
    ```
    - 理由: Mago の lint は、アトリビュートの前にある Doc コメントを認めず、`missing-docs` とする。後ろに置けば認めるが、Mago の整形が Doc コメントをアトリビュートの前に移すため、両立しない。Mago の不具合とみられる。プロパティとメソッドでは起きない(2026-12-16、Mago 1.66.3 で確認)。PHP のリフレクションは、どちらの位置の Doc コメントも読める(PHP 8.6.0 で確認)。
    - lint には規則ごとの `ignore` も `excludes` もないため、該当する定数ごとに抑える。Mago が直れば、抑えが使われずに `unfulfilled-expect` となるので、外す時期に気づける。
- 値の種類(ノードの種類の定数など、型で取りうる値が限られるもの)で分ける `switch` には、すべての case を書いたうえで、`InternalErrorException` を投げる `default` を書く。`default` の中(`throw` の直前)に `// @mago-expect analysis:unreachable-switch-default` を付け、その理由をコメントに書く。
  ```php
  default:
      // 種類は型で限られており、すべての case を書いている。case を書き忘れると、この expect が満たされず Mago が警告する
      // @mago-expect analysis:unreachable-switch-default
      throw new \ExplicitSql\Exceptions\InternalErrorException('Unknown node type.');
  ```
  - 理由: `default` がないと、すべての種類を扱ったのか、書き忘れなのかを読み取りにくいため。
  - Mago は、値の型から case が尽くされているかを判断し、尽くされていれば `default` を到達しないもの(`unreachable-switch-default`、error)とする。case を書き忘れると `default` に到達しうるため、`@mago-expect` が満たされずに `unfulfilled-expect`(warning)となり、書き忘れに気づける。値を返さない `switch` では、`missing-return-statement` による検出が働かないため、この仕組みが唯一の検出になる(2026-12-16、Mago 1.66.3 で確認)。
  - `@mago-expect` を `default:` の前に書くと、Mago の整形が直前の case の中身として字下げするため、`default:` の中に書く。
  - `default` の中では、`switch` の値の型が `never` になるため、例外のメッセージに値を使わない(使うと `docblock-type-contradiction` になる)。
  - 取りうる値が型で限られない `switch`(トークンの種類のうち一部だけを扱う場合など)では、`default` に実際に到達しうるため、`@mago-expect` は付けない。
- クラスの要素は、定数 → プロパティ → コンストラクタ → メソッドの順に並べる。メソッドは public → protected → private の順とし、同じ可視性の中は処理の流れや関連の強さで並べる(データプロバイダは、それを使うテストの直前に置く)。
  - ツールでは検査しない。Mago の整形の `sort-class-methods` は、同じ可視性の中をアルファベット順に並べ替え、処理の流れの順を崩すため使わない(Mago 1.66.3 で確認)。
