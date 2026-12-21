---
paths:
  - "mago.toml"
  - "mago-tests.toml"
---

# Mago の設定ファイル

設定ファイルは2つある。

- mago.toml: 本体の設定。lint(src)、整形、静的解析(src と tests)で使う。
- mago-tests.toml: テストの lint 用の設定。`extends` で mago.toml を受け継ぎ、テストで変える点だけを書く。

Mago がどういうツールかを探っている段階なので、どちらの設定ファイルでも、設定ごとに次の2点をコメントで書く。

- 意図: なぜその設定をしたか
- 効果: その設定で Mago の動作がどう変わるか(設定しない場合にどうなるかも含める)
