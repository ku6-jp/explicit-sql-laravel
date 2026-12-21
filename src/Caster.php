<?php

declare(strict_types=1);

namespace ExplicitSql;

/**
 * プロパティやテンプレートの値に指定して使う、変換クラスのインターフェース(requirements.md 4.2「ユーザー定義型」)。
 *
 * 自分で書き換えられない型(外部のライブラリの型など)の変換に使う。
 * プロパティには `#[Cast(MoneyCaster::class)]`、テンプレートでは `{{ cast($v, \App\Casts\MoneyCaster::class) }}` で指定する。
 *
 * 変換クラスは、引数のないコンストラクタで生成できる、状態を持たないクラスに限る。インスタンスはクラスごとに1つだけ作って使い回す。
 * null は渡されない。NULL の扱いはライブラリが行う。
 *
 * @template T
 */
interface Caster
{
    /**
     * DB から読み込んだ値を、PHP の値に変換する。
     *
     * @param mixed $value DB のドライバが返した値(null ではない)
     *
     * @return T 変換した値
     */
    public function fromDatabase(mixed $value): mixed;

    /**
     * PHP の値を、バインドする値に変換する。
     *
     * @param T $value 変換する値(null ではない)
     *
     * @return int|string|float|bool|null バインドする値。float や bool は、それぞれの型の規則でさらに変換する
     */
    public function toDatabase(mixed $value): mixed;
}
