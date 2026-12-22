# 開発ガイド

Explicit SQL(`explicit-sql/laravel`)を開発する人のための手順と規約。ライブラリの使い方は README(日本語版は README.ja.md)を参照する。

## 文書の役割

| 文書 | 内容 |
|---|---|
| [docs/requirements.md](docs/requirements.md) | 要件。利用者から見える振る舞いと、その理由 |
| [docs/design.md](docs/design.md) | 設計。利用者から見えない内部の作り方 |
| CONTRIBUTING.md(この文書) | 開発の手順と規約 |

仕様を変える場合は、先に requirements.md / design.md を更新する。利用者から見える振る舞いを変えた場合は、利用者向けのドキュメントも同じ変更の中で直す。

利用者向けのドキュメントと変更履歴は、英語版(README.md、docs/guide/、CHANGELOG.md)と日本語版(README.ja.md、docs/guide/ja/、CHANGELOG.ja.md)がある。利用者から見える変更をしたら、CHANGELOG.ja.md の「Unreleased」に書く。リリースの日付は、JST(日本時間)でタグを打った日を書く。原本は日本語版である。日本語版を直したら、同じ変更の中で英語版も訳し直す(英語版は AI で翻訳したもので、作者は確認していない。requirements.md 11章)。

## 開発環境

VS Code の Dev Containers で開く。構成は [.devcontainer/](.devcontainer/) にある。

- PHP 8.6(`php:8.6-fpm-trixie`)と Composer
- 結合テストで使う DB(接続先は [phpunit.xml.dist](phpunit.xml.dist) の環境変数。環境変数で上書きできる)

  | DB | ホスト名 | ユーザー |
  |---|---|---|
  | PostgreSQL 17 | `explicit-sql-laravel-postgres` | `postgres` |
  | MySQL 9 | `explicit-sql-laravel-mysql` | `root` |
  | MariaDB 13 | `explicit-sql-laravel-mariadb` | `root` |
  | SQL Server 2022 | `explicit-sql-laravel-sqlsrv` | `sa` |

  SQLite はメモリ上の DB を使う。テスト用の DB(`explicit_sql_test`)は、結合テストが作る。

Dev Containers を使わずに Docker を直接操作する場合は、`.devcontainer/bin/` のスクリプトを使う。

| スクリプト | 動作 |
|---|---|
| `build.sh` | イメージを作り直す(Dockerfile を変えた後に実行する) |
| `up.sh` | コンテナを作成して起動する |
| `exec.sh` | 開発用のコンテナにシェルで入る |
| `down.sh` | コンテナを停止して削除する |

コンテナに入ったら、依存をインストールする。

```sh
composer install
```

## コマンド

`composer list` でも、説明つきで一覧を表示できる。

| コマンド | 動作 |
|---|---|
| `composer lint` | Mago で lint を実行する(src は mago.toml、tests は mago-tests.toml の設定で) |
| `composer format` | Mago で整形する(ファイルを書き換える) |
| `composer format:check` | 整形が必要なファイルを表示する(書き換えない) |
| `composer analyze` | Mago で静的解析を実行する |
| `composer test` | PHPUnit で単体テストを実行する(DB は SQLite のメモリ上の DB だけ。DB のコンテナがなくても通る) |
| `composer test:integration` | PHPUnit で、5つの DB に接続する結合テスト(`tests/Integration/`)を実行する(design.md 8.1) |

## 静的解析とフォーマッター

