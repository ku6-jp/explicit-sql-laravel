<?php

declare(strict_types=1);

namespace ExplicitSql\Internal\Hydration;

/**
 * カラム名とプロパティ名の変換(requirements.md 4.2「カラム名とプロパティ名の対応」)。
 *
 * @internal
 */
final class ColumnName
{
    /**
     * カラム名を、プロパティ名に変換する(`created_at` → `createdAt`)。
     *
     * `_` で区切り、2つ目以降の区切りの先頭の文字を大文字にして連結する。それ以外の文字は変えない。
     *
     * @param string $column カラム名
     *
     * @return string プロパティ名
     */
    public static function toProperty(string $column): string
    {
        if (!str_contains($column, '_')) {
            return $column;
        }

        $parts = explode('_', $column);
        $property = array_shift($parts);
        foreach ($parts as $part) {
            $property .= ucfirst($part);
        }

        return $property;
    }

    /**
     * プロパティ名を、カラム名(JSON のキー)にする(`createdAt` → `created_at`)。JSON への書き込みと、エラーのメッセージに使う。
     *
     * 大文字の前に `_` を入れて小文字にする。そうした名前を toProperty() で戻すと元のプロパティ名にならない場合(`URL` など)は、
     * プロパティ名のままとする(requirements.md 4.2「逆方向の変換」)。
     *
     * @param string $property プロパティ名
     *
     * @return string カラム名
     */
    public static function fromProperty(string $property): string
    {
        $column = strtolower((string) preg_replace('/(?<!^)[A-Z]/', '_$0', $property));

        return self::toProperty($column) === $property ? $column : $property;
    }
}
