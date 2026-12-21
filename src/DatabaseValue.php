<?php

declare(strict_types=1);

namespace ExplicitSql;

/**
 * DB の値との変換を、型自身に実装するためのインターフェース(requirements.md 4.2「ユーザー定義型」)。
 *
 * これを実装した型は、データクラスのプロパティにアトリビュートなしで使え、テンプレートにそのまま渡せる。
 * null は渡されない。NULL の扱いはライブラリが行う(nullable のプロパティなら null にし、バインドでは NULL にする)。
 *
 * ```php
 * final class Email implements DatabaseValue
 * {
 *     public static function fromDatabase(mixed $value): static { ... }
 *     public function toDatabase(): mixed { ... }
 * }
 * ```
 */
interface DatabaseValue
{
    /**
     * DB から読み込んだ値から、インスタンスを作る。
     *
     * @param mixed $value DB のドライバが返した値(null ではない)
     *
     * @return static 作ったインスタンス
     */
    public static function fromDatabase(mixed $value): static;

    /**
     * バインドする値に変換する。
     *
     * @return int|string|float|bool|null バインドする値。float や bool は、それぞれの型の規則でさらに変換する
     */
    public function toDatabase(): mixed;
}
