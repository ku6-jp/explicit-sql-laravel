<?php

declare(strict_types=1);

namespace ExplicitSql\Internal\Types;

/**
 * JSON の変換(requirements.md 4.2「JSON」「逆方向の変換」)。`#[Json]` のプロパティと、テンプレートの json() に使う。
 *
 * 読み込みでは、JSON の文字列を配列に変換する。データクラスへの変換は Hydration の JsonObjectType が行う(design.md 4.4)。
 * 書き込みでは、JSON_UNESCAPED_UNICODE と JSON_UNESCAPED_SLASHES を付けて文字列にする(値の中のオブジェクトは、Binding の JsonEncoder が置き換えてから渡す)。
 *
 * @internal
 */
final class JsonType implements TypeHandler
{
    /**
     * {@inheritDoc}
     *
     * @return ?array<mixed> 変換した配列。JSON の null なら null(nullable かどうかは呼び出し側が判定する。design.md 4.4)
     */
    #[\Override]
    public function fromDatabase(mixed $value, Context $context): ?array
    {
        if (!is_string($value)) {
            throw new ConversionFailure(sprintf('%s cannot be decoded as JSON: it is not a string.', ConversionFailure::describe($value)));
        }

        try {
            /** @var mixed $decoded */
            $decoded = json_decode($value, true, flags: JSON_BIGINT_AS_STRING | JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new ConversionFailure(sprintf('%s is not valid JSON: %s.', ConversionFailure::describe($value), $e->getMessage()), previous: $e);
        }

        if ($decoded === null) {
            return null;
        }

        if (!is_array($decoded)) {
            throw new ConversionFailure(sprintf('%s cannot be converted to array: the JSON value is not an array or an object.', ConversionFailure::describe($value)));
        }

        return $decoded;
    }

    /**
     * {@inheritDoc}
     *
     * @return string バインドする値(JSON の文字列)
     */
    #[\Override]
    public function toDatabase(mixed $value, Context $context): string
    {
        return self::encode($value, $value);
    }

    /**
     * JSON の文字列にする。
     *
     * @param mixed $value JSON にできる値(スカラー、null、配列)
     * @param mixed $original 利用者が渡した値(エラーのメッセージに使う。JsonEncoder が置き換える前の値)
     *
     * @return string JSON の文字列
     *
     * @throws ConversionFailure JSON にできない場合(無限大、不正な UTF-8 など)
     */
    public static function encode(mixed $value, mixed $original): string
    {
        try {
            return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new ConversionFailure(sprintf('%s cannot be encoded as JSON: %s.', ConversionFailure::describe($original), $e->getMessage()), previous: $e);
        }
    }
}
