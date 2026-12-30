# 変更履歴

[English](CHANGELOG.md) | 日本語

このプロジェクトの主な変更を記録する。形式は [Keep a Changelog](https://keepachangelog.com/ja/1.1.0/) に、バージョンの付け方は [Semantic Versioning](https://semver.org/lang/ja/) に従う。1.0.0 より前は、マイナーバージョンでも互換性のない変更がありうる。

## [Unreleased]

## [0.2.0] - 2026-12-30

### 追加

- マイグレーションの定数 `SQL` を文字列の配列にして、1つのマイグレーションに複数の文を書けるようにした。要素を先頭から順に1つずつ実行する。途中で失敗したときにまとめて巻き戻すには、`$withinTransaction = true` を指定する(PostgreSQL と SQL Server で効く)。

### 変更

- ドキュメント: マイグレーションの「1ファイル1文」の規約を、「文字列1つ(配列の要素1つ)に1文」に改めた。複数の文を1つのトランザクションで実行できないという記述は不正確だったため、`$withinTransaction` の使い方に改めた。

### 修正

- 開発環境で、DAO を生成した後の同じ秒の中で変更したファイルが、次にファイルを変更するまで反映されなかった。前回の走査を始めた時刻と同じ秒か、それより後に更新されたファイルは、次の起動でも変更されたものとみなすようにした。

## [0.1.0] - 2026-12-23

最初のリリース。

### 追加

- `SqlExecutor` による SQL の実行(`fetchOne`、`fetchAll`、`fetchValue`、`fetchColumn`、`fetchIterator`、`execute` と、それぞれの `ForWrite` 版)と、実行せずに確かめる `render`。
- SQL のテンプレート: 値の埋め込み(常にバインド値にする)、LIKE のエスケープ、配列の展開(IN 句)、行の展開(一括 INSERT)、条件分岐、候補からの選択(`match`)、部品(`include`)、`verbatim`。
- データクラスへの結果のマッピングと、プロパティの型による値の変換(日時、brick/date-time の型、BackedEnum、`BcMath\Number`、JSON、`DatabaseValue`、`#[Cast]`、`#[Embedded]` など)。
- DAO の自動実装(`#[AutoImplement]`): メソッドのアトリビュートに書いた SQL から実装クラスを生成し、テンプレートの変数と引数の名前と型を生成時に照合する。抽象クラスとインターフェースで宣言できる。
- `#[Connection]` による DAO ごとの DB 接続の指定。
- SQL で書くマイグレーション(`SqlMigration`、`explicit-sql:make-migration`)。
- 本番環境のための生成物の作成と削除(`explicit-sql:cache`、`explicit-sql:clear`。`optimize` / `optimize:clear` からも実行される)。
- 対応する DB: PostgreSQL、MySQL、MariaDB、SQL Server、SQLite。

[Unreleased]: https://github.com/ku6-jp/explicit-sql-laravel/compare/v0.2.0...HEAD
[0.2.0]: https://github.com/ku6-jp/explicit-sql-laravel/compare/v0.1.0...v0.2.0
[0.1.0]: https://github.com/ku6-jp/explicit-sql-laravel/releases/tag/v0.1.0
