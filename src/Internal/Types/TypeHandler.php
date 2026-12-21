<?php

declare(strict_types=1);

namespace ExplicitSql\Internal\Types;

/**
 * 型の系統ごとの、読み込みと書き込みの両方向の変換(design.md 4.4)。
 *
 * null は渡さない。null の扱いは呼び出し側(Hydration、Binding)が行う。
 * 変換できない値は ConversionFailure で知らせる。位置の情報は、呼び出し側が付けて包み直す。
 *
 * @internal
 */
interface TypeHandler
{
    /**
     * DB から読み込んだ値を、PHP の値に変換する。
     *
     * @param mixed $value DB のドライバが返した値(null ではない)
     * @param Context $context 接続ごとの情報
     *
     * @return mixed 変換した値
     *
     * @throws ConversionFailure 変換できない値の場合
     */
    public function fromDatabase(mixed $value, Context $context): mixed;

    /**
     * PHP の値を、バインドする値に変換する。
     *
     * @param mixed $value 変換する値(null ではない)
     * @param Context $context 接続ごとの情報
     *
     * @return int|string|bool|null バインドする値。null になるのは、利用者の変換(DatabaseValue、Caster)が null を返した場合だけ
     *
     * @throws ConversionFailure 変換できない値の場合
     */
    public function toDatabase(mixed $value, Context $context): int|string|bool|null;
}
