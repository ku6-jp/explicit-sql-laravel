# Explicit SQL

Laravel 用の、SQL を隠さないデータアクセスライブラリ(`explicit-sql/laravel`、名前空間 `ExplicitSql\`)。Eloquent の代わりとして使う。
思想は「DB がアプリケーションの本体であり、SQL を隠さない」。詳細は docs/requirements.md の0章を参照する。

## 文書

| 文書 | 内容 |
|---|---|
| docs/requirements.md | 要件。利用者から見える振る舞いと、その理由(ステータス: 確定) |
| docs/design.md | 設計。利用者から見えない内部の作り方(ステータス: 確定) |
| README.ja.md、docs/guide/ja/、CHANGELOG.ja.md | 利用者向けのドキュメント(使い方)と変更履歴の日本語版。原本 |
| README.md、docs/guide/、CHANGELOG.md | 利用者向けのドキュメントと変更履歴の英語版。日本語版を AI で翻訳したもの(作者は確認していない) |
| CONTRIBUTING.md | 開発の手順、コマンド、Mago の運用 |
| .claude/rules/php.md | PHP のコーディングの規約(人も読む) |

- 実装は requirements.md と design.md に従う。食い違いや抜けに気づいたら、実装で吸収せずに報告する。
- 仕様を変える場合は、先に文書を更新する。利用者から見える振る舞いは requirements.md、内部の作り方は design.md に書く。設計を決める中で利用者から見える振る舞いが決まった場合は、requirements.md にも書く。
- 利用者から見える振る舞いを変えた場合は、README.ja.md と docs/guide/ja/ も同じ変更の中で直す(requirements.md と一緒に保守する)。
- 利用者から見える変更をしたら、CHANGELOG.ja.md の「Unreleased」に書く(リリースのときに、バージョンと日付の見出しに移す)。
- 利用者向けのドキュメントは、日本語版を先に直し、同じ変更の中で英語版(README.md、docs/guide/、CHANGELOG.md)も訳し直す。英語版の各ページの先頭には、AI で翻訳したもので作者は確認していないこと、食い違う場合は日本語版が正しいことを記載する(requirements.md 11章)。
- 文書では、決めた理由と、採らなかった案とその理由も残す。方針を変えた場合は「経緯」として残す。
- 文書の凡例: ✅ 確定 / 🔶 暫定(要確認) / ❓ 未決。
- 文書と会話は日本語で書く。文書は「である」調で書く。

## 仕様の決め方

- 仕様は利用者と対話して決める。私(Claude)が勝手に確定しない。
- 利用者の案が一般に良くないとされるものであれば、指摘する。曖昧な点には助言する。選択肢を示すときは、推奨案とその理由を添える。
- 選択肢から選んでもらえる質問は、なるべく質問の UI(AskUserQuestion)で尋ねる(見やすいため)。推奨案を最初の選択肢にする。
- 利用者が重視していること:
  - 推奨と強制を区別する(規約にとどめるか、ライブラリで検査するか)。
  - ルールを増やさない。
  - 明示的であること。暗黙の動作やマジックを避ける。
  - 実行時の負荷をかけてまで親切にしない。
- 事実(PHP や Laravel の挙動、ツールの動作など)は、推測で書かずに実際に動かして確かめる。文書には、確認した日付とバージョンを書く(例: 「2026-12-14、PHP 8.6.0 で確認」)。

## 環境とコマンド

- PHP 8.6 以上、Laravel 13 以上。開発環境は devcontainer(PHP 8.6.0)。DB は PostgreSQL 17、MySQL 9、MariaDB 13、SQL Server 2022 のコンテナと SQLite(ホスト名は `explicit-sql-laravel-postgres`、`explicit-sql-laravel-mysql`、`explicit-sql-laravel-mariadb`、`explicit-sql-laravel-sqlsrv`。ユーザーとパスワードは phpunit.xml.dist)。
- コマンド: `composer test`(PHPUnit の単体テスト)、`composer test:integration`(5つの DB の結合テスト)、`composer lint` / `composer format` / `composer format:check` / `composer analyze`(Mago)。
- 変更した後は、test、test:integration、lint、format:check、analyze がすべて通ることを確かめる。
- Mago の指摘は、error と warning を残さない。help は見たうえで、必要なら直す。note は見なくてよい(重大度の意味は CONTRIBUTING.md)。
  - help は、コードを読んで簡単にできるかを検討する。直さないと決めたものは `.claude/mago-help-review.md` に値とともに記録し、記録にないものと値が変わったものだけを検討し直す。
  - 規則の重大度を変えたり無効にしたりする場合は、利用者に確認する。
- テストは PHPUnit を使う(Pest は使わない)。
- 静的解析、lint、整形は Mago を使う。mago.toml を編集するときは `.claude/rules/mago.md` に従う。
- 開発環境に Python はない(PHP のライブラリであり、使う処理がないため入れていない)。ファイルの編集は Edit を使い、まとめて置き換える場合は Perl(`perl -pi`)か PHP のスクリプトを使う。

## Git

- 当面は、利用者がコミットする。
- 明示的に指示されない限り、Git の状態を変えるコマンド(`add`、`commit`、`restore`、`reset`、`stash`、`checkout`、`switch`、`branch`、`tag`、`push` など)は実行しない。
- 状態を変えないコマンド(`status`、`log`、`diff`、`show`、`blame` など)で参照するのは構わない。

## コーディングの規約

- PHP のコーディングの規約は `.claude/rules/php.md` にまとめている(PHP のファイルを扱うときに読み込まれる)。規約を変えるときは、このファイルを直す。