[Mago](https://mago.carthage.software/) を使う(lint、整形、静的解析)。

- 設定は [mago.toml](mago.toml)。既定の規則を基本とし、結果を見ながら調整する。
  - テストの lint だけは、[mago-tests.toml](mago-tests.toml) を使う。mago.toml を受け継ぎ、メソッドの数や複雑さの指標を無効にしている(テストは振る舞いごとにメソッドやデータを並べるため、これらの指標が当てはまらない)。
  - Mago の lint には、規則ごとにディレクトリを除く設定がないため、設定ファイルを分けている。`composer lint` は、src を mago.toml で、tests を mago-tests.toml で検査する。整形と静的解析は、mago.toml だけを使う。
  - エディタの拡張機能などで `mago lint` を直接実行すると、tests も mago.toml で検査され、複雑さの help が表示される。
- 指摘の重大度ごとに、次のように扱う。error と warning は残さない。
  - mago.toml の `minimum-fail-level` で、lint と静的解析は warning 以上の指摘があれば失敗する。

  | 重大度 | 意味 | 扱い |
  |---|---|---|
  | error | 動作に問題が出るもの | 残さない |
  | warning | コーディングの健全性のために直すべきもの | 残さない |
  | help | 見たうえで、必要と思ったら直すもの | 判断して直す |
  | note | — | 特に見ない |

  - 規則の重大度は、この意味に合わせて mago.toml で変える。例えば、クラスの大きさや複雑さの指標は、直せるなら直したいが超えることもあるため help にしている。
  - help を検討して直さないと決めたものは、[.claude/mago-help-review.md](.claude/mago-help-review.md) に、検討した時点の値とともに記録する。コードで抑えないのは、コードを変えたときに検討し直せるようにするため(理由の詳細はそのファイル)。
- 整形では、自動で改行しない。改行は、コードを書いた人が意味を持たせて入れるものと考える。そのため、横幅の制限を事実上なくし(`print-width`)、人が入れた改行は残す(`preserve-breaking-*`)。
- `php-version` は必ず指定する。指定しないと、Mago は PHP 8.5 として解析する。
- `includes` に `vendor` を指定する。指定しないと、依存するライブラリのクラス(PHPUnit の `TestCase` など)を解決できず、静的解析がエラーになる。
- Mago は `require-dev` で入れる。初回の実行時に、インストールされたバージョンの実行ファイルを取得する。
  - composer.lock は Git で管理しないため、`composer update` で Mago のマイナーバージョンが上がると、新しい規則で警告が増えることがある。

利用者が使う静的解析ツールは PHPStan / Psalm / IDE を想定している(requirements.md 3.1、8章)。公開 API の PHPDoc は、それらが標準で解釈できる書き方にする。

## テスト

PHPUnit を使う。設定は [phpunit.xml.dist](phpunit.xml.dist)。

- テストは `tests/` に置き、名前空間は `ExplicitSql\Tests\` とする。
- 非推奨(deprecation)、notice、warning、risky なテストは失敗として扱う。
- 個人用に設定を変えたい場合は `phpunit.xml` を作る(`phpunit.xml.dist` より優先され、Git では管理しない)。
- Laravel のアプリケーションが必要なテスト(Artisan コマンドなど)には、orchestra/testbench を使う。
  - PHPUnit は `~13.4.0` に固定している。testbench(testbench-core v11.8.0)が PHPUnit 13.5 以上と conflict するためである(2026-12-19 に確認)。testbench が対応したら、13.5 以上に戻す。
  - testbench は laravel/framework を dev の依存として入れる。`src/` のコードは、composer.json の `require` にある illuminate/* のパッケージだけを使うこと(`Illuminate\Foundation\` などは利用者の環境にあるとは限らない)。

## 配布物

Composer で配布するアーカイブ(Packagist の dist)には、`src/`、`config/`、`stubs/`、`composer.json`、`LICENSE`、`README.md`、`README.ja.md` だけを含める。それ以外は [.gitattributes](.gitattributes) の `export-ignore` で除く。

- 開発用のファイルやディレクトリを最上位に追加したら、`.gitattributes` にも追加する。
- `docs/` と変更履歴(`CHANGELOG.md`、`CHANGELOG.ja.md`)も除く。利用者は GitHub で読むため、`vendor/` に入れても読まれない。README から `docs/` へのリンクは、GitHub で開いたときに働く。
- 配布物に入るものは、`git archive --worktree-attributes HEAD | tar -t` で確かめられる(コミット済みのファイルが対象)。

## コーディングの規約

PHP のコーディングの規約は [.claude/rules/php.md](.claude/rules/php.md) にまとめている。

- Claude Code のルールファイルを兼ねており、Claude が PHP のファイルを扱うときに読み込まれる。人と Claude が同じ規約を見るため、規約はこのファイルだけに書く。
- 先頭の `paths` の指定は、Claude が読み込む対象のファイルを示すもので、規約の内容には関係しない。
