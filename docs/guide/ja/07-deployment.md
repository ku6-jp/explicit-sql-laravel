# 7. デプロイ

[English](../07-deployment.md) | 日本語

DAO の自動実装を使う場合、本番環境では、デプロイの手順の中で実装クラスを生成しておく。

## 手順

Laravel の一般的なデプロイ手順で `php artisan optimize` を実行していれば、それで足りる。`optimize` は、`explicit-sql:cache` も実行する。

```sh
php artisan optimize
```

単体で実行する場合は、次のようにする。

```sh
php artisan explicit-sql:cache
```

`php artisan about` の「Cache」の欄に、生成物の有無が表示される。

```
 Cache ..................................................
 Config ......................................... CACHED
 Events ......................................... CACHED
 Explicit SQL ................................... CACHED
 Routes ......................................... CACHED
 Views .......................................... CACHED
```

## コマンド

| コマンド | 動作 |
|---|---|
| `explicit-sql:cache` | すべての DAO を探して実装クラスを生成し、走査結果を書き出す。`optimize` からも実行される |
| `explicit-sql:clear` | 走査結果、生成したクラス、開発環境の生成物を削除する。`optimize:clear` からも実行される |

`explicit-sql:cache` は、DB に接続しない。Docker のイメージのビルド時など、DB がない環境でも実行できる。

### 誤りがある場合

`explicit-sql:cache` は、誤りのある DAO が1つでもあれば、すべての誤りを一覧にしたメッセージで `DaoGenerationException` を投げ、終了コード 1 で終わる。その場合、既存の生成物には触れない。誤りのある DAO が本番環境に出ることはない。`scan_directories` に存在しないディレクトリが書かれている場合も、誤りとする。

```
 explicit-sql .............................................. FAIL

   ExplicitSql\Exceptions\DaoGenerationException

  Explicit SQL could not generate the DAO classes. Fix the following errors:
App\Dao\UserDao::find: Template syntax error on line 1: Unclosed tag. Expected "}}".
```

## 生成物の置き場所

| 作る場面 | 置き場所 | 中身 |
|---|---|---|
| `explicit-sql:cache` | `bootstrap/cache/explicit-sql.php`(走査結果)<br>`bootstrap/cache/explicit-sql/`(生成したクラス) | 本番環境で読むもの |
| 開発環境の起動時 | `storage/framework/explicit-sql/` | 走査結果と生成したクラス |

- Laravel の慣習(`config:cache` は `bootstrap/cache`、Blade のコンパイル結果は `storage/framework`)に合わせている。どちらも Laravel の雛形の `.gitignore` に入っている。
- `storage/` を実行時にボリュームとしてマウントする構成でも、イメージのビルド時に `bootstrap/cache` に作った生成物は隠れない。
- 置き場所は、`config/explicit-sql.php` の `generated` で変えられる。

## 本番環境と開発環境の見分け方

環境名(`APP_ENV`)ではなく、**走査結果のファイル(`bootstrap/cache/explicit-sql.php`)があるかどうか**で決まる。

- ある: そのファイルと生成したクラスを読むだけである。DAO を書き換えても反映されない。反映するには、`explicit-sql:cache` を実行し直す。
- ない: 起動時に DAO を探し、変更されたものを `storage/framework/explicit-sql/` に生成する(開発環境の動作)。

開発環境で `php artisan optimize` を実行すると、本番環境の動作になり、DAO を書き換えても反映されなくなる。`php artisan optimize:clear` か `php artisan explicit-sql:clear` で戻す。

## 生成し忘れた場合

本番環境で `explicit-sql:cache` を実行し忘れても、動作は変わらない(開発環境と同じく、起動時に生成する)。ただし、次の問題がある。

- 最初のリクエストで生成物を書き込み、以降のリクエストでは毎回、ディレクトリの走査と更新日時の比較を行う。その分遅くなる。
- **読み取り専用のファイルシステムでは、生成物を書き込めない。** その場合、自動実装の DAO をコンテナから取得したときに、`explicit-sql:cache` の実行を案内する例外(`DaoGenerationException`)を投げる。手書きだけの DAO は、生成物を使わないため、そのまま動く。

`php artisan about` で、CACHED になっていることを確かめる。

## ライブラリを更新した場合

生成物には、生成したライブラリのバージョンを記録している。

- 開発環境: ライブラリを更新すると、すべて生成し直す。
- 本番環境: 走査結果のバージョンが、入っているライブラリと異なる場合は、自動実装の DAO をコンテナから取得したときに、`explicit-sql:cache` の実行を案内する例外(`DaoGenerationException`)を投げる。古い生成物では、動作が壊れうるためである。

`composer install` の後に `php artisan optimize` を実行する手順であれば、この問題は起きない。

## 起動時には例外を投げない

生成の誤りやバージョンの食い違いがあっても、アプリケーションの起動時には例外を投げない。その DAO をコンテナから取得したときに投げる。1つの DAO の誤りで、`php artisan migrate` や `explicit-sql:clear`、`explicit-sql:cache` 自身まで動かなくなることを避けるためである。

例外として、`config/explicit-sql.php` の値の形の誤り(`scan_directories` に文字列以外がある、`generated` の置き場所が空など)は、起動時に例外になる。
