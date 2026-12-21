<?php

declare(strict_types=1);

namespace ExplicitSql\Internal\Types;

/**
 * 利用者の変換(`DatabaseValue::toDatabase()`、`Caster::toDatabase()`)が返した値を、バインドする値にする。
 *
 * 戻り値は int / string / float / bool / null に限り、それぞれの型の規則を適用する(requirements.md 4.2「ユーザー定義型」)。
 *
 * @internal
 */
final class ScalarResult
{
    /**
     * 利用者の変換が返した値を、バインドする値にする。
     *
     * @param mixed $value 利用者の変換が返した値
     * @param string $source 値を返したメソッド(エラーのメッセージに使う。`App\Email::toDatabase()` など)
     *
     * @return int|string|bool|null バインドする値
     *
     * @throws ConversionFailure 戻り値の型が対象外の場合
     */
    public static function toDatabase(mixed $value, string $source): int|string|bool|null
    {
        if ($value === null || is_int($value) || is_string($value) || is_bool($value)) {
            return $value;
        }

        if (is_float($value)) {
            return FloatType::format($value);
        }

        throw new ConversionFailure(sprintf('%s returned %s; it must return int, string, float, bool or null.', $source, get_debug_type($value)));
    }
}
