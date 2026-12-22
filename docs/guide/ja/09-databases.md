# 9. DB ごとの注意

[English](../09-databases.md) | 日本語

ライブラリは、Laravel が対応する DB(PostgreSQL、MySQL、MariaDB、SQL Server、SQLite)で動く。SQL を DB の間で移せるようにすることはしない。DB 固有の機能は、そのまま使ってよい。テストと本番で DB の種類が異なる構成は、想定していない。

このページでは、DB ごとに気をつけることをまとめる。

## PostgreSQL

- **配列の展開(IN 句)には、型を書く**(`{{ ...$ids<bigint> }}`)。書かないと例外になる。型の書き間違いは、配列が空になるまで DB のエラーにならない(3. テンプレート)。
- **jsonb の演算子 `?`、`?|`、`?&` は、テンプレートでは `??`、`??|`、`??&` と書く**(PDO の仕様)。または `jsonb_exists()` などの関数を使う。マイグレーションでは `?` のまま書く。
- 引用符で囲まない別名は小文字になる。`AS createdAt` は `createdat` になり、プロパティ `createdAt` に対応しない。`AS created_at` と書く。
- `timestamptz` の値は、セッションのタイムゾーンで出力される。ライブラリは、オフセットを読んでアプリケーションのタイムゾーンに変換する。接続の設定(`config/database.php` の `timezone`)で、タイムゾーンをそろえておくとよい。
- `timestamptz` に書き込む値には、オフセットを含めることを勧める(`#[Format('Y-m-d H:i:sP')]`)。オフセットのない値は、セッションのタイムゾーンの時刻として解釈され、アプリケーションのタイムゾーンと異なると時点がずれる。
- 生成された ID は `RETURNING` で受け取る。
- マイグレーションはトランザクションで包まないため、`CREATE INDEX CONCURRENTLY` や `VACUUM` を書ける。`CREATE INDEX CONCURRENTLY` が失敗すると INVALID のインデックスが残るため、再実行の前に `DROP INDEX` する。
- JSON の組み立て: `json_build_object()`、`json_agg()`、`jsonb_build_object()`。

## MySQL

- **`RETURNING` がない。** 生成された ID は、INSERT の後に `SELECT LAST_INSERT_ID()` を `fetchValueForWrite` で実行して受け取る(8. Eloquent から移る)。
- **`TIMESTAMP` 型は、セッションのタイムゾーン(`time_zone`)で変換して返す。** 接続の設定の `timezone` を、アプリケーションのタイムゾーンとそろえる。`DATETIME` 型は変換されない。
- `fetchIterator` を使っても、PDO は既定でバッファありのクエリになり、結果全体をメモリに読み込む。バッファなしのクエリ(`PDO::MYSQL_ATTR_USE_BUFFERED_QUERY`)の切り替えは、ライブラリでは扱わない。
- `TIME` 型の、負の値や24時以降の値は、`LocalTime` で表せないため例外になる。`string` で受け取る。
- `TINYINT(1)` を `bool` で受け取る場合、0 と 1 以外の値は例外になる。
- 文字列の比較と LIKE は、照合順序(collation)に従う。Laravel の既定の照合順序(`utf8mb4_unicode_ci`)では、大文字と小文字を区別しない(`'a' = 'A'` は真。MariaDB も同じ)。
- JSON の組み立て: `JSON_OBJECT()`、`JSON_ARRAYAGG()`。

## MariaDB

- 生成された ID は `RETURNING` で受け取れる。
- 日時の扱いは MySQL と同じである。
- JSON の型は、`LONGTEXT` の別名である。
- JSON の組み立て: `JSON_OBJECT()`、`JSON_ARRAYAGG()`。

## SQL Server

- **接続の設定に `PDO::SQLSRV_ATTR_FORMAT_DECIMALS => true` を付ける。** 付けないと、ドライバは1未満の DECIMAL と MONEY の先頭の 0 を省いた文字列を返す(`-0.25` は `'-.25'`、`0` は `'.00'`)。`string` のプロパティには、その形のまま入る(`BcMath\Number` と `float` には正しい値で入る)。

  ```php
  // config/database.php
  'sqlsrv' => [
      'driver' => 'sqlsrv',
      // ...
      'options' => [
          PDO::SQLSRV_ATTR_FORMAT_DECIMALS => true,
      ],
  ],
  ```

- 生成された ID は `OUTPUT INSERTED.id` で受け取る。
- **`datetime` 型のカラムには、小数秒を3桁(`#[Format('Y-m-d H:i:s.v')]`)で書き込む。** 6桁の小数秒を付けた文字列は受け付けられない。既定の書式(`Y-m-d H:i:s`)は受け付けられる。
- `datetime2` の7桁の小数秒は、日時のクラスでは7桁目を切り捨てる。brick/date-time の型では保持する。
- `datetimeoffset` に書き込む値には、オフセットを含めることを勧める(`#[Format('Y-m-d H:i:sP')]`)。オフセットのない値は `+00:00` として解釈される。
- `decimal` 型は、指数表記の文字列を受け付けない。ライブラリは、float を指数表記にせずにバインドする。ただし、JSON の中の float は指数表記になりうる(`1.0e+25` など)。JSON の中の数値を `decimal` として受け取る場合は、`BcMath\Number`(JSON の中では文字列になる)を使う。
- LIKE では `[` もワイルドカードになる。`contains()` などは `[` もエスケープする。
- プレースホルダは 2,099 個までである(エラーのメッセージは「最大 2100」だが、2,100 個ちょうどでは失敗する)。`rows()` で一括 INSERT する場合は、行を分ける。
- 識別子の引用は `[order]` と書ける。テンプレートの記号と衝突しない。
- JSON の組み立て: `FOR JSON PATH`。

## SQLite

- 日時の型はない。保存した文字列がそのまま返る。`Y-m-d H:i:s` に、1〜6桁の小数秒を任意で付けた形を受け入れる(オフセットは受け入れない)。
- `NUMERIC` 型のカラムは、小数を REAL(浮動小数点数)として保存する。DECIMAL の値を正確に保ちたい場合は、`TEXT` のカラムに文字列で保存する。
- 生成された ID は `RETURNING` で受け取れる。
- JSON の組み立て: `json_object()`、`json_group_array()`。

## JSON の中の日時の形

DB の関数で日時を JSON に入れた場合の形は、DB ごとに異なる。ライブラリは、どの形も受け入れる。

| DB | 例 |
|---|---|
| PostgreSQL | `2026-12-10T10:00:00.5+09:00` |
| MySQL | `2026-12-10 10:00:00.000000` |
| MariaDB | `2026-12-10 10:00:00.500` |
| SQL Server | `2026-12-10T10:00:00.5000000+09:00` |
| SQLite | 保存した文字列のまま |
